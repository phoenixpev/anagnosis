<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Phoenixpev\Anagnosis\Actions\DropLinkAction;
use Phoenixpev\Anagnosis\Actions\HandoffAction;
use Phoenixpev\Anagnosis\Contracts\FieldTypeRegistry;
use Phoenixpev\Anagnosis\Contracts\TemplateStore;
use Phoenixpev\Anagnosis\Data\ExecutionTrace;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Data\OcrOptions;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exporters\ExporterRegistry;
use Phoenixpev\Anagnosis\OcrManager;
use Phoenixpev\Anagnosis\Support\OcrSchema;
use Phoenixpev\Anagnosis\Support\WebhookSigner;
use Phoenixpev\Anagnosis\Targets\Attributes\OcrFieldAttribute;
use Phoenixpev\Anagnosis\Targets\Attributes\OcrTargetAttribute;
use Phoenixpev\Anagnosis\Targets\ChainOfCustodyHasher;
use Phoenixpev\Anagnosis\Targets\ModelTargetScaffolder;
use Phoenixpev\Anagnosis\Targets\OcrTarget;
use Phoenixpev\Anagnosis\Targets\OcrTargetRegistry;
use Phoenixpev\Anagnosis\Templates\PatternLearner;
use Phoenixpev\Anagnosis\Templates\TemplateMatcher;
use ReflectionClass;

class DemoPlaygroundController extends Controller
{
    private const string DEMO_CUSTODY_SAMPLE_SCAN_ID = '00000000-0000-4000-8000-000000000001';

    private const string DEMO_CUSTODY_COMMITTED_AT = '2026-12-24T12:00:00.000000Z';

    public function index(
        Request $request,
        TemplateStore $templateStore,
        OcrTargetRegistry $targetRegistry,
        FieldTypeRegistry $fieldTypeRegistry,
        ModelTargetScaffolder $scaffolder,
        ExporterRegistry $exporterRegistry,
        ChainOfCustodyHasher $custodyHasher,
        WebhookSigner $webhookSigner,
    ): Response {
        $templates = $this->loadActiveTemplateModels($request, $templateStore)
            ->map(static fn (OcrTemplateData $template): array => $template->toArray())
            ->values()
            ->all();

        $debugEnabled = $this->isDebugInspectorEnabled();
        $pipelinePayload = $debugEnabled
            ? $this->buildDefaultPipelineInspectorData()
            : ['trace' => null, 'stageSnapshots' => []];

        return Inertia::render('Playground', [
            'templates' => $templates,
            'samples' => $this->resolveSamples(),
            'targets' => $this->buildTargetCatalog($request, $targetRegistry, $fieldTypeRegistry, $scaffolder),
            'debugEnabled' => $debugEnabled,
            'pipelineTrace' => $pipelinePayload['trace'],
            'stageSnapshots' => $pipelinePayload['stageSnapshots'],
            'exportFormats' => DemoWorkspaceController::buildExportFormatCatalog($exporterRegistry),
            'containerLimits' => $this->resolveContainerLimits(),
            'chainOfCustodyPreview' => $this->buildCustodyPreview($custodyHasher),
            'webhookPreview' => $this->buildWebhookPreview($webhookSigner),
        ]);
    }

