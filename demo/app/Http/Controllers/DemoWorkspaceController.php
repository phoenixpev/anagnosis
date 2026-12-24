<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Invoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Phoenixpev\Anagnosis\Actions\ListAuditLogsAction;
use Phoenixpev\Anagnosis\Ai\OcrAiManager;
use Phoenixpev\Anagnosis\Contracts\TemplateStore;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Enums\ExportFormat;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exporters\ExporterRegistry;
use Phoenixpev\Anagnosis\Http\Resources\AuditLogResource;
use Phoenixpev\Anagnosis\Models\OcrBatch;
use Phoenixpev\Anagnosis\Models\OcrTemplateVariant;
use Phoenixpev\Anagnosis\Support\OcrSchema;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DemoWorkspaceController extends Controller
{
    public function quickScan(
        Request $request,
        ExporterRegistry $exporterRegistry,
        OcrAiManager $aiManager,
    ): Response {
        return Inertia::render('QuickScan', [
            'batchCount' => $this->countOwnedBatches($request),
            'aiPromptsEnabled' => $this->isAiPromptsEnabled(),
            'hasRedactionPdfSupport' => true,
            'availableExportFormats' => self::buildExportFormatCatalog($exporterRegistry),
            'aiCompareProviders' => self::buildAiCompareProviders($aiManager),
            'zeroServerImageDefault' => $this->isZeroServerImageDefault(),
        ]);
    }

    public function vault(Request $request, TemplateStore $templateStore): Response
    {
        return Inertia::render('Vault', [
            'templates' => $this->loadActiveTemplates($request, $templateStore),
            'batchCount' => $this->countOwnedBatches($request),
            'aiPromptsEnabled' => $this->isAiPromptsEnabled(),
            'hasRedactionPdfSupport' => true,
            'driftThreshold' => $this->resolveDriftThreshold(),
        ]);
    }

    public function importer(
        Request $request,
        TemplateStore $templateStore,
        ExporterRegistry $exporterRegistry,
        OcrAiManager $aiManager,
    ): Response {
        return Inertia::render('Importer', [
            'targetKey' => 'invoice',
            'templates' => $this->loadActiveTemplates($request, $templateStore),
            'batchCount' => $this->countOwnedBatches($request),
            'aiPromptsEnabled' => $this->isAiPromptsEnabled(),
            'hasRedactionPdfSupport' => true,
            'availableExportFormats' => self::buildExportFormatCatalog($exporterRegistry),
            'aiCompareProviders' => self::buildAiCompareProviders($aiManager),
            'zeroServerImageDefault' => $this->isZeroServerImageDefault(),
        ]);
    }

    public function records(Request $request): Response
    {
        $records = [];

        if (DemoRecordsController::userCanViewRecords($request->user()) && Schema::hasTable('invoices')) {
            $records = Invoice::query()
                ->with(['vendor', 'address', 'items', 'tags'])
                ->latest('id')
                ->get()
                ->map(static fn (Invoice $invoice): array => DemoRecordsController::serializeInvoice($invoice))
                ->values()
                ->all();
        }

        return Inertia::render('Records', [
            'records' => $records,
        ]);
    }

    public function batch(): Response
    {
        return Inertia::render('Batch');
    }

    public function playground(): Response
    {
        return Inertia::render('Playground');
    }

    public function auditLogs(Request $request, ListAuditLogsAction $listAuditLogs): Response
    {
        $filters = [
            'action' => is_string($request->query('action')) ? $request->query('action') : null,
            'data_locality' => is_string($request->query('data_locality')) ? $request->query('data_locality') : null,
            'ai_provider' => is_string($request->query('ai_provider')) ? $request->query('ai_provider') : null,
        ];

        try {
            $paginator = $listAuditLogs->execute(
                user: $request->user(),
                filters: $filters,
                perPage: $request->integer('per_page', 25),
                page: $request->integer('page', 1),
            );
        } catch (OcrException $e) {
            $status = $e->httpStatus >= 400 && $e->httpStatus < 600 ? $e->httpStatus : 500;

            if ($status >= 500) {
                report($e);
            }

            abort($status, $e->getMessage());
        }

        $auditLogs = AuditLogResource::collection($paginator)->resolve($request);
        $auditLogsMeta = [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];

        return Inertia::render('AuditLogs', [
            'auditLogs' => array_values($auditLogs),
            'auditLogsMeta' => $auditLogsMeta,
            'filters' => $filters,
            'tableAvailable' => Schema::connection(OcrSchema::connection())->hasTable('ocr_audit_logs'),
        ]);
    }

    public function sample(string $sample): BinaryFileResponse
    {
        $allowedEntry = $this->findAllowedSample($sample);

        if ($allowedEntry === null) {
            abort(404, 'Sample file not found.');
        }

        $safeFilename = basename($allowedEntry['filename']);
        $baseDir = realpath(storage_path('samples'));

        if ($baseDir === false) {
            abort(404, 'Sample directory not found.');
        }

        $resolvedPath = realpath($baseDir.DIRECTORY_SEPARATOR.$safeFilename);

        if ($resolvedPath === false || ! is_file($resolvedPath) || ! $this->isPathWithin($resolvedPath, $baseDir)) {
            abort(404, 'Sample file not available. Run php artisan demo:generate-samples.');
        }

        return response()->file($resolvedPath, [
            'Content-Type' => $allowedEntry['mimeType'],
            'Content-Disposition' => 'inline; filename="'.$safeFilename.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadActiveTemplates(Request $request, TemplateStore $templateStore): array
    {
        $owner = $this->resolveOwner($request);

        try {
            $templates = $templateStore->activeFor($owner)
                ->map(static fn (OcrTemplateData $template): array => $template->toArray())
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }

        $variantsByTemplateId = $this->loadVariantsByTemplateId($templates);

        return array_map(
            static function (array $template) use ($variantsByTemplateId): array {
                $id = is_string($template['id'] ?? null) ? $template['id'] : null;
                $template['variants'] = $id !== null ? ($variantsByTemplateId[$id] ?? []) : [];

                return $template;
            },
            $templates,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $templates
     * @return array<string, list<array<string, mixed>>>
     */
    private function loadVariantsByTemplateId(array $templates): array
    {
        $templateIds = [];
        foreach ($templates as $template) {
            $id = $template['id'] ?? null;
            if (is_string($id) && Str::isUuid($id)) {
                $templateIds[] = $id;
            }
        }

        if ($templateIds === []) {
            return [];
        }

        try {
            if (! Schema::connection(OcrSchema::connection())->hasTable('ocr_template_variants')) {
                return [];
            }

            $variants = OcrTemplateVariant::query()
                ->whereIn('template_id', array_values(array_unique($templateIds)))
                ->orderBy('label')
                ->get();
        } catch (\Throwable) {
            return [];
        }

        $grouped = [];
        foreach ($variants as $variant) {
            $grouped[$variant->template_id][] = [
                'id' => $variant->id,
                'template_id' => $variant->template_id,
                'label' => $variant->label,
                'definition' => $variant->definition,
                'visual_hashes' => $variant->visual_hashes,
                'regression_snapshots' => $variant->regression_snapshots,
                'is_active' => $variant->is_active,
                'created_at' => $variant->created_at?->toIso8601String(),
                'updated_at' => $variant->updated_at?->toIso8601String(),
            ];
        }

        return $grouped;
    }

    private function countOwnedBatches(Request $request): int
    {
        $owner = $this->resolveOwner($request);
        if ($owner === null) {
            return 0;
        }

        $ownerKey = $owner->getKey();
        if (! is_string($ownerKey) && ! is_int($ownerKey)) {
            return 0;
        }

        try {
            if (! Schema::connection(OcrSchema::connection())->hasTable('ocr_batches')) {
                return 0;
            }

            return OcrBatch::query()
                ->where('owner_type', $owner->getMorphClass())
                ->where('owner_id', OcrSchema::morphKeyType() === 'string' ? (string) $ownerKey : $ownerKey)
                ->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Build the full 14-format export catalog backed by ExporterRegistry metadata.
     *
     * @return list<array{
     *     format: string,
     *     label: string,
     *     mime_type: string,
     *     extension: string,
     *     version: 'v1.0'|'v2.0',
     *     available: bool
     * }>
     */
    public static function buildExportFormatCatalog(ExporterRegistry $exporterRegistry): array
    {
        $catalog = [];

        foreach (ExportFormat::cases() as $format) {
            [$label, $defaultMime, $defaultExtension] = match ($format) {
                ExportFormat::Txt => ['Plain Text', 'text/plain; charset=UTF-8', 'txt'],
                ExportFormat::Md => ['Markdown', 'text/markdown; charset=UTF-8', 'md'],
                ExportFormat::Json => ['JSON', 'application/json; charset=UTF-8', 'json'],
                ExportFormat::Csv => ['CSV', 'text/csv; charset=UTF-8', 'csv'],
                ExportFormat::Tsv => ['TSV', 'text/tab-separated-values; charset=UTF-8', 'tsv'],
                ExportFormat::Xlsx => ['Excel (XLSX)', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xlsx'],
                ExportFormat::Pdf => ['Searchable PDF', 'application/pdf', 'pdf'],
                ExportFormat::Pdfa => ['PDF/A-2b Archive', 'application/pdf', 'pdf'],
                ExportFormat::Hocr => ['hOCR (HTML)', 'text/vnd.hocr+html; charset=UTF-8', 'hocr'],
                ExportFormat::Alto => ['ALTO XML', 'application/xml; charset=UTF-8', 'alto.xml'],
                ExportFormat::PageXml => ['PAGE XML', 'application/xml; charset=UTF-8', 'page.xml'],
                ExportFormat::Vcf => ['vCard (VCF)', 'text/vcard; charset=UTF-8', 'vcf'],
                ExportFormat::Ics => ['iCalendar (ICS)', 'text/calendar; charset=UTF-8', 'ics'],
                ExportFormat::AuditPdf => ['Audit PDF', 'application/pdf', 'audit.pdf'],
            };

            $version = match ($format) {
                ExportFormat::Txt,
                ExportFormat::Md,
                ExportFormat::Json,
                ExportFormat::Csv,
                ExportFormat::Tsv,
                ExportFormat::Pdf => 'v1.0',
                ExportFormat::Xlsx,
                ExportFormat::Pdfa,
                ExportFormat::Hocr,
                ExportFormat::Alto,
                ExportFormat::PageXml,
                ExportFormat::Vcf,
                ExportFormat::Ics,
                ExportFormat::AuditPdf => 'v2.0',
            };

            $exporter = $exporterRegistry->get($format);

            $catalog[] = [
                'format' => $format->value,
                'label' => $label,
                'mime_type' => $exporter !== null ? $exporter->mimeType() : $defaultMime,
                'extension' => $exporter !== null ? $exporter->extension() : $defaultExtension,
                'version' => $version,
                'available' => $exporter !== null,
            ];
        }

        return $catalog;
    }

    /**
     * Return configured AI comparison providers and privacy profiles with zero network egress.
     *
     * @return list<array{
     *     key: string,
     *     label: string,
     *     locality: string,
     *     requires_consent: bool,
     *     endpoint_region: ?string,
     *     privacy_policy_url: ?string,
     *     pricing_hint: ?string,
     *     consent_policy_hash: ?string
     * }>
     */
    public static function buildAiCompareProviders(OcrAiManager $aiManager): array
    {
        if ($aiManager->defaultProviderKey() === null) {
            return [];
        }

        $providers = [];

        foreach ($aiManager->availableProviders() as $providerKey) {
            try {
                $profile = $aiManager->privacyProfile($providerKey);
                if ($profile === null) {
                    continue;
                }

                $policyHash = $aiManager->consentPolicyHash($providerKey);
            } catch (\Throwable) {
                continue;
            }

            $providers[] = [
                'key' => $providerKey,
                'label' => $profile->providerName,
                'locality' => $profile->locality->value,
                'requires_consent' => $profile->requiresConsent,
                'endpoint_region' => $profile->endpointRegion,
                'privacy_policy_url' => $profile->privacyPolicyUrl,
                'pricing_hint' => $profile->pricingHint,
                'consent_policy_hash' => $policyHash,
            ];
        }

        return $providers;
    }

    private function isZeroServerImageDefault(): bool
    {
        return (bool) config('ocr.drivers.browser_wasm.allow_zero_server_image_mode', true)
            && (bool) config('ocr.drivers.browser_wasm.zero_server_image_default', false);
    }

    private function isAiPromptsEnabled(): bool
    {
        $aiDefault = config('ocr.ai.default');
        if (! is_string($aiDefault) || $aiDefault === '') {
            return false;
        }

        try {
            return Schema::connection(OcrSchema::connection())->hasTable('ocr_saved_prompts');
        } catch (\Throwable) {
            return false;
        }
    }

    private function resolveDriftThreshold(): float
    {
        $raw = config('ocr.templates.drift_override_rate_threshold', 0.25);
        $value = is_int($raw) || is_float($raw) || is_numeric($raw) ? (float) $raw : 0.25;

        return max(0.0, min(1.0, $value));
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
     * @return array{filename: string, mimeType: string}|null
     */
    private function findAllowedSample(string $requested): ?array
    {
        $configured = config('demo.samples', []);

        if (! is_array($configured)) {
            return null;
        }

        foreach ($configured as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $id = is_string($entry['id'] ?? null) ? $entry['id'] : '';
            $filename = is_string($entry['filename'] ?? null) ? $entry['filename'] : '';
            $mimeType = is_string($entry['mimeType'] ?? null) && $entry['mimeType'] !== ''
                ? $entry['mimeType']
                : 'application/octet-stream';

            if ($filename !== '' && ($requested === $id || $requested === $filename)) {
                return [
                    'filename' => $filename,
                    'mimeType' => $mimeType,
                ];
            }
        }

        return null;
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
}
