<?php

declare(strict_types=1);

use App\Http\Middleware\DemoRuntimeSettingsMiddleware;
use App\Models\Invoice;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Phoenixpev\Anagnosis\Enums\AuditAction;
use Phoenixpev\Anagnosis\Models\OcrAuditLog;
use Phoenixpev\Anagnosis\Targets\OcrTargetRegistry;

function makeDemoTinyPngUpload(string $filename): UploadedFile
{
    $image = imagecreatetruecolor(64, 64);
    expect($image)->toBeInstanceOf(GdImage::class);

    $white = imagecolorallocate($image, 255, 255, 255);
    imagefilledrectangle($image, 0, 0, 64, 64, (int) $white);

    $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'demo-upload-'.bin2hex(random_bytes(6)).'.png';
    imagepng($image, $path, 6);
    unset($image);

    return new UploadedFile($path, $filename, 'image/png', null, true);
}

it('serves cold GET /ocr/capabilities with 200 via DemoAutoAuthMiddleware', function (): void {
    $this->seed(DemoSeeder::class);

    $this->getJson('/ocr/capabilities')
        ->assertOk()
        ->assertJsonPath('default_driver', 'fixture')
        ->assertJsonPath('ai.enabled', false)
        ->assertJsonPath('targets.0.key', 'invoice');
});

it('streams generated sample PDFs with nosniff header via GET /demo/samples/03-acme-invoice-1', function (): void {
    $this->seed(DemoSeeder::class);

    $originalStoragePath = app()->storagePath();
    $tempStoragePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anagnosis-demo-stream-'.bin2hex(random_bytes(8));
    app()->useStoragePath($tempStoragePath);

    try {
        $this->artisan('demo:generate-samples')->assertSuccessful();

        $response = $this->get('/demo/samples/03-acme-invoice-1')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        expect((string) $response->headers->get('Content-Disposition'))->toContain('03-acme-invoice-1.pdf');
    } finally {
        app()->useStoragePath($originalStoragePath);
        File::deleteDirectory($tempStoragePath);
    }
});

