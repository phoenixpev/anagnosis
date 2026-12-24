<?php

declare(strict_types=1);

use App\Http\Controllers\DemoBatchController;
use App\Http\Controllers\DemoPlaygroundController;
use App\Http\Controllers\DemoRecordsController;
use App\Http\Controllers\DemoSettingsController;
use App\Http\Controllers\DemoSimpleController;
use App\Http\Controllers\DemoWorkspaceController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/quick-scan');

Route::get('/quick-scan', [DemoWorkspaceController::class, 'quickScan'])->name('demo.quick-scan');
Route::get('/simple', [DemoSimpleController::class, 'index'])->name('demo.simple');
Route::get('/vault', [DemoWorkspaceController::class, 'vault'])->name('demo.vault');
Route::get('/importer', [DemoWorkspaceController::class, 'importer'])->name('demo.importer');
Route::get('/records', [DemoWorkspaceController::class, 'records'])->name('demo.records');
Route::get('/records/{invoice}', [DemoRecordsController::class, 'show'])->whereNumber('invoice')->name('demo.records.show');
Route::delete('/records/{invoice}', [DemoRecordsController::class, 'destroy'])->whereNumber('invoice')->name('demo.records.destroy');
Route::get('/batch', [DemoBatchController::class, 'index'])->name('demo.batch');
Route::post('/demo/batches/seed-sample', [DemoBatchController::class, 'seedSample'])->name('demo.batches.seed-sample');
Route::get('/playground', [DemoPlaygroundController::class, 'index'])->name('demo.playground');
Route::post('/demo/playground/debug-match', [DemoPlaygroundController::class, 'debugMatch'])
    ->middleware(['auth', 'throttle:ocr'])
    ->name('demo.playground.debug-match');
Route::get('/audit-logs', [DemoWorkspaceController::class, 'auditLogs'])->name('demo.audit-logs');

// Demo-specific safe preview wrappers (strip raw tokens; dry-run pattern learning).
Route::prefix('playground')
    ->name('demo.playground.')
    ->middleware('auth')
    ->group(function (): void {
        Route::get('/formats', [DemoPlaygroundController::class, 'formats'])
            ->name('formats');
        Route::get('/targets/{target}', [DemoPlaygroundController::class, 'targetPreview'])
            ->where('target', '[A-Za-z0-9_\-]+')
            ->name('targets.show');

        Route::middleware('throttle:ocr')->group(function (): void {
            Route::post('/handoff', [DemoPlaygroundController::class, 'createHandoff'])
                ->name('handoff.store');
            Route::post('/drop-links', [DemoPlaygroundController::class, 'createDropLink'])
                ->name('drop-links.store');
            Route::post('/pattern-learn', [DemoPlaygroundController::class, 'learnPreview'])
                ->name('pattern-learn');
            Route::post('/custody-preview', [DemoPlaygroundController::class, 'custodyPreview'])
                ->name('custody-preview');
            Route::post('/webhook-preview', [DemoPlaygroundController::class, 'webhookPreview'])
                ->name('webhook-preview');
        });
    });

Route::prefix('batch')
    ->name('demo.batch.')
    ->middleware('auth')
    ->group(function (): void {
        Route::post('/switch-reviewer', [DemoBatchController::class, 'switchReviewer'])
            ->middleware('throttle:ocr')
            ->name('switch-reviewer');
    });

Route::get('/demo/samples/{sample}', [DemoWorkspaceController::class, 'sample'])->name('demo.samples.show');
Route::post('/demo/settings', [DemoSettingsController::class, 'update'])->name('demo.settings.update');
Route::post('/demo/reset', [DemoSettingsController::class, 'reset'])->name('demo.reset');