    public function debugMatch(
        Request $request,
        OcrManager $ocrManager,
        TemplateStore $templateStore,
        TemplateMatcher $templateMatcher,
    ): JsonResponse {
        /** @var array{sample_id: string, template_ids?: list<string>|null} $validated */
        $validated = $request->validate([
            'sample_id' => ['required', 'string', 'max:120'],
            'template_ids' => ['sometimes', 'nullable', 'array', 'max:50'],
            'template_ids.*' => ['string', 'max:128'],
        ]);

        $sample = $this->findAllowedSample($validated['sample_id']);
        if ($sample === null) {
            return response()->json([
                'code' => 'sample_not_found',
                'message' => 'Sample not found.',
            ], 404);
        }

        $resolvedPath = $this->resolveSampleFilePath($sample['filename']);
        $pending = $ocrManager->driver('fixture')->withFixtureKey($sample['id']);
        $scanStartedAt = hrtime(true);

        try {
            if ($resolvedPath !== null) {
                $ocrResult = $pending->scan(OcrDocumentInput::fromPath(
                    path: $resolvedPath,
                    originalFilename: $sample['filename'],
                    mimeType: $sample['mimeType'],
                ));
                $documentImagePath = str_starts_with($sample['mimeType'], 'image/') ? $resolvedPath : null;
            } else {
                // FixtureDriver resolves committed fixture JSON by fixtureKey even before raster samples are generated.
                $ocrResult = $pending->driver()->scan(
                    new OcrDocumentInput(
                        path: '',
                        originalFilename: $sample['filename'],
                        mimeType: $sample['mimeType'],
                        fileHash: '',
                    ),
                    new OcrOptions(fixtureKey: $sample['id']),
                );
                $documentImagePath = null;
            }
        } catch (OcrException $e) {
            if ($e->httpStatus >= 500) {
                report($e);
            }

            return response()->json($e->toArray(), $e->httpStatus);
        }

        $ocrElapsedMs = $this->elapsedMs($scanStartedAt);
        $templates = $this->loadActiveTemplateModels($request, $templateStore);

        $rawFilterIds = $validated['template_ids'] ?? null;
        if (is_array($rawFilterIds) && $rawFilterIds !== []) {
            $allowedIds = array_values(array_filter(
                $rawFilterIds,
                static fn (mixed $value): bool => is_string($value) && trim($value) !== '',
            ));
            $templates = $templates
                ->filter(static fn (OcrTemplateData $template): bool => (
                    ($template->id !== null && in_array($template->id, $allowedIds, true))
                    || in_array($template->slug, $allowedIds, true)
                ))
                ->values();
        }

        $templatesByKey = [];
        foreach ($templates as $template) {
            $key = $template->id !== null && $template->id !== '' ? $template->id : $template->slug;
            $templatesByKey[$key] = $template;
        }

        $matchStartedAt = hrtime(true);
        $matchResult = $templateMatcher->match(
            result: $ocrResult,
            templates: $templates,
            documentImagePath: $documentImagePath,
            dispatchEvents: false,
        );
        $matchElapsedMs = $this->elapsedMs($matchStartedAt);

        $autoApplyThreshold = $this->resolveThreshold('ocr.templates.auto_apply_threshold', 0.85);
        $suggestThreshold = $this->resolveThreshold('ocr.templates.suggest_threshold', 0.60);

        $candidates = [];
        foreach ($matchResult->candidates as $candidate) {
            $template = $templatesByKey[$candidate->templateId] ?? null;
            $shift = $template !== null
                ? $templateMatcher->shiftForTemplate($ocrResult, $template)->toArray()
                : null;

            // TemplateMatcher caps score strictly below autoApplyThreshold when a required anchor fails.
            $candidateDecision = match (true) {
                $candidate->negativeAnchorTriggered => 'none',
                $candidate->score >= $autoApplyThreshold => 'auto_applied',
                $candidate->score >= $suggestThreshold => 'suggested',
                default => 'none',
            };

            $candidates[] = [
                ...$candidate->toArray(),
                'slug' => $template?->slug,
                'shift' => $shift,
                'decision' => $candidateDecision,
            ];
        }

        $debugEnabled = $this->isDebugInspectorEnabled();
        $tracePayload = null;
        $stageSnapshots = [];

        if ($debugEnabled) {
            $stageTimings = $ocrResult->trace->stageTimingsMs;
            $stageTimings['ocr_extract'] = $ocrElapsedMs;
            $stageTimings['template_match'] = $matchElapsedMs;

            $trace = new ExecutionTrace(
                engine: $ocrResult->trace->engine,
                driver: $ocrResult->trace->driver,
                dataLocality: $ocrResult->trace->dataLocality,
                stageTimingsMs: $stageTimings,
                cacheHit: $ocrResult->trace->cacheHit,
                retryCount: $ocrResult->trace->retryCount,
            );

            $tracePayload = $trace->toArray();
            $stageSnapshots = [
                [
                    'stage' => 'ocr_extract',
                    'label' => 'OCR extraction',
                    'duration_ms' => $ocrElapsedMs,
                    'status' => $ocrResult->trace->cacheHit ? 'cached' : 'completed',
                    'summary' => sprintf('Extracted %d page(s) via %s driver.', count($ocrResult->pages), $ocrResult->trace->driver),
                    'metrics' => [
                        'pages' => count($ocrResult->pages),
                        'words' => count($ocrResult->allWords()),
                        'confidence' => round($ocrResult->averageConfidence, 4),
                    ],
                ],
                [
                    'stage' => 'template_match',
                    'label' => 'Template matching',
                    'duration_ms' => $matchElapsedMs,
                    'status' => 'completed',
                    'summary' => sprintf('Scored %d candidate template(s); decision: %s.', count($candidates), $matchResult->decision),
                    'metrics' => [
                        'candidates' => count($candidates),
                        'decision' => $matchResult->decision,
                        'top_score' => round($matchResult->score, 4),
                    ],
                ],
            ];
        }

        return response()->json([
            'sample_id' => $sample['id'],
            'sample_filename' => $sample['filename'],
            'sample_title' => $sample['title'],
            'decision' => $matchResult->decision,
            'applied_template_id' => $matchResult->appliedTemplateId,
            'applied_template_name' => $matchResult->appliedTemplateName,
            'score' => $matchResult->score,
            'shift' => $matchResult->shift?->toArray(),
            'auto_apply_threshold' => $autoApplyThreshold,
            'suggest_threshold' => $suggestThreshold,
            'candidate_count' => count($candidates),
            'candidates' => $candidates,
            'debug_enabled' => $debugEnabled,
            'trace' => $tracePayload,
            'stage_snapshots' => $stageSnapshots,
        ]);
    }

