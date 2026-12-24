<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Phoenixpev\Anagnosis\Http\Controllers\AiAssistController;
use Phoenixpev\Anagnosis\Http\Controllers\AuditLogController;
use Phoenixpev\Anagnosis\Http\Controllers\CapabilitiesController;
use Phoenixpev\Anagnosis\Http\Controllers\PreviewController;
use Phoenixpev\Anagnosis\Http\Controllers\ScanController;
use Phoenixpev\Anagnosis\Http\Controllers\TargetController;
use Phoenixpev\Anagnosis\Http\Controllers\TemplateController;
use Phoenixpev\Anagnosis\Http\Middleware\EnsureAiProviderActive;
use Phoenixpev\Anagnosis\Http\Middleware\VerifyScanOwnership;

/*
|--------------------------------------------------------------------------
| Anagnosis OCR Sanctum API Routes (25 v1.0 routes — spec §3.6)
|--------------------------------------------------------------------------
*/

$rateLimit = max(1, (int) config('ocr.limits.rate_limit_per_minute', 30));

Route::get('/capabilities', [CapabilitiesController::class, 'show'])
    ->name('api.ocr.capabilities');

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

Route::post('/scans/{scan}/preprocess-preview', [ScanController::class, 'preprocessPreview'])
    ->middleware(['throttle:ocr', VerifyScanOwnership::class])
    ->name('api.ocr.scans.preprocess_preview');

Route::post('/scans/{scan}/redact', [ScanController::class, 'redact'])
    ->middleware(['throttle:ocr', VerifyScanOwnership::class])
    ->name('api.ocr.scans.redact');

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

Route::get('/templates/{template}/export', [TemplateController::class, 'export'])
    ->name('api.ocr.templates.export');

Route::get('/templates/{template}', [TemplateController::class, 'show'])
    ->name('api.ocr.templates.show');

Route::put('/templates/{template}', [TemplateController::class, 'update'])
    ->name('api.ocr.templates.update');

Route::delete('/templates/{template}', [TemplateController::class, 'destroy'])
    ->name('api.ocr.templates.destroy');

Route::get('/audit-logs', [AuditLogController::class, 'index'])
    ->name('api.ocr.audit_logs.index');
