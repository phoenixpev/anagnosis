<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Invoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;
use Phoenixpev\Anagnosis\Actions\ListAuditLogsAction;
use Phoenixpev\Anagnosis\Contracts\TemplateStore;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Resources\AuditLogResource;
use Phoenixpev\Anagnosis\Support\OcrSchema;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DemoWorkspaceController extends Controller
{
    public function quickScan(): Response
    {
        return Inertia::render('QuickScan');
    }

    public function vault(Request $request, TemplateStore $templateStore): Response
    {
        return Inertia::render('Vault', [
            'templates' => $this->loadActiveTemplates($request, $templateStore),
        ]);
    }

    public function importer(Request $request, TemplateStore $templateStore): Response
    {
        return Inertia::render('Importer', [
            'targetKey' => 'invoice',
            'templates' => $this->loadActiveTemplates($request, $templateStore),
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

        $auditLogs = [];
        $auditLogsMeta = [
            'current_page' => 1,
            'last_page' => 1,
            'per_page' => 25,
            'total' => 0,
        ];

        try {
            $paginator = $listAuditLogs->execute(
                user: $request->user(),
                filters: $filters,
                perPage: $request->integer('per_page', 25),
                page: $request->integer('page', 1),
            );

            $auditLogs = AuditLogResource::collection($paginator)->resolve($request);
            $auditLogsMeta = [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ];
        } catch (OcrException) {
            // Gracefully render an empty ledger if audit logs cannot be accessed.
        }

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
        $user = $request->user();
        $owner = $user instanceof Model ? $user : null;

        try {
            return $templateStore->activeFor($owner)
                ->map(static fn (OcrTemplateData $template): array => $template->toArray())
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }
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
