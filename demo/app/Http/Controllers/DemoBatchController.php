<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Phoenixpev\Anagnosis\Actions\CreateScanAction;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Enums\BatchStatus;
use Phoenixpev\Anagnosis\Enums\ExtractionStatus;
use Phoenixpev\Anagnosis\Enums\RetentionPolicy;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Models\OcrBatch;
use Phoenixpev\Anagnosis\Models\OcrDocument;
use Phoenixpev\Anagnosis\Models\OcrExtraction;
use Phoenixpev\Anagnosis\Models\OcrTemplate;
use Phoenixpev\Anagnosis\Support\OcrSchema;
use Phoenixpev\Anagnosis\Targets\FourEyesApprovalService;

class DemoBatchController extends Controller
{
    private const string TARGET_KEY = 'invoice';

    private const int MAX_BATCHES = 20;

    /**
     * @var list<string>
     */
    private const array FOUR_EYES_DEMO_EMAILS = [
        'demo@anagnosis.test',
        'reviewer@anagnosis.test',
    ];

    /**
     * @var list<string>
     */
    private const array SEED_SAMPLE_IDS = [
        '01-clean-receipt',
        '03-acme-invoice-1',
        '10-acme-invoice-2-tilted',
    ];

    public function index(Request $request, FourEyesApprovalService $fourEyesService): Response
    {
        $samples = $this->resolveSamples();
        $user = $request->user();
        $owner = $this->resolveOwner($user);
        $batches = [];
        $activeBatchId = null;
        $extractions = [];

        if ($owner !== null && $this->hasTable('ocr_batches')) {
            [$ownerType, $ownerId] = $this->ownerColumns($owner);

            if ($ownerType !== null && $ownerId !== null) {
                $batchQuery = OcrBatch::query();
                $sharedDemoOwnerIds = $this->resolveSharedDemoOwnerIds($user, $owner);

                if ($sharedDemoOwnerIds !== []) {
                    $batchQuery
                        ->where('owner_type', $ownerType)
                        ->whereIn('owner_id', $sharedDemoOwnerIds);
                } else {
                    $batchQuery
                        ->where('owner_type', $ownerType)
                        ->where('owner_id', $ownerId);
                }

                $batchModels = $batchQuery
                    ->latest('created_at')
                    ->latest('id')
                    ->limit(self::MAX_BATCHES)
                    ->get();

                foreach ($batchModels as $batchModel) {
                    $batches[] = $this->serializeBatch($batchModel);
                }

                $requestedBatchId = $request->query('batch');
                if (is_string($requestedBatchId) && Str::isUuid($requestedBatchId)) {
                    foreach ($batchModels as $batchModel) {
                        if ($batchModel->id === $requestedBatchId) {
                            $activeBatchId = $batchModel->id;
                            break;
                        }
                    }
                }

                if ($activeBatchId === null && $batchModels->isNotEmpty()) {
                    $firstBatch = $batchModels->first();
                    $activeBatchId = $firstBatch instanceof OcrBatch ? $firstBatch->id : null;
                }

                if ($activeBatchId !== null && $this->hasTable('ocr_extractions')) {
                    $extractionModels = OcrExtraction::query()
                        ->with(['document'])
                        ->where('batch_id', $activeBatchId)
                        ->orderBy('created_at')
                        ->orderBy('id')
                        ->get();

                    $userNames = $this->loadUserNames($extractionModels->values()->all());

                    foreach ($extractionModels as $extractionModel) {
                        $extractions[] = $this->serializeExtraction(
                            extraction: $extractionModel,
                            userNames: $userNames,
                            currentUser: $user,
                            fourEyesService: $fourEyesService,
                        );
                    }
                }
            }
        }

        $fourEyesDemoUsers = $this->loadFourEyesDemoUsers($user);

        return Inertia::render('Batch', [
            'batches' => $batches,
            'activeBatchId' => $activeBatchId,
            'extractions' => $extractions,
            'samples' => $samples,
            'targetKey' => self::TARGET_KEY,
            'currentUser' => $user instanceof User ? [
                'id' => (int) $user->getKey(),
                'name' => (string) $user->name,
                'email' => (string) $user->email,
            ] : null,
            'fourEyesDemoUsers' => $fourEyesDemoUsers,
            'canSwitchReviewer' => app()->environment('local', 'testing') && count($fourEyesDemoUsers) >= 2,
            'fourEyesEnabled' => true,
        ]);
    }