    public function formats(ExporterRegistry $exporterRegistry): JsonResponse
    {
        return response()->json([
            'formats' => DemoWorkspaceController::buildExportFormatCatalog($exporterRegistry),
            'containers' => $this->resolveContainerLimits(),
        ]);
    }

    public function targetPreview(
        Request $request,
        string $target,
        OcrTargetRegistry $targetRegistry,
        FieldTypeRegistry $fieldTypeRegistry,
        ModelTargetScaffolder $scaffolder,
    ): JsonResponse {
        $resolved = $targetRegistry->get($target);
        if ($resolved === null) {
            return response()->json([
                'code' => 'target_not_found',
                'message' => 'OCR target not found.',
            ], 404);
        }

        return response()->json($this->serializeTargetDescriptor(
            $request,
            $resolved,
            $fieldTypeRegistry,
            $scaffolder,
        ));
    }

    public function createHandoff(
        Request $request,
        HandoffAction $handoffAction,
        OcrTargetRegistry $targetRegistry,
    ): JsonResponse {
        if (! $this->hasOcrTable('ocr_drop_links')) {
            return response()->json([
                'code' => 'ocr_tables_missing',
                'message' => 'Drop-link tables are not migrated yet. Run php artisan migrate.',
            ], 503);
        }

        $targetKeys = $targetRegistry->keys();
        $targetRules = ['nullable', 'string', 'max:120'];
        if ($targetKeys !== []) {
            $targetRules[] = Rule::in($targetKeys);
        }

        /** @var array{target_key?: string|null, batch_id?: string|null, max_uploads?: int|null, expires_in_minutes?: int|null} $validated */
        $validated = $request->validate([
            'target_key' => $targetRules,
            'batch_id' => ['nullable', 'uuid'],
            'max_uploads' => ['nullable', 'integer', 'min:1', 'max:10'],
            'expires_in_minutes' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        if (is_string($validated['batch_id'] ?? null) && ! $this->hasOcrTable('ocr_batches')) {
            return response()->json([
                'code' => 'ocr_tables_missing',
                'message' => 'Batch tables are not migrated yet. Run php artisan migrate.',
            ], 503);
        }

        try {
            $created = $handoffAction->create($validated, $request->user());
        } catch (OcrException $e) {
            if ($e->httpStatus >= 500) {
                report($e);
            }

            return response()->json($e->toArray(), $this->safeHttpStatus($e->httpStatus));
        }

        return response()->json([
            'id' => $created['id'],
            'url' => $created['url'],
            'qr_url' => $created['qr_url'],
            'upload_url' => $created['upload_url'],
            'target_key' => $created['target_key'],
            'max_uploads' => $created['max_uploads'],
            'upload_count' => $created['upload_count'],
            'remaining_uploads' => $created['remaining_uploads'],
            'expires_at' => $created['expires_at'],
        ], 201);
    }

    public function createDropLink(
        Request $request,
        DropLinkAction $dropLinkAction,
        OcrTargetRegistry $targetRegistry,
    ): JsonResponse {
        if (! $this->hasOcrTable('ocr_drop_links')) {
            return response()->json([
                'code' => 'ocr_tables_missing',
                'message' => 'Drop-link tables are not migrated yet. Run php artisan migrate.',
            ], 503);
        }

        $targetKeys = $targetRegistry->keys();
        $targetRules = ['nullable', 'string', 'max:120'];
        if ($targetKeys !== []) {
            $targetRules[] = Rule::in($targetKeys);
        }

        /** @var array{target_key?: string|null, batch_id?: string|null, max_uploads?: int|null, expires_in_minutes?: int|null, expires_at?: string|null} $validated */
        $validated = $request->validate([
            'target_key' => $targetRules,
            'batch_id' => ['nullable', 'uuid'],
            'max_uploads' => ['nullable', 'integer', 'min:1', 'max:100'],
            'expires_in_minutes' => ['nullable', 'integer', 'min:1', 'max:10080'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);

        if (is_string($validated['batch_id'] ?? null) && ! $this->hasOcrTable('ocr_batches')) {
            return response()->json([
                'code' => 'ocr_tables_missing',
                'message' => 'Batch tables are not migrated yet. Run php artisan migrate.',
            ], 503);
        }

        try {
            $created = $dropLinkAction->create($validated, $request->user());
        } catch (OcrException $e) {
            if ($e->httpStatus >= 500) {
                report($e);
            }

            return response()->json($e->toArray(), $this->safeHttpStatus($e->httpStatus));
        }

        return response()->json([
            'id' => $created['id'],
            'url' => $created['url'],
            'upload_url' => $created['upload_url'],
            'target_key' => $created['target_key'],
            'max_uploads' => $created['max_uploads'],
            'upload_count' => $created['upload_count'],
            'remaining_uploads' => $created['remaining_uploads'],
            'expires_at' => $created['expires_at'],
        ], 201);
    }

    public function learnPreview(
        Request $request,
        TemplateStore $templateStore,
        PatternLearner $patternLearner,
    ): JsonResponse {
        /** @var array{template_id: string, corrections: list<array<string, mixed>>} $validated */
        $validated = $request->validate([
            'template_id' => ['required', 'string', 'max:128'],
            'corrections' => ['required', 'array', 'min:1', 'max:200'],
            'corrections.*.field_key' => ['required', 'string', 'max:120'],
            'corrections.*.corrected_value' => ['required', 'string', 'max:4000'],
            'corrections.*.original_value' => ['nullable', 'string', 'max:4000'],
            'corrections.*.original_bbox' => ['nullable', 'array'],
            'corrections.*.original_bbox.x' => ['required_with:corrections.*.original_bbox', 'numeric', 'between:0,1'],
            'corrections.*.original_bbox.y' => ['required_with:corrections.*.original_bbox', 'numeric', 'between:0,1'],
            'corrections.*.original_bbox.w' => ['required_with:corrections.*.original_bbox', 'numeric', 'between:0,1'],
            'corrections.*.original_bbox.h' => ['required_with:corrections.*.original_bbox', 'numeric', 'between:0,1'],
            'corrections.*.corrected_bbox' => ['nullable', 'array'],
            'corrections.*.corrected_bbox.x' => ['required_with:corrections.*.corrected_bbox', 'numeric', 'between:0,1'],
            'corrections.*.corrected_bbox.y' => ['required_with:corrections.*.corrected_bbox', 'numeric', 'between:0,1'],
            'corrections.*.corrected_bbox.w' => ['required_with:corrections.*.corrected_bbox', 'numeric', 'between:0,1'],
            'corrections.*.corrected_bbox.h' => ['required_with:corrections.*.corrected_bbox', 'numeric', 'between:0,1'],
            'corrections.*.page' => ['nullable', 'integer', 'min:1'],
            'corrections.*.anchor_text' => ['nullable', 'string', 'max:200'],
            'corrections.*.zone_id' => ['nullable', 'string', 'max:120'],
            'corrections.*.context_text' => ['nullable', 'string', 'max:4000'],
        ]);

        $templateKey = $validated['template_id'];
        $template = $this->loadActiveTemplateModels($request, $templateStore)
            ->first(static fn (OcrTemplateData $candidate): bool => (
                $candidate->id === $templateKey || $candidate->slug === $templateKey
            ));

        if (! $template instanceof OcrTemplateData) {
            return response()->json([
                'code' => 'template_not_found',
                'message' => 'Template not found.',
            ], 404);
        }

        $normalized = $this->normalizeLearnerCorrections($validated['corrections']);
        $suggestions = $patternLearner->suggestUpdates($template, $normalized);
        $previewTemplate = $patternLearner->applySuggestions($template, $suggestions, true);
        $previewZones = is_array($previewTemplate->definition['zones'] ?? null)
            ? array_values($previewTemplate->definition['zones'])
            : [];

        return response()->json([
            'template_id' => $template->id,
            'template_slug' => $template->slug,
            'dry_run' => true,
            'persisted' => false,
            'base_version' => $template->version,
            'preview_version' => $previewTemplate->version,
            'suggestion_count' => count($suggestions),
            'suggestions' => $suggestions,
            'preview_zones' => $previewZones,
        ]);
    }

    public function custodyPreview(Request $request, ChainOfCustodyHasher $custodyHasher): JsonResponse
    {
        /** @var array{
         *     scan_id?: string,
         *     file_hash?: string,
         *     template_version?: int|null,
         *     driver?: string,
         *     previous_hash?: string|null,
         *     committed_at?: string,
         *     extracted_payload?: array<array-key, mixed>
         * } $validated
         */
        $validated = $request->validate([
            'scan_id' => ['sometimes', 'string', 'max:120'],
            'file_hash' => ['sometimes', 'string', 'regex:/^[0-9a-fA-F]{64}$/'],
            'template_version' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000'],
            'driver' => ['sometimes', 'string', 'max:64'],
            'previous_hash' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9a-fA-F]{64}$/'],
            'committed_at' => ['sometimes', 'date'],
            'extracted_payload' => ['sometimes', 'array', 'max:50'],
        ]);

        try {
            return response()->json($this->buildCustodyPreview($custodyHasher, $validated));
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'code' => 'invalid_custody_preview',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function webhookPreview(Request $request, WebhookSigner $webhookSigner): JsonResponse
    {
        /** @var array{event?: string, payload?: array<array-key, mixed>, timestamp?: int} $validated */
        $validated = $request->validate([
            'event' => ['sometimes', 'string', 'max:120', 'regex:/^[a-z0-9._\-]+$/i'],
            'payload' => ['sometimes', 'array', 'max:50'],
            'timestamp' => ['sometimes', 'integer', 'min:0', 'max:999999999999'],
        ]);

        try {
            return response()->json($this->buildWebhookPreview($webhookSigner, $validated));
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'code' => 'invalid_webhook_preview',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildTargetCatalog(
        Request $request,
        OcrTargetRegistry $targetRegistry,
        FieldTypeRegistry $fieldTypeRegistry,
        ModelTargetScaffolder $scaffolder,
    ): array {
        $catalog = [];

        foreach ($targetRegistry->all() as $target) {
            $catalog[] = $this->serializeTargetDescriptor($request, $target, $fieldTypeRegistry, $scaffolder);
        }

        return $catalog;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeTargetDescriptor(
        Request $request,
        OcrTarget $target,
        FieldTypeRegistry $fieldTypeRegistry,
        ModelTargetScaffolder $scaffolder,
    ): array {
        $schema = $target->toSchemaArray($fieldTypeRegistry);
        $modelClass = $target->getModelClass();

        $fieldRules = [];
        foreach ($target->getFields() as $field) {
            $serializedFieldRules = $this->serializeRules($field->getRules());
            if ($serializedFieldRules !== []) {
                $fieldRules[$field->key()] = $serializedFieldRules;
            }
        }

        $targetRules = [];
        foreach ($target->getRules() as $ruleKey => $rules) {
            $targetRules[$ruleKey] = $this->serializeRules($rules);
        }

        $scaffoldedFields = [];
        $attributeMetadata = [
            'has_target_attribute' => false,
            'target_attribute' => null,
            'field_attribute_count' => 0,
            'field_attributes' => [],
        ];

        // Strictly inspect only model classes already registered in OcrTargetRegistry.
        if ($modelClass !== null && class_exists($modelClass) && is_subclass_of($modelClass, Model::class)) {
            $reflection = new ReflectionClass($modelClass);
            if (! $reflection->isAbstract()) {
                $attributeMetadata = $this->inspectModelAttributes($reflection);

                try {
                    $scaffolded = $scaffolder->fromModel($modelClass)->toSchemaArray($fieldTypeRegistry);
                    $scaffoldedFields = $scaffolded['fields'];
                } catch (\Throwable) {
                    $scaffoldedFields = [];
                }
            }
        }

        $fields = [];
        foreach ($schema['fields'] as $field) {
            $fieldKey = is_string($field['key'] ?? null) ? $field['key'] : '';
            $field['rules'] = $fieldRules[$fieldKey] ?? [];
            $fields[] = $field;
        }

        return [
            ...$schema,
            'fields' => $fields,
            'model_name' => $modelClass !== null ? class_basename($modelClass) : null,
            'can_create' => $target->isAuthorized($request->user(), null, 'create'),
            'rules' => $targetRules,
            'field_rules' => $fieldRules,
            'scaffolded_fields' => $scaffoldedFields,
            'attribute_metadata' => $attributeMetadata,
        ];
    }

    /**
     * @param  ReflectionClass<Model>  $reflection
     * @return array{
     *     has_target_attribute: bool,
     *     target_attribute: array{key: ?string, label: ?string, description: ?string}|null,
     *     field_attribute_count: int,
     *     field_attributes: array<string, array{type: string, label: ?string, required: bool, nullable: ?bool, sensitive: bool, pii: bool, rules: list<string>, format: ?string}>
     * }
     */
    private function inspectModelAttributes(ReflectionClass $reflection): array
    {
        $targetAttr = null;
        $targetAttributes = $reflection->getAttributes(OcrTargetAttribute::class);
        if ($targetAttributes !== []) {
            $instance = $targetAttributes[0]->newInstance();
            $targetAttr = [
                'key' => $instance->key,
                'label' => $instance->label,
                'description' => $instance->description,
            ];
        }

        $fieldAttributes = [];
        foreach ($reflection->getProperties() as $property) {
            $attrs = $property->getAttributes(OcrFieldAttribute::class);
            if ($attrs === []) {
                continue;
            }

            $attr = $attrs[0]->newInstance();
            $fieldAttributes[$property->getName()] = [
                'type' => $attr->type,
                'label' => $attr->label,
                'required' => $attr->required,
                'nullable' => $attr->nullable,
                'sensitive' => $attr->sensitive,
                'pii' => $attr->pii,
                'rules' => $this->serializeRules($attr->rules),
                'format' => $attr->format,
            ];
        }

        return [
            'has_target_attribute' => $targetAttr !== null,
            'target_attribute' => $targetAttr,
            'field_attribute_count' => count($fieldAttributes),
            'field_attributes' => $fieldAttributes,
        ];
    }

    /**
     * @param  list<mixed>|string  $rules
     * @return list<string>
     */
    private function serializeRules(array|string $rules): array
    {
        $items = is_string($rules) ? explode('|', $rules) : $rules;
        $serialized = [];

        foreach ($items as $rule) {
            if (is_string($rule)) {
                $trimmed = trim($rule);
                if ($trimmed !== '') {
                    $serialized[] = $trimmed;
                }

                continue;
            }

            if (is_object($rule)) {
                $serialized[] = class_basename($rule);
            }
        }

        return $serialized;
    }

    /**
     * @return array{trace: array<string, mixed>, stageSnapshots: list<array<string, mixed>>}
     */
    private function buildDefaultPipelineInspectorData(): array
    {
        $rawDriver = config('ocr.default', 'fixture');
        $activeDriver = is_string($rawDriver) && $rawDriver !== '' ? $rawDriver : 'fixture';
        $locality = match ($activeDriver) {
            'browser_wasm' => DataLocality::Browser,
            'remote_http' => DataLocality::SelfHosted,
            default => DataLocality::LocalServer,
        };

        $trace = new ExecutionTrace(
            engine: 'anagnosis-v2-pipeline',
            driver: $activeDriver,
            dataLocality: $locality,
            stageTimingsMs: [
                'security_validation' => 1.2,
                'preprocess' => 4.8,
                'ocr_extract' => 12.4,
                'layout_segment' => 3.6,
                'template_match' => 2.1,
                'post_process' => 1.4,
            ],
            cacheHit: false,
            retryCount: 0,
        );

        $stageSnapshots = [
            [
                'stage' => 'security_validation',
                'label' => 'Security validation',
                'duration_ms' => 1.2,
                'status' => 'completed',
                'summary' => 'Verified magic-byte MIME, size limits, and PDF safety bounds.',
                'metrics' => ['mime_checked' => true, 'av_hook_active' => config('ocr.security.antivirus_hook') !== null],
            ],
            [
                'stage' => 'preprocess',
                'label' => 'Optical preprocess',
                'duration_ms' => 4.8,
                'status' => 'completed',
                'summary' => 'Normalized contrast, orientation, and deskew metadata.',
                'metrics' => ['profile' => (string) config('ocr.default_profile', 'balanced')],
            ],
            [
                'stage' => 'ocr_extract',
                'label' => 'OCR extraction',
                'duration_ms' => 12.4,
                'status' => 'completed',
                'summary' => "Deterministic stage timing preview for driver '{$activeDriver}'.",
                'metrics' => ['driver' => $activeDriver, 'data_locality' => $locality->value],
            ],
            [
                'stage' => 'layout_segment',
                'label' => 'Layout segmentation',
                'duration_ms' => 3.6,
                'status' => 'completed',
                'summary' => 'Segmented columns, headers/footers, and table cell candidates.',
                'metrics' => ['segmenter' => 'xy_cut'],
            ],
            [
                'stage' => 'template_match',
                'label' => 'Template match & alignment',
                'duration_ms' => 2.1,
                'status' => 'completed',
                'summary' => 'Evaluated anchor geometry, negative anchors, and shift vector.',
                'metrics' => [
                    'auto_apply_threshold' => $this->resolveThreshold('ocr.templates.auto_apply_threshold', 0.85),
                    'suggest_threshold' => $this->resolveThreshold('ocr.templates.suggest_threshold', 0.60),
                ],
            ],
            [
                'stage' => 'post_process',
                'label' => 'Post-process & PII scan',
                'duration_ms' => 1.4,
                'status' => 'completed',
                'summary' => 'Applied confidence warnings and deterministic PII/field checks.',
                'metrics' => ['zero_egress' => true],
            ],
        ];

        return [
            'trace' => $trace->toArray(),
            'stageSnapshots' => $stageSnapshots,
        ];
    }

    /**
     * @param  array{
     *     scan_id?: string,
     *     file_hash?: string,
     *     template_version?: int|null,
     *     driver?: string,
     *     previous_hash?: string|null,
     *     committed_at?: string,
     *     extracted_payload?: array<array-key, mixed>
     * }  $input
     * @return array{
     *     algorithm: string,
     *     schema_version: int,
     *     scan_id: string,
     *     file_hash: string,
     *     template_version: ?int,
     *     driver: string,
     *     payload_hash: string,
     *     previous_hash: ?string,
     *     committed_at: string,
     *     chain_hash: string,
     *     verified: bool
     * }
     */
    private function buildCustodyPreview(ChainOfCustodyHasher $custodyHasher, array $input = []): array
    {
        $scanId = is_string($input['scan_id'] ?? null) && trim($input['scan_id']) !== ''
            ? trim($input['scan_id'])
            : self::DEMO_CUSTODY_SAMPLE_SCAN_ID;
        $fileHash = is_string($input['file_hash'] ?? null) && trim($input['file_hash']) !== ''
            ? strtolower(trim($input['file_hash']))
            : hash('sha256', 'anagnosis-demo-sample:03-acme-invoice-1');
        $templateVersion = array_key_exists('template_version', $input) ? $input['template_version'] : 1;
        $driver = is_string($input['driver'] ?? null) && trim($input['driver']) !== ''
            ? strtolower(trim($input['driver']))
            : 'fixture';
        $previousHash = is_string($input['previous_hash'] ?? null) && trim($input['previous_hash']) !== ''
            ? strtolower(trim($input['previous_hash']))
            : null;
        $committedAt = is_string($input['committed_at'] ?? null) && trim($input['committed_at']) !== ''
            ? trim($input['committed_at'])
            : self::DEMO_CUSTODY_COMMITTED_AT;
        $extractedPayload = is_array($input['extracted_payload'] ?? null)
            ? $input['extracted_payload']
            : [
                'invoice_number' => 'INV-2026-001',
                'currency' => 'GBP',
                'total_amount' => '504.00',
            ];

        $payloadHash = $custodyHasher->hashPayload($extractedPayload);
        $chainHash = $custodyHasher->hash(
            fileHash: $fileHash,
            scanId: $scanId,
            templateVersion: $templateVersion,
            driver: $driver,
            extractedPayloadHash: $payloadHash,
            previousHash: $previousHash,
            committedAt: $committedAt,
        );

        return [
            'algorithm' => 'sha256',
            'schema_version' => 1,
            'scan_id' => $scanId,
            'file_hash' => $fileHash,
            'template_version' => $templateVersion,
            'driver' => $driver,
            'payload_hash' => $payloadHash,
            'previous_hash' => $previousHash,
            'committed_at' => $committedAt,
            'chain_hash' => $chainHash,
            'verified' => $custodyHasher->verify(
                expectedHash: $chainHash,
                fileHash: $fileHash,
                scanId: $scanId,
                templateVersion: $templateVersion,
                driver: $driver,
                extractedPayloadHash: $payloadHash,
                previousHash: $previousHash,
                committedAt: $committedAt,
            ),
        ];
    }

    /**
     * @param  array{event?: string, payload?: array<array-key, mixed>, timestamp?: int}  $input
     * @return array{
     *     signature_header: string,
     *     algorithm: string,
     *     tolerance_seconds: int,
     *     event: string,
     *     timestamp: int,
     *     payload_preview: string,
     *     signature: string,
     *     verified: bool,
     *     within_live_replay_window: bool,
     *     ephemeral_preview_only: bool
     * }
     */
    private function buildWebhookPreview(WebhookSigner $webhookSigner, array $input = []): array
    {
        $event = is_string($input['event'] ?? null) && trim($input['event']) !== ''
            ? trim($input['event'])
            : 'ocr.extraction.approved';
        $timestamp = is_int($input['timestamp'] ?? null) ? $input['timestamp'] : time();
        $payload = is_array($input['payload'] ?? null)
            ? $input['payload']
            : [
                'event' => $event,
                'target_key' => 'invoice',
                'status' => 'committed',
            ];

        $payloadJson = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        // Always use a non-secret display key; never read or expose ocr.webhooks.signing_secret.
        $previewKey = 'demo-preview-'.hash('sha256', 'anagnosis-demo-webhook-preview');
        $signature = $webhookSigner->sign($payloadJson, $previewKey, $timestamp);

        return [
            'signature_header' => WebhookSigner::SIGNATURE_HEADER,
            'algorithm' => 'hmac-sha256',
            'tolerance_seconds' => WebhookSigner::DEFAULT_TOLERANCE_SECONDS,
            'event' => $event,
            'timestamp' => $timestamp,
            'payload_preview' => $payloadJson,
            'signature' => $signature,
            'verified' => $webhookSigner->verify(
                payload: $payloadJson,
                signatureHeader: $signature,
                secret: $previewKey,
                toleranceSeconds: WebhookSigner::DEFAULT_TOLERANCE_SECONDS,
                now: $timestamp,
            ),
            'within_live_replay_window' => abs(time() - $timestamp) <= WebhookSigner::DEFAULT_TOLERANCE_SECONDS,
            'ephemeral_preview_only' => true,
        ];
    }

    /**
     * @return array{
     *     allow_container_uploads: bool,
     *     max_container_files: int,
     *     max_container_nesting_depth: int,
     *     max_container_uncompressed_kb: int,
     *     allowed_mime_types: list<string>
     * }
     */
    private function resolveContainerLimits(): array
    {
        $rawMimes = config('ocr.security.allowed_mime_types', []);
        $allowedMimes = is_array($rawMimes)
            ? array_values(array_filter($rawMimes, 'is_string'))
            : [];

        return [
            'allow_container_uploads' => (bool) config('ocr.security.allow_container_uploads', false),
            'max_container_files' => $this->resolvePositiveInt('ocr.limits.max_container_files', 25),
            'max_container_nesting_depth' => $this->resolvePositiveInt('ocr.limits.max_container_nesting_depth', 2),
            'max_container_uncompressed_kb' => $this->resolvePositiveInt('ocr.limits.max_container_uncompressed_kb', 51200),
            'allowed_mime_types' => $allowedMimes,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $corrections
     * @return list<array{
     *     field_key: string,
     *     corrected_value: string,
     *     original_value?: ?string,
     *     original_bbox?: array{x: float, y: float, w: float, h: float}|null,
     *     corrected_bbox?: array{x: float, y: float, w: float, h: float}|null,
     *     page?: int,
     *     anchor_text?: ?string,
     *     zone_id?: ?string,
     *     context_text?: ?string
     * }>
     */
    private function normalizeLearnerCorrections(array $corrections): array
    {
        $normalized = [];

        foreach ($corrections as $entry) {
            $fieldKey = is_string($entry['field_key'] ?? null) ? trim($entry['field_key']) : '';
            $correctedValue = is_string($entry['corrected_value'] ?? null) ? $entry['corrected_value'] : null;

            if ($fieldKey === '' || $correctedValue === null) {
                continue;
            }

            /** @var array{
             *     field_key: string,
             *     corrected_value: string,
             *     original_value?: ?string,
             *     original_bbox?: array{x: float, y: float, w: float, h: float}|null,
             *     corrected_bbox?: array{x: float, y: float, w: float, h: float}|null,
             *     page?: int,
             *     anchor_text?: ?string,
             *     zone_id?: ?string,
             *     context_text?: ?string
             * } $item
             */
            $item = [
                'field_key' => $fieldKey,
                'corrected_value' => $correctedValue,
            ];

            if (is_string($entry['original_value'] ?? null)) {
                $item['original_value'] = $entry['original_value'];
            }

            $originalBbox = $this->normalizeBbox($entry['original_bbox'] ?? null);
            if ($originalBbox !== null) {
                $item['original_bbox'] = $originalBbox;
            }

            $correctedBbox = $this->normalizeBbox($entry['corrected_bbox'] ?? null);
            if ($correctedBbox !== null) {
                $item['corrected_bbox'] = $correctedBbox;
            }

            if (is_int($entry['page'] ?? null) && $entry['page'] > 0) {
                $item['page'] = $entry['page'];
            }

            if (is_string($entry['anchor_text'] ?? null)) {
                $item['anchor_text'] = $entry['anchor_text'];
            }

            if (is_string($entry['zone_id'] ?? null) && trim($entry['zone_id']) !== '') {
                $item['zone_id'] = trim($entry['zone_id']);
            }

            if (is_string($entry['context_text'] ?? null)) {
                $item['context_text'] = $entry['context_text'];
            }

            $normalized[] = $item;
        }

        return $normalized;
    }

    /**
     * @return array{x: float, y: float, w: float, h: float}|null
     */
    private function normalizeBbox(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        foreach (['x', 'y', 'w', 'h'] as $coord) {
            if (! isset($raw[$coord]) || (! is_int($raw[$coord]) && ! is_float($raw[$coord]) && ! is_numeric($raw[$coord]))) {
                return null;
            }
        }

        return [
            'x' => (float) $raw['x'],
            'y' => (float) $raw['y'],
            'w' => (float) $raw['w'],
            'h' => (float) $raw['h'],
        ];
    }

    private function isDebugInspectorEnabled(): bool
    {
        if (app()->isProduction() && ! app()->hasDebugModeEnabled()) {
            return false;
        }

        $configured = config('demo.debug_inspector');
        if (is_bool($configured)) {
            return $configured;
        }

        return app()->environment('local', 'testing');
    }

    private function hasOcrTable(string $table): bool
    {
        try {
            return Schema::connection(OcrSchema::connection())->hasTable($table);
        } catch (\Throwable) {
            return false;
        }
    }

    private function elapsedMs(int|float $startedAtNs): float
    {
        return round(max(0.0, (hrtime(true) - $startedAtNs) / 1_000_000.0), 2);
    }

    private function safeHttpStatus(int $status): int
    {
        return $status >= 400 && $status < 600 ? $status : 500;
    }

    private function resolvePositiveInt(string $configKey, int $default): int
    {
        $raw = config($configKey, $default);

        return is_int($raw) || is_numeric($raw) ? max(1, (int) $raw) : $default;
    }

    /**
     * @return Collection<int, OcrTemplateData>
     */
    private function loadActiveTemplateModels(Request $request, TemplateStore $templateStore): Collection
    {
        $owner = $this->resolveOwner($request);

        try {
            return $templateStore->activeFor($owner)->values();
        } catch (\Throwable) {
            return new Collection;
        }
    }

    private function resolveOwner(Request $request): ?Model
    {
        $user = $request->user();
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

    /**
     * @return array{id: string, filename: string, title: string, category: string, mimeType: string, description: string}|null
     */
    private function findAllowedSample(string $requested): ?array
    {
        foreach ($this->resolveSamples() as $sample) {
            if ($requested === $sample['id'] || $requested === $sample['filename']) {
                return $sample;
            }
        }

        return null;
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

    private function resolveThreshold(string $configKey, float $default): float
    {
        $raw = config($configKey, $default);
        $value = is_int($raw) || is_float($raw) || is_numeric($raw) ? (float) $raw : $default;

        return max(0.0, min(1.0, $value));
    }
}
