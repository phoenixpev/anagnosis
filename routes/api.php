<?php

declare(strict_types=1);

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Support\Facades\Route;
use Phoenixpev\Anagnosis\Http\Controllers\AiAssistController;
use Phoenixpev\Anagnosis\Http\Controllers\AiCompareController;
use Phoenixpev\Anagnosis\Http\Controllers\AuditLogController;
use Phoenixpev\Anagnosis\Http\Controllers\BatchController;
use Phoenixpev\Anagnosis\Http\Controllers\CapabilitiesController;
use Phoenixpev\Anagnosis\Http\Controllers\ChunkedUploadController;
use Phoenixpev\Anagnosis\Http\Controllers\DossierController;
use Phoenixpev\Anagnosis\Http\Controllers\DropLinkController;
use Phoenixpev\Anagnosis\Http\Controllers\ExtractionController;
use Phoenixpev\Anagnosis\Http\Controllers\FigureController;
use Phoenixpev\Anagnosis\Http\Controllers\FourEyesController;
use Phoenixpev\Anagnosis\Http\Controllers\GdprController;
use Phoenixpev\Anagnosis\Http\Controllers\HandoffController;
use Phoenixpev\Anagnosis\Http\Controllers\PreviewController;
use Phoenixpev\Anagnosis\Http\Controllers\SavedPromptController;
use Phoenixpev\Anagnosis\Http\Controllers\ScanController;
use Phoenixpev\Anagnosis\Http\Controllers\TargetController;
use Phoenixpev\Anagnosis\Http\Controllers\TemplateController;
use Phoenixpev\Anagnosis\Http\Controllers\TemplateLearnController;
use Phoenixpev\Anagnosis\Http\Controllers\TemplateVariantController;
use Phoenixpev\Anagnosis\Http\Controllers\TemplateWorkflowController;
use Phoenixpev\Anagnosis\Http\Middleware\EnsureAiProviderActive;
use Phoenixpev\Anagnosis\Http\Middleware\VerifyScanOwnership;

/*
|--------------------------------------------------------------------------
| Anagnosis OCR Sanctum API Routes (v1.0 + v1.1 + v2.0)
|--------------------------------------------------------------------------
*/

$rateLimit = max(1, (int) config('ocr.limits.rate_limit_per_minute', 30));

Route::get('/capabilities', [CapabilitiesController::class, 'show'])
    ->name('api.ocr.capabilities');

// Chunked uploads must precede `/scans/{scan}` so `chunks` is never captured as `{scan}`.
Route::post('/scans/chunks', [ChunkedUploadController::class, 'initiate'])
    ->middleware('throttle:ocr')
    ->name('api.ocr.scans.chunks.initiate');

Route::post('/scans/chunks/{uploadId}', [ChunkedUploadController::class, 'append'])
    ->name('api.ocr.scans.chunks.append');

Route::post('/scans/chunks/{uploadId}/complete', [ChunkedUploadController::class, 'complete'])
    ->middleware('throttle:ocr')
    ->name('api.ocr.scans.chunks.complete');

Route::delete('/scans/chunks/{uploadId}', [ChunkedUploadController::class, 'abort'])
    ->name('api.ocr.scans.chunks.abort');

Route::post('/scans', [ScanController::class, 'store'])
    ->middleware("throttle:{$rateLimit},1")
    ->name('api.ocr.scans.store');

Route::get('/scans/{scan}', [ScanController::class, 'show'])
    ->middleware(VerifyScanOwnership::class)
    ->name('api.ocr.scans.show');

Route::delete('/scans/{scan}', [ScanController::class, 'destroy'])
    ->middleware(VerifyScanOwnership::class)
    ->name('api.ocr.scans.destroy');

Route::get('/scans/{scan}/pages/{page}/preview', [PreviewController::class, 'page'])
    ->middleware(['signed', VerifyScanOwnership::class])
    ->whereNumber('page')
    ->name('api.ocr.scans.page.preview');

Route::get('/scans/{scan}/redacted-preview', [PreviewController::class, 'redactedDocument'])
    ->middleware(['signed', VerifyScanOwnership::class])
    ->name('api.ocr.scans.redacted_preview');