    public function switchReviewer(Request $request): JsonResponse|RedirectResponse
    {
        if (! app()->environment('local', 'testing')) {
            return $this->errorResponse(
                $request,
                'demo_reviewer_switch_forbidden',
                'Switching demo reviewers is only enabled in local or testing environments.',
                403,
            );
        }

        /** @var array{email: string, batch_id?: string|null} $validated */
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', Rule::in(self::FOUR_EYES_DEMO_EMAILS)],
            'batch_id' => ['sometimes', 'nullable', 'uuid'],
        ]);

        try {
            if (! Schema::hasTable('users')) {
                return $this->errorResponse(
                    $request,
                    'users_table_missing',
                    'Users table is not migrated yet. Run php artisan migrate.',
                    503,
                );
            }
        } catch (\Throwable) {
            return $this->errorResponse(
                $request,
                'users_table_missing',
                'Users table is unavailable.',
                503,
            );
        }

        $targetUser = User::query()->where('email', $validated['email'])->first();
        if (! $targetUser instanceof User) {
            return $this->errorResponse(
                $request,
                'demo_user_not_found',
                'Requested demo reviewer account is not seeded. Run php artisan db:seed.',
                404,
            );
        }

        Auth::login($targetUser);

        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        $serializedUser = [
            'id' => (int) $targetUser->getKey(),
            'name' => (string) $targetUser->name,
            'email' => (string) $targetUser->email,
        ];

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'switched' => true,
                'current_user' => $serializedUser,
            ]);
        }

        $batchId = $validated['batch_id'] ?? null;
        $routeParams = is_string($batchId) && Str::isUuid($batchId) ? ['batch' => $batchId] : [];

        return redirect()
            ->route('demo.batch', $routeParams)
            ->with('success', "Switched active demo reviewer to {$serializedUser['name']} ({$serializedUser['email']}).");
    }

    public function seedSample(
        Request $request,
        CreateScanAction $createScan,
        WorkspaceStore $workspaceStore,
        FourEyesApprovalService $fourEyesService,
    ): JsonResponse|RedirectResponse {
        $owner = $this->resolveOwner($request->user());
        if ($owner === null) {
            return $this->errorResponse(
                $request,
                'unauthenticated',
                'Authentication is required to create a sample batch.',
                401,
            );
        }

        if (
            ! $this->hasTable('ocr_batches')
            || ! $this->hasTable('ocr_documents')
            || ! $this->hasTable('ocr_extractions')
        ) {
            return $this->errorResponse(
                $request,
                'ocr_tables_missing',
                'Batch review tables are not migrated yet. Run php artisan migrate.',
                503,
            );
        }

        [$ownerType, $ownerId] = $this->ownerColumns($owner);
        if ($ownerType === null || $ownerId === null) {
            return $this->errorResponse(
                $request,
                'invalid_owner',
                'Could not resolve owner identifier for the current user.',
                403,
            );
        }

        $configuredSamples = $this->resolveSamples();
        $samplesById = [];
        foreach ($configuredSamples as $sample) {
            $samplesById[$sample['id']] = $sample;
        }

        $tempPaths = [];
        $scannedEntries = [];
        $sessionId = $request->hasSession() ? $request->session()->getId() : null;
        $ipAddress = $request->ip();

        try {
            foreach (self::SEED_SAMPLE_IDS as $sampleId) {
                $sample = $samplesById[$sampleId] ?? null;
                if ($sample === null) {
                    return $this->errorResponse(
                        $request,
                        'sample_not_configured',
                        "Sample '{$sampleId}' is not configured.",
                        404,
                    );
                }

                $sourcePath = $this->resolveSampleFilePath($sample['filename']);
                if ($sourcePath === null) {
                    return $this->errorResponse(
                        $request,
                        'sample_not_available',
                        "Sample file '{$sample['filename']}' is not available. Run php artisan demo:generate-samples.",
                        404,
                    );
                }

                $tempPath = $this->copySampleToTemp($sourcePath, $sample['filename']);
                if ($tempPath === null) {
                    return $this->errorResponse(
                        $request,
                        'sample_copy_failed',
                        "Unable to prepare sample file '{$sample['filename']}' for scanning.",
                        500,
                    );
                }

                $tempPaths[] = $tempPath;
                $uploadedFile = new UploadedFile(
                    path: $tempPath,
                    originalName: $sample['filename'],
                    mimeType: $sample['mimeType'],
                    error: UPLOAD_ERR_OK,
                    test: true,
                );

                $scanOutcome = $createScan->execute(
                    params: [
                        'file' => $uploadedFile,
                        'driver' => 'fixture',
                        'fixture_key' => $sample['id'],
                        'target_key' => self::TARGET_KEY,
                        'template_id' => 'auto',
                        'async' => false,
                    ],
                    user: $request->user(),
                    sessionId: $sessionId,
                    ipAddress: $ipAddress,
                );

                $payload = $scanOutcome['payload'];
                $scanId = is_string($payload['scan_id'] ?? null) ? $payload['scan_id'] : '';
                if ($scanId === '' || ! Str::isUuid($scanId)) {
                    throw new OcrException(
                        message: "Invalid scan identifier returned for sample '{$sample['id']}'.",
                        errorCode: 'scan_failed',
                        httpStatus: 500,
                    );
                }

                $computedHash = hash_file('sha256', $tempPath);
                $scannedEntries[] = [
                    'sample' => $sample,
                    'scan_id' => $scanId,
                    'payload' => $payload,
                    'meta' => $workspaceStore->getMeta($scanId) ?? [],
                    'file_hash' => is_string($computedHash) ? $computedHash : '',
                ];
            }
        } catch (OcrException $e) {
            if ($e->httpStatus >= 500) {
                report($e);
            }

            return $this->errorResponse($request, $e->errorCode, $e->getMessage(), $e->httpStatus);
        } finally {
            foreach ($tempPaths as $tempPath) {
                if (is_file($tempPath)) {
                    @unlink($tempPath);
                }
            }
        }

        $hasTemplatesTable = $this->hasTable('ocr_templates');

        /** @var array{batch: OcrBatch, extractions: list<OcrExtraction>} $persisted */
        $persisted = DB::connection(OcrSchema::connection())->transaction(
            function () use ($scannedEntries, $ownerType, $ownerId, $hasTemplatesTable): array {
                $scanIds = array_map(
                    static fn (array $entry): string => $entry['scan_id'],
                    $scannedEntries,
                );
                $sampleIds = array_map(
                    static fn (array $entry): string => $entry['sample']['id'],
                    $scannedEntries,
                );

                $batch = new OcrBatch([
                    'owner_type' => $ownerType,
                    'owner_id' => $ownerId,
                    'status' => BatchStatus::ReadyForReview,
                    'total_files' => count($scannedEntries),
                    'processed_files' => count($scannedEntries),
                    'failed_files' => 0,
                    'target_key' => self::TARGET_KEY,
                    'metadata' => [
                        'seeded' => true,
                        'driver' => 'fixture',
                        'sample_ids' => $sampleIds,
                        'scan_ids' => $scanIds,
                    ],
                ]);
                $batch->save();

                $extractions = [];

                foreach ($scannedEntries as $entry) {
                    $sample = $entry['sample'];
                    $scanId = $entry['scan_id'];
                    $meta = $entry['meta'];
                    $rawResult = is_array($entry['payload']['result'] ?? null)
                        ? $this->stringKeyedArray($entry['payload']['result'])
                        : [];

                    $retentionRaw = is_string($meta['retentionPolicy'] ?? null)
                        ? $meta['retentionPolicy']
                        : RetentionPolicy::Ephemeral->value;
                    $retentionPolicy = RetentionPolicy::tryFrom($retentionRaw) ?? RetentionPolicy::Ephemeral;

                    $rawPages = is_array($rawResult['pages'] ?? null) ? $rawResult['pages'] : [];
                    $pageCount = is_int($meta['pageCount'] ?? null) && $meta['pageCount'] > 0
                        ? $meta['pageCount']
                        : max(1, count($rawPages));

                    $avgConfidenceRaw = $rawResult['average_confidence'] ?? 0.0;
                    $avgConfidence = is_int($avgConfidenceRaw) || is_float($avgConfidenceRaw) || is_numeric($avgConfidenceRaw)
                        ? (float) $avgConfidenceRaw
                        : 0.0;

                    $fileHash = is_string($rawResult['file_hash'] ?? null) && $rawResult['file_hash'] !== ''
                        ? $rawResult['file_hash']
                        : (is_string($meta['fileHash'] ?? null) && $meta['fileHash'] !== ''
                            ? $meta['fileHash']
                            : $entry['file_hash']);

                    $text = is_string($rawResult['text'] ?? null) ? $rawResult['text'] : '';
                    $markdown = is_string($rawResult['markdown'] ?? null) ? $rawResult['markdown'] : null;
                    $templateMatch = is_array($rawResult['template_match'] ?? null)
                        ? $this->stringKeyedArray($rawResult['template_match'])
                        : null;
                    $disk = is_string($meta['disk'] ?? null) && $meta['disk'] !== ''
                        ? $meta['disk']
                        : $this->defaultTempDisk();
                    $originalPath = is_string($meta['originalPath'] ?? null) ? $meta['originalPath'] : null;
                    $provenance = is_array($meta['templateProvenance'] ?? null)
                        ? $this->stringKeyedArray($meta['templateProvenance'])
                        : null;

                    $existingDocument = OcrDocument::query()->find($scanId);
                    $existingMetadata = is_array($existingDocument?->metadata)
                        ? $this->stringKeyedArray($existingDocument->metadata)
                        : [];

                    $document = OcrDocument::query()->updateOrCreate(
                        ['id' => $scanId],
                        [
                            'owner_type' => $ownerType,
                            'owner_id' => $ownerId,
                            'original_filename' => $sample['filename'],
                            'mime_type' => is_string($meta['mimeType'] ?? null) && $meta['mimeType'] !== ''
                                ? $meta['mimeType']
                                : $sample['mimeType'],
                            'disk' => $disk,
                            'original_path' => $originalPath,
                            'retention_policy' => $retentionPolicy,
                            'file_hash' => $fileHash,
                            'page_count' => $pageCount,
                            'average_confidence' => $avgConfidence,
                            'extracted_text' => $text !== '' ? $text : null,
                            'extracted_markdown' => $markdown,
                            'result_payload' => $rawResult !== [] ? $rawResult : null,
                            'provenance' => $provenance,
                            'metadata' => [
                                ...$existingMetadata,
                                'seeded' => true,
                                'sample_id' => $sample['id'],
                                'driver' => 'fixture',
                                'scan_id' => $scanId,
                                'template_match' => $templateMatch,
                            ],
                        ],
                    );

                    $appliedTemplateId = $templateMatch !== null && is_string($templateMatch['applied_template_id'] ?? null)
                        ? $templateMatch['applied_template_id']
                        : null;

                    $templateId = null;
                    if (
                        $hasTemplatesTable
                        && $appliedTemplateId !== null
                        && Str::isUuid($appliedTemplateId)
                        && OcrTemplate::query()->whereKey($appliedTemplateId)->exists()
                    ) {
                        $templateId = $appliedTemplateId;
                    }

                    $extractedFields = is_array($rawResult['extracted_fields'] ?? null)
                        ? $this->stringKeyedArray($rawResult['extracted_fields'])
                        : [];

                    if ($extractedFields !== []) {
                        $mappedPayload = $extractedFields;
                        $softWarnings = null;
                    } else {
                        $excerpt = Str::limit(trim((string) preg_replace('/\s+/', ' ', $text)), 180);
                        $mappedPayload = [
                            'document_type' => $sample['category'],
                            'raw_text_preview' => $excerpt,
                        ];
                        $softWarnings = [
                            'template' => [
                                [
                                    'code' => 'no_template_match',
                                    'message' => 'No active template auto-matched this document; review manually.',
                                ],
                            ],
                        ];
                    }

                    $extraction = new OcrExtraction([
                        'batch_id' => $batch->id,
                        'document_id' => $document->id,
                        'template_id' => $templateId,
                        'target_key' => self::TARGET_KEY,
                        'status' => ExtractionStatus::NeedsReview,
                        'mapped_payload' => $mappedPayload,
                        'validation_errors' => null,
                        'soft_warnings' => $softWarnings,
                        'reviewer_notes' => [],
                        'version_lock' => 1,
                    ]);
                    $extraction->save();
                    $extraction->setRelation('document', $document);
                    $extractions[] = $extraction;
                }

                return [
                    'batch' => $batch,
                    'extractions' => $extractions,
                ];
            },
        );

        $currentUser = $request->user();
        $serializedBatch = $this->serializeBatch($persisted['batch']);
        $serializedExtractions = array_map(
            fn (OcrExtraction $extraction): array => $this->serializeExtraction(
                extraction: $extraction,
                userNames: [],
                currentUser: $currentUser,
                fourEyesService: $fourEyesService,
            ),
            $persisted['extractions'],
        );

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'batch_id' => $persisted['batch']->id,
                'batch' => $serializedBatch,
                'extractions' => $serializedExtractions,
            ], 201);
        }

        return redirect()
            ->route('demo.batch', ['batch' => $persisted['batch']->id])
            ->with('success', 'Created sample batch with 3 scanned documents.');
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeBatch(OcrBatch $batch): array
    {
        return [
            'id' => $batch->id,
            'status' => $batch->status->value,
            'total_files' => $batch->total_files,
            'processed_files' => $batch->processed_files,
            'failed_files' => $batch->failed_files,
            'target_key' => $batch->target_key,
            'metadata' => $batch->metadata,
            'created_at' => $batch->created_at?->toIso8601String(),
            'updated_at' => $batch->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, string>  $userNames
     * @return array<string, mixed>
     */
    private function serializeExtraction(
        OcrExtraction $extraction,
        array $userNames,
        ?Authenticatable $currentUser,
        FourEyesApprovalService $fourEyesService,
    ): array {
        $document = $extraction->relationLoaded('document') ? $extraction->document : null;
        $lockedById = $extraction->locked_by_user_id;
        $committedById = $extraction->committed_by_user_id;
        $approvedById = $extraction->approved_by_user_id;

        return [
            'id' => $extraction->id,
            'batch_id' => $extraction->batch_id,
            'document_id' => $extraction->document_id,
            'template_id' => $extraction->template_id,
            'target_key' => $extraction->target_key,
            'status' => $extraction->status->value,
            'mapped_payload' => $extraction->mapped_payload,
            'validation_errors' => $extraction->validation_errors,
            'soft_warnings' => $extraction->soft_warnings,
            'reviewer_notes' => $extraction->reviewer_notes,
            'locked_by_user_id' => $lockedById,
            'locked_by_name' => $lockedById !== null ? ($userNames[(string) $lockedById] ?? null) : null,
            'locked_at' => $extraction->locked_at?->toIso8601String(),
            'version_lock' => $extraction->version_lock,
            'committed_by_user_id' => $committedById,
            'committed_by_name' => $committedById !== null ? ($userNames[(string) $committedById] ?? null) : null,
            'approved_by_user_id' => $approvedById,
            'approved_by_name' => $approvedById !== null ? ($userNames[(string) $approvedById] ?? null) : null,
            'approved_at' => $extraction->approved_at?->toIso8601String(),
            'can_current_user_approve' => $fourEyesService->canApprove($extraction, $currentUser),
            'committed_model_type' => $extraction->committed_model_type,
            'committed_model_id' => $extraction->committed_model_id,
            'original_filename' => $document instanceof OcrDocument ? $document->original_filename : null,
            'average_confidence' => $document instanceof OcrDocument ? $document->average_confidence : null,
            'created_at' => $extraction->created_at?->toIso8601String(),
            'updated_at' => $extraction->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  list<OcrExtraction>  $extractions
     * @return array<string, string>
     */
    private function loadUserNames(array $extractions): array
    {
        $ids = [];
        foreach ($extractions as $extraction) {
            foreach ([
                $extraction->locked_by_user_id,
                $extraction->committed_by_user_id,
                $extraction->approved_by_user_id,
            ] as $userId) {
                if (is_int($userId) || (is_string($userId) && $userId !== '')) {
                    $ids[(string) $userId] = $userId;
                }
            }
        }

        if ($ids === []) {
            return [];
        }

        try {
            if (! Schema::hasTable('users')) {
                return [];
            }

            $names = [];
            foreach (User::query()->whereKey(array_values($ids))->get(['id', 'name']) as $user) {
                $names[(string) $user->getKey()] = (string) $user->name;
            }

            return $names;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @return list<array{id: int, name: string, email: string, is_current: bool}>
     */
    private function loadFourEyesDemoUsers(?Authenticatable $currentUser): array
    {
        if (! app()->environment('local', 'testing')) {
            return [];
        }

        try {
            if (! Schema::hasTable('users')) {
                return [];
            }

            $currentId = $currentUser instanceof User ? (int) $currentUser->getKey() : null;

            return User::query()
                ->whereIn('email', self::FOUR_EYES_DEMO_EMAILS)
                ->orderBy('id')
                ->get(['id', 'name', 'email'])
                ->map(static fn (User $demoUser): array => [
                    'id' => (int) $demoUser->getKey(),
                    'name' => (string) $demoUser->name,
                    'email' => (string) $demoUser->email,
                    'is_current' => $currentId !== null && (int) $demoUser->getKey() === $currentId,
                ])
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * In single-tenant local/testing demo mode, allow the two seeded demo accounts
     * to view the shared demo batch queue so four-eyes approval can be exercised end-to-end.
     *
     * @return list<int|string>
     */
    private function resolveSharedDemoOwnerIds(?Authenticatable $user, Model $owner): array
    {
        if (
            (bool) config('ocr.templates.multi_tenant', false)
            || ! app()->environment('local', 'testing')
            || ! $user instanceof User
            || ! $owner instanceof User
            || ! in_array((string) $user->email, self::FOUR_EYES_DEMO_EMAILS, true)
        ) {
            return [];
        }

        try {
            if (! Schema::hasTable('users')) {
                return [];
            }

            $morphIsString = OcrSchema::morphKeyType() === 'string';
            $ids = [];

            foreach (User::query()->whereIn('email', self::FOUR_EYES_DEMO_EMAILS)->pluck('id') as $id) {
                if (is_int($id) || is_string($id)) {
                    $ids[] = $morphIsString ? (string) $id : (int) $id;
                }
            }

            return $ids;
        } catch (\Throwable) {
            return [];
        }
    }

    private function resolveOwner(?Authenticatable $user): ?Model
    {
        if ($user === null) {
            return null;
        }

        $resolver = config('ocr.templates.owner_resolver');
        if ((bool) config('ocr.templates.multi_tenant', false) && is_callable($resolver)) {
            $resolved = $resolver($user);

            return $resolved instanceof Model ? $resolved : null;
        }

        return $user instanceof Model ? $user : null;
    }

    /**
     * @return array{0: ?string, 1: string|int|null}
     */
    private function ownerColumns(Model $owner): array
    {
        $key = $owner->getKey();
        if (! is_string($key) && ! is_int($key)) {
            return [null, null];
        }

        return [$owner->getMorphClass(), OcrSchema::morphKeyType() === 'string' ? (string) $key : $key];
    }

    private function hasTable(string $table): bool
    {
        try {
            return Schema::connection(OcrSchema::connection())->hasTable($table);
        } catch (\Throwable) {
            return false;
        }
    }

    private function defaultTempDisk(): string
    {
        $disk = config('ocr.storage.temp_disk', 'local');

        return is_string($disk) && $disk !== '' ? $disk : 'local';
    }

    /**
     * @return list<array{id: string, filename: string, title: string, category: string, mimeType: string, description: string}>
     */
    private function resolveSamples(): array
    {
        $configured = config('demo.samples', []);
        if (! is_array($configured)) {
            return [];
        }

        $samples = [];
        foreach ($configured as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $id = is_string($entry['id'] ?? null) ? $entry['id'] : '';
            $filename = is_string($entry['filename'] ?? null) ? $entry['filename'] : '';
            if ($id === '' || $filename === '') {
                continue;
            }

            $samples[] = [
                'id' => $id,
                'filename' => $filename,
                'title' => is_string($entry['title'] ?? null) ? $entry['title'] : $id,
                'category' => is_string($entry['category'] ?? null) ? $entry['category'] : '',
                'mimeType' => is_string($entry['mimeType'] ?? null) && $entry['mimeType'] !== ''
                    ? $entry['mimeType']
                    : 'application/octet-stream',
                'description' => is_string($entry['description'] ?? null) ? $entry['description'] : '',
            ];
        }

        return $samples;
    }

    private function resolveSampleFilePath(string $filename): ?string
    {
        $safeFilename = basename($filename);
        $baseDir = realpath(storage_path('samples'));
        if ($baseDir === false) {
            return null;
        }

        $resolvedPath = realpath($baseDir.DIRECTORY_SEPARATOR.$safeFilename);
        if ($resolvedPath === false || ! is_file($resolvedPath) || ! $this->isPathWithin($resolvedPath, $baseDir)) {
            return null;
        }

        return $resolvedPath;
    }

    private function copySampleToTemp(string $sourcePath, string $filename): ?string
    {
        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        $suffix = preg_match('/^[A-Za-z0-9]{1,10}$/', $ext) === 1 ? '.'.strtolower($ext) : '';
        $tempBase = @tempnam(sys_get_temp_dir(), 'anagnosis-batch-');
        if (! is_string($tempBase) || $tempBase === '') {
            return null;
        }

        $targetPath = $suffix !== '' ? $tempBase.$suffix : $tempBase;
        if ($targetPath !== $tempBase) {
            @unlink($tempBase);
        }

        if (! @copy($sourcePath, $targetPath)) {
            @unlink($targetPath);

            return null;
        }

        return $targetPath;
    }

    private function isPathWithin(string $candidate, string $directory): bool
    {
        $normalizedCandidate = str_replace('\\', '/', $candidate);
        $normalizedDirectory = rtrim(str_replace('\\', '/', $directory), '/').'/';

        if (PHP_OS_FAMILY === 'Windows') {
            $normalizedCandidate = strtolower($normalizedCandidate);
            $normalizedDirectory = strtolower($normalizedDirectory);
        }

        return str_starts_with($normalizedCandidate, $normalizedDirectory);
    }

    private function errorResponse(
        Request $request,
        string $code,
        string $message,
        int $status,
    ): JsonResponse|RedirectResponse {
        $safeStatus = $status >= 400 && $status < 600 ? $status : 500;

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'code' => $code,
                'message' => $message,
            ], $safeStatus);
        }

        abort($safeStatus, $message);
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private function stringKeyedArray(array $input): array
    {
        $result = [];
        foreach ($input as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
