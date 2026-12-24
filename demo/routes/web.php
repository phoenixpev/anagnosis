<?php

declare(strict_types=1);

use App\Http\Controllers\DemoSettingsController;
use App\Http\Controllers\DemoWorkspaceController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/quick-scan');

Route::get('/quick-scan', [DemoWorkspaceController::class, 'quickScan'])->name('demo.quick-scan');
Route::get('/vault', [DemoWorkspaceController::class, 'vault'])->name('demo.vault');
Route::get('/importer', [DemoWorkspaceController::class, 'importer'])->name('demo.importer');
Route::get('/records', [DemoWorkspaceController::class, 'records'])->name('demo.records');
Route::get('/batch', [DemoWorkspaceController::class, 'batch'])->name('demo.batch');
Route::get('/playground', [DemoWorkspaceController::class, 'playground'])->name('demo.playground');
Route::get('/audit-logs', [DemoWorkspaceController::class, 'auditLogs'])->name('demo.audit-logs');

Route::post('/demo/settings', [DemoSettingsController::class, 'update'])->name('demo.settings.update');
Route::post('/demo/reset', [DemoSettingsController::class, 'reset'])->name('demo.reset');