Route::get('/scans/{scan}/figures/{figure}', [FigureController::class, 'show'])
    ->middleware(['signed', VerifyScanOwnership::class])
    ->name('api.ocr.scans.figures.show');

Route::post('/scans/{scan}/preprocess-preview', [ScanController::class, 'preprocessPreview'])
    ->middleware(['throttle:ocr', VerifyScanOwnership::class])
    ->name('api.ocr.scans.preprocess_preview');

Route::post('/scans/{scan}/reocr-region', [ScanController::class, 'reocrRegion'])
    ->middleware(['throttle:ocr', VerifyScanOwnership::class])
    ->name('api.ocr.scans.reocr_region');

Route::post('/scans/{scan}/apply-template/{template?}', [ScanController::class, 'applyTemplate'])
    ->middleware(['throttle:ocr', VerifyScanOwnership::class])
    ->name('api.ocr.scans.apply_template');

Route::post('/scans/{scan}/redact', [ScanController::class, 'redact'])
    ->middleware(['throttle:ocr', VerifyScanOwnership::class])
    ->name('api.ocr.scans.redact');

Route::post('/scans/{scan}/redact-pdf', [ScanController::class, 'redactPdf'])
    ->middleware(['throttle:ocr', VerifyScanOwnership::class])
    ->name('api.ocr.scans.redact_pdf');

Route::post('/scans/{scan}/patch-text-layer', [ScanController::class, 'patchTextLayer'])
    ->middleware(['throttle:ocr', VerifyScanOwnership::class])
    ->name('api.ocr.scans.patch_text_layer');

Route::get('/scans/{scan}/export/{format}', [ScanController::class, 'export'])
    ->middleware(['throttle:ocr', VerifyScanOwnership::class])
    ->name('api.ocr.scans.export');

$aiEnabledConfig = config('ocr.routes.ai_enabled');
$registerAiRoutes = $aiEnabledConfig === true
    || ($aiEnabledConfig === null && config('ocr.ai.default') !== null);

if ($registerAiRoutes) {
    Route::post('/scans/{scan}/ai/assist', [AiAssistController::class, 'assist'])
        ->middleware(['throttle:ocr', VerifyScanOwnership::class, EnsureAiProviderActive::class])
        ->name('api.ocr.scans.ai.assist');

    Route::post('/templates/draft', [TemplateWorkflowController::class, 'draft'])
        ->middleware(['throttle:ocr', EnsureAiProviderActive::class])
        ->name('api.ocr.templates.draft');

    Route::post('/scans/{scan}/ai/compare', [AiCompareController::class, 'compare'])
        ->middleware(['throttle:ocr', VerifyScanOwnership::class, EnsureAiProviderActive::class])
        ->name('api.ocr.scans.ai.compare');

    Route::get('/ai/prompts', [SavedPromptController::class, 'index'])
        ->middleware(EnsureAiProviderActive::class)
        ->name('api.ocr.ai.prompts.index');

    Route::post('/ai/prompts', [SavedPromptController::class, 'store'])
        ->middleware(EnsureAiProviderActive::class)
        ->name('api.ocr.ai.prompts.store');

    Route::put('/ai/prompts/{prompt}', [SavedPromptController::class, 'update'])
        ->middleware(EnsureAiProviderActive::class)
        ->name('api.ocr.ai.prompts.update');

    Route::delete('/ai/prompts/{prompt}', [SavedPromptController::class, 'destroy'])
        ->middleware(EnsureAiProviderActive::class)
        ->name('api.ocr.ai.prompts.destroy');
}

Route::get('/targets/{target}/schema', [TargetController::class, 'schema'])
    ->name('api.ocr.targets.schema');

Route::get('/targets/{target}/relations/{relation}/search', [TargetController::class, 'searchRelation'])
    ->name('api.ocr.targets.relations.search');

Route::post('/targets/{target}/validate', [TargetController::class, 'validateTarget'])
    ->name('api.ocr.targets.validate');

Route::post('/targets/{target}/commit', [TargetController::class, 'commit'])
    ->middleware('throttle:ocr')
    ->name('api.ocr.targets.commit');