it('loads both seeded templates in /vault and auto-matches utility-bill and acme-invoice fixtures offline', function (): void {
    Storage::fake('local');
    $this->seed(DemoSeeder::class);

    $this->get('/vault')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('Vault')
            ->has('templates', 2)
        );

    // utility-bill.json auto-matches 05-utility-bill-pii.json and detects synthetic PII.
    $utilityUpload = makeDemoTinyPngUpload('05-utility-bill-pii.png');
    try {
        $this->post('/ocr/scans', [
            'file' => $utilityUpload,
            'driver' => 'fixture',
            'fixture_key' => '05-utility-bill-pii',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('result.template_match.decision', 'auto_applied')
            ->assertJsonPath('result.template_match.applied_template_name', 'Example Utility Statement')
            ->assertJsonPath('result.trace.data_locality', 'local_server');
    } finally {
        @unlink((string) $utilityUpload->getRealPath());
    }

    // acme-invoice.json auto-matches 03-acme-invoice-1.json.
    $acme1Upload = makeDemoTinyPngUpload('03-acme-invoice-1.png');
    try {
        $this->post('/ocr/scans', [
            'file' => $acme1Upload,
            'driver' => 'fixture',
            'fixture_key' => '03-acme-invoice-1',
            'target_key' => 'invoice',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('result.template_match.decision', 'auto_applied')
            ->assertJsonPath('result.template_match.applied_template_name', 'Acme Standard Invoice')
            ->assertJsonPath('result.extracted_fields.invoice_number', 'INV-2026-001');
    } finally {
        @unlink((string) $acme1Upload->getRealPath());
    }

    // acme-invoice.json shift-aligns and auto-matches tilted 10-acme-invoice-2-tilted.json.
    $acme2Upload = makeDemoTinyPngUpload('10-acme-invoice-2-tilted.png');
    try {
        $tiltedResponse = $this->post('/ocr/scans', [
            'file' => $acme2Upload,
            'driver' => 'fixture',
            'fixture_key' => '10-acme-invoice-2-tilted',
            'target_key' => 'invoice',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('result.template_match.decision', 'auto_applied')
            ->assertJsonPath('result.template_match.applied_template_name', 'Acme Standard Invoice')
            ->assertJsonPath('result.extracted_fields.invoice_number', 'INV-2026-002');

        // Rotated cm matrix (1.6 deg around PDF origin + tx=16, ty=-12) shifts the rendered header left at y=768pt.
        $dx = (float) $tiltedResponse->json('result.template_match.shift.dx');
        $dy = (float) $tiltedResponse->json('result.template_match.shift.dy');
        $sx = (float) $tiltedResponse->json('result.template_match.shift.sx');
        $sy = (float) $tiltedResponse->json('result.template_match.shift.sy');

        expect(abs($dx))->toBeGreaterThan(0.001);
        expect(abs($dy))->toBeGreaterThan(0.001);
        expect($dx)->toBeLessThan(0.0)->toBeGreaterThan(-0.02);
        expect($dy)->toBeLessThan(0.0)->toBeGreaterThan(-0.02);
        expect($sx)->toBeGreaterThan(0.95)->toBeLessThan(1.05);
        expect($sy)->toBeGreaterThan(1.0)->toBeLessThan(1.2);
    } finally {
        @unlink((string) $acme2Upload->getRealPath());
    }
});

it('runs full invoice target validate, soft warning, commit, 409 duplicate, undo, show, and delete flow', function (): void {
    $this->seed(DemoSeeder::class);

    $this->getJson('/ocr/targets/invoice/schema')
        ->assertOk()
        ->assertJsonPath('key', 'invoice')
        ->assertJsonPath('can_create', true)
        ->assertJsonPath('can_update', true);

    $invoiceTarget = app(OcrTargetRegistry::class)->getOrFail('invoice');
    $demoUser = User::query()->where('email', 'demo@anagnosis.test')->firstOrFail();
    expect($invoiceTarget->isAuthorized($demoUser, null, 'update'))->toBeTrue();
    expect($invoiceTarget->isAuthorized($demoUser, null, 'view'))->toBeTrue();
    expect($invoiceTarget->isAuthorized($demoUser, null, 'delete'))->toBeFalse();

    // 1. Hard parse error ("O1/12/2026") + math mismatch soft warning.
    $badPayload = [
        'values' => [
            'invoice_number' => 'INV-DEMO-TEST-99',
            'issued_at' => 'O1/12/2026',
            'currency' => 'GBP',
            'subtotal' => '100.00',
            'tax_amount' => '20.00',
            'total_amount' => '150.00',
            'vendor' => ['mode' => 'match', 'raw_text' => 'Acme Supplies Ltd'],
            'items' => [
                ['description' => 'Item A', 'quantity' => '1', 'unit_price' => '80.00', 'line_total' => '80.00'],
            ],
        ],
    ];

    $this->postJson('/ocr/targets/invoice/validate', $badPayload)
        ->assertOk()
        ->assertJsonPath('valid', false)
        ->assertJsonPath('requires_warning_acknowledgement', true)
        ->assertJsonPath('parsed_values.issued_at.parsed_ok', false)
        ->assertJsonPath('warnings.subtotal.0.code', 'math_mismatch')
        ->assertJsonPath('warnings.total_amount.0.code', 'math_mismatch');

    // 2. Fix date while keeping math mismatch -> blocked without acknowledge_warnings.
    $warnPayload = $badPayload;
    $warnPayload['values']['issued_at'] = '2026-12-01';

    $this->postJson('/ocr/targets/invoice/commit', $warnPayload)
        ->assertStatus(422)
        ->assertJsonPath('code', 'warnings_unacknowledged');

    // 3. Acknowledge warnings -> 201 Created.
    $commit = $this->postJson('/ocr/targets/invoice/commit', [...$warnPayload, 'acknowledge_warnings' => true])
        ->assertCreated()
        ->assertJsonPath('status', 'committed');

    $invoiceId = (int) $commit->json('model_id');
    $undoToken = (string) $commit->json('undo_token');

    // 4. Duplicate commit -> 409 duplicate_conflict.
    $this->postJson('/ocr/targets/invoice/commit', [...$warnPayload, 'acknowledge_warnings' => true])
        ->assertStatus(409)
        ->assertJsonPath('code', 'duplicate_conflict');

    // 5. Undo rolls back the created invoice cleanly.
    $this->postJson("/ocr/commits/{$undoToken}/undo")
        ->assertOk()
        ->assertJsonPath('undone', true);
    expect(Invoice::query()->find($invoiceId))->toBeNull();

    // 6. Re-commit, inspect GET /records/{id}, and delete via DELETE /records/{id}.
    $recommit = $this->postJson('/ocr/targets/invoice/commit', [...$warnPayload, 'acknowledge_warnings' => true])
        ->assertCreated();
    $persistedId = (int) $recommit->json('model_id');

    $this->getJson("/records/{$persistedId}")
        ->assertOk()
        ->assertJsonPath('data.invoice_number', 'INV-DEMO-TEST-99');

    $this->deleteJson("/records/{$persistedId}")
        ->assertOk()
        ->assertJsonPath('deleted', true)
        ->assertJsonPath('id', $persistedId);

    expect(Invoice::query()->find($persistedId))->toBeNull();
});

it('switches AI provider to fake, enforces 428 consent, streams SSE, checks /audit-logs tableAvailable, and resets demo state', function (): void {
    Storage::fake('local');
    $this->seed(DemoSeeder::class);

    // /audit-logs reports tableAvailable: true with opt-in ocr_audit_logs migrated in /demo.
    $this->get('/audit-logs')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('AuditLogs')
            ->where('tableAvailable', true)
            ->where('auditLogs', [])
        );

    $upload = makeDemoTinyPngUpload('01-clean-receipt.png');
    try {
        $scanId = (string) $this->post('/ocr/scans', [
            'file' => $upload,
            'driver' => 'fixture',
            'fixture_key' => '01-clean-receipt',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->json('scan_id');
    } finally {
        @unlink((string) $upload->getRealPath());
    }

    // Before switching AI on, runtime AI endpoint returns 404 ai_disabled.
    $this->postJson("/ocr/scans/{$scanId}/ai/assist", ['action_key' => 'summarize'])
        ->assertNotFound()
        ->assertJsonPath('code', 'ai_disabled');

    // Switch AI provider to fake sandbox.
    $this->post('/demo/settings', ['ai_provider' => 'fake'])
        ->assertRedirect()
        ->assertSessionHas(DemoRuntimeSettingsMiddleware::SESSION_AI_PROVIDER, 'fake');

    $policyHash = (string) $this->getJson('/ocr/capabilities')
        ->assertOk()
        ->assertJsonPath('ai.enabled', true)
        ->assertJsonPath('ai.active_provider', 'fake')
        ->json('ai.consent_policy_hash');

    // Missing consent -> 428.
    $this->postJson("/ocr/scans/{$scanId}/ai/assist", [
        'provider' => 'fake',
        'action_key' => 'summarize',
        'stream' => true,
    ])
        ->assertStatus(428)
        ->assertJsonPath('code', 'ai_consent_required');

    // Confirmed consent -> 200 SSE stream with meta/delta/done events.
    $sseResponse = $this->postJson("/ocr/scans/{$scanId}/ai/assist", [
        'provider' => 'fake',
        'action_key' => 'summarize',
        'stream' => true,
        'ai_consent_confirmed' => true,
        'ai_consent_provider' => 'fake',
        'ai_consent_policy_hash' => $policyHash,
    ])->assertOk();

    expect((string) $sseResponse->headers->get('Content-Type'))->toContain('text/event-stream');
    expect($sseResponse->streamedContent())
        ->toContain('event: meta')
        ->toContain('event: delta')
        ->toContain('event: done');

    $aiLog = OcrAuditLog::query()
        ->where('action', AuditAction::AiAssist->value)
        ->first();
    expect($aiLog)->not->toBeNull();
    expect($aiLog?->ai_provider)->toBe('fake');
    expect($aiLog?->consent_policy_hash)->toBe($policyHash);
    expect($aiLog?->consent_accepted_at)->not->toBeNull();

    $this->get('/audit-logs?action=ai_assist&ai_provider=fake')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('AuditLogs')
            ->where('tableAvailable', true)
            ->has('auditLogs', 1)
            ->where('auditLogs.0.action', 'ai_assist')
            ->where('auditLogs.0.ai_provider', 'fake')
            ->where('auditLogs.0.consent_policy_hash', $policyHash)
        );

    // Reset clears session overrides back to fixture + null AI.
    $this->post('/demo/reset')
        ->assertRedirect()
        ->assertSessionMissing(DemoRuntimeSettingsMiddleware::SESSION_OCR_DRIVER)
        ->assertSessionMissing(DemoRuntimeSettingsMiddleware::SESSION_AI_PROVIDER);

    $this->get('/quick-scan')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('QuickScan')
            ->where('demoState.ocrDriver', 'fixture')
            ->where('demoState.aiProvider', null)
            ->where('capabilities.aiEnabled', false)
        );
});