Route::post('/targets/{target}/{modelId}/commit', [TargetController::class, 'commitUpdate'])
    ->middleware('throttle:ocr')
    ->name('api.ocr.targets.commit.update');

Route::post('/commits/{undoToken}/undo', [TargetController::class, 'undo'])
    ->name('api.ocr.commits.undo');

Route::post('/templates/import', [TemplateController::class, 'import'])
    ->name('api.ocr.templates.import');

Route::get('/templates', [TemplateController::class, 'index'])
    ->name('api.ocr.templates.index');

Route::post('/templates', [TemplateController::class, 'store'])
    ->name('api.ocr.templates.store');

Route::post('/templates/{template}/simulate', [TemplateWorkflowController::class, 'simulate'])
    ->middleware('throttle:ocr')
    ->name('api.ocr.templates.simulate');

Route::post('/templates/{template}/learn', [TemplateLearnController::class, 'learn'])
    ->middleware('throttle:ocr')
    ->name('api.ocr.templates.learn');

Route::get('/templates/{template}/drift', [TemplateWorkflowController::class, 'drift'])
    ->name('api.ocr.templates.drift');

Route::get('/templates/{template}/variants', [TemplateVariantController::class, 'index'])
    ->name('api.ocr.templates.variants.index');

Route::post('/templates/{template}/variants', [TemplateVariantController::class, 'store'])
    ->name('api.ocr.templates.variants.store');

Route::put('/templates/{template}/variants/{variant}', [TemplateVariantController::class, 'update'])
    ->name('api.ocr.templates.variants.update');

Route::delete('/templates/{template}/variants/{variant}', [TemplateVariantController::class, 'destroy'])
    ->name('api.ocr.templates.variants.destroy');

Route::get('/templates/{template}/export', [TemplateController::class, 'export'])
    ->name('api.ocr.templates.export');

Route::get('/templates/{template}', [TemplateController::class, 'show'])
    ->name('api.ocr.templates.show');

Route::put('/templates/{template}', [TemplateController::class, 'update'])
    ->name('api.ocr.templates.update');

Route::delete('/templates/{template}', [TemplateController::class, 'destroy'])
    ->name('api.ocr.templates.destroy');

Route::get('/batches', [BatchController::class, 'index'])
    ->name('api.ocr.batches.index');

Route::post('/batches', [BatchController::class, 'store'])
    ->middleware('throttle:ocr')
    ->name('api.ocr.batches.store');

Route::get('/batches/{batch}', [BatchController::class, 'show'])
    ->name('api.ocr.batches.show');

Route::delete('/batches/{batch}', [BatchController::class, 'destroy'])
    ->name('api.ocr.batches.destroy');

Route::post('/batches/{batch}/collate-duplex', [BatchController::class, 'collateDuplex'])
    ->name('api.ocr.batches.collate_duplex');

Route::get('/extractions', [ExtractionController::class, 'index'])
    ->name('api.ocr.extractions.index');

Route::get('/extractions/{extraction}', [ExtractionController::class, 'show'])
    ->name('api.ocr.extractions.show');

Route::patch('/extractions/{extraction}', [ExtractionController::class, 'update'])
    ->name('api.ocr.extractions.update');

Route::delete('/extractions/{extraction}', [ExtractionController::class, 'destroy'])
    ->name('api.ocr.extractions.destroy');

Route::post('/extractions/{extraction}/approve', [ExtractionController::class, 'approve'])
    ->name('api.ocr.extractions.approve');

Route::post('/extractions/{extraction}/request-approval', [FourEyesController::class, 'requestApproval'])
    ->name('api.ocr.extractions.request_approval');

Route::post('/extractions/{extraction}/four-eyes/approve', [FourEyesController::class, 'approve'])
    ->name('api.ocr.extractions.four_eyes.approve');

Route::post('/extractions/{extraction}/four-eyes/reject', [FourEyesController::class, 'reject'])
    ->name('api.ocr.extractions.four_eyes.reject');

Route::post('/extractions/{extraction}/notes', [ExtractionController::class, 'addNote'])
    ->name('api.ocr.extractions.notes.store');

Route::post('/extractions/{extraction}/heartbeat', [ExtractionController::class, 'heartbeat'])
    ->name('api.ocr.extractions.heartbeat');

Route::get('/dossiers', [DossierController::class, 'index'])
    ->name('api.ocr.dossiers.index');

Route::post('/dossiers', [DossierController::class, 'store'])
    ->name('api.ocr.dossiers.store');

Route::get('/dossiers/{dossier}', [DossierController::class, 'show'])
    ->name('api.ocr.dossiers.show');

Route::post('/dossiers/{dossier}/documents', [DossierController::class, 'attachDocument'])
    ->name('api.ocr.dossiers.documents.attach');

Route::delete('/dossiers/{dossier}', [DossierController::class, 'destroy'])
    ->name('api.ocr.dossiers.destroy');

Route::get('/gdpr/export', [GdprController::class, 'export'])
    ->middleware('throttle:ocr')
    ->name('api.ocr.gdpr.export');

Route::post('/gdpr/erase', [GdprController::class, 'erase'])
    ->middleware('throttle:ocr')
    ->name('api.ocr.gdpr.erase');

Route::get('/audit-logs', [AuditLogController::class, 'index'])
    ->name('api.ocr.audit_logs.index');

Route::post('/handoff', [HandoffController::class, 'store'])
    ->middleware('throttle:ocr')
    ->name('api.ocr.handoff.store');

Route::post('/drop-links', [DropLinkController::class, 'store'])
    ->middleware('throttle:ocr')
    ->name('api.ocr.drop_links.store');

$configuredMiddleware = config('ocr.routes.api_middleware', []);
$configuredAuthMiddleware = is_array($configuredMiddleware)
    ? array_values(array_filter(
        $configuredMiddleware,
        static fn (mixed $middleware): bool => is_string($middleware)
            && ($middleware === 'auth' || str_starts_with($middleware, 'auth:') || str_starts_with($middleware, 'auth.') || $middleware === 'verified'),
    ))
    : [];

$configuredGuestStrip = config('ocr.routes.guest_strip_middleware', []);
$safeGuestStrip = is_array($configuredGuestStrip)
    ? array_values(array_filter(
        $configuredGuestStrip,
        static fn (mixed $middleware): bool => is_string($middleware)
            && $middleware !== ''
            && $middleware !== 'signed'
            && ! str_starts_with($middleware, 'signed:')
            && $middleware !== 'throttle'
            && ! str_starts_with($middleware, 'throttle:')
            && $middleware !== ValidateSignature::class
            && $middleware !== ThrottleRequests::class,
    ))
    : [];

$publicAuthMiddleware = array_values(array_unique([
    'auth',
    'auth:sanctum',
    'auth.basic',
    Authenticate::class,
    'verified',
    EnsureEmailIsVerified::class,
    ...$configuredAuthMiddleware,
    ...$safeGuestStrip,
]));

$publicPostStripMiddleware = array_values(array_unique([
    ...$publicAuthMiddleware,
    ValidateCsrfToken::class,
    VerifyCsrfToken::class,
]));

// Guest signed handoff & drop-link endpoints sit outside auth middleware, gated by signed + throttle:ocr.
Route::get('/handoff/{token}', [HandoffController::class, 'show'])
    ->middleware(['signed', 'throttle:ocr'])
    ->withoutMiddleware($publicAuthMiddleware)
    ->name('api.ocr.handoff.show');

Route::post('/handoff/{token}', [HandoffController::class, 'upload'])
    ->middleware(['signed', 'throttle:ocr'])
    ->withoutMiddleware($publicPostStripMiddleware)
    ->name('api.ocr.handoff.upload');

Route::get('/drop/{token}', [DropLinkController::class, 'show'])
    ->middleware(['signed', 'throttle:ocr'])
    ->withoutMiddleware($publicAuthMiddleware)
    ->name('api.ocr.drop.show');

Route::post('/drop/{token}', [DropLinkController::class, 'upload'])
    ->middleware(['signed', 'throttle:ocr'])
    ->withoutMiddleware($publicPostStripMiddleware)
    ->name('api.ocr.drop.upload');
