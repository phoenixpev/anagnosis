<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Phoenixpev\Anagnosis\Actions\TemplateCrudActions;
use Phoenixpev\Anagnosis\Contracts\AntivirusScanner;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Data\OcrOptions;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Data\TemplateMatchResult;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;
use Phoenixpev\Anagnosis\Jobs\ProcessOcrBatch;
use Phoenixpev\Anagnosis\Jobs\ProcessOcrDocument;
use Phoenixpev\Anagnosis\OcrManager;
use Phoenixpev\Anagnosis\Pdf\PurePhpPdfInspector;
use Phoenixpev\Anagnosis\Templates\DatabaseTemplateStore;
use Phoenixpev\Anagnosis\Templates\TemplatePackValidator;
use Phoenixpev\Anagnosis\Testing\OcrFake;
use Phoenixpev\Anagnosis\Testing\OcrTestDocument;

final class RejectingTestAvScanner implements AntivirusScanner
{
    public function scan(string $localFilePath, string $mimeType): void
    {
        throw new SecurityViolationException('Test malware detected.', 'malware_detected');
    }
}

function makeSecurityUser(int $id): User
{
    $user = new User;
    $user->forceFill([
        'id' => $id,
        'name' => 'Security User '.$id,
        'email' => "security-{$id}@example.test",
    ]);
    $user->exists = true;

    return $user;
}

it('returns canonical GET /ocr/capabilities payload', function (): void {
    $user = makeSecurityUser(1);

    $this->actingAs($user)
        ->getJson('/ocr/capabilities')
        ->assertOk()
        ->assertJsonStructure([
            'default_driver',
            'default_profile',
            'workspace_store',
            'limits' => ['max_file_size_kb', 'max_pdf_pages', 'max_image_megapixels'],
            'drivers' => ['tesseract', 'pdf_native', 'browser_wasm', 'fixture'],
            'installed_languages',
            'profiles',
            'ai' => ['enabled', 'active_provider', 'privacy_profile', 'consent_policy_hash', 'actions', 'providers'],
            'targets',
        ])
        ->assertJsonPath('default_driver', 'fixture')
        ->assertJsonPath('ai.enabled', false);
});

it('handles fixture upload, browser_wasm zero-server-image mode, encrypted PDF 422, and MIME/AV rejections', function (): void {
    Storage::fake('local');
    $user = makeSecurityUser(10);
    $doc = OcrTestDocument::make(600, 800)
        ->heading('SECURITY CHECK DOC')
        ->line('REF-2026-0001')
        ->checkbox('Verified', true);

    try {
        // 1. Fixture multipart upload -> 200 with signed preview URLs.
        $upload = $doc->toUploadedFile('sample-doc.png', 'png');
        $scanResponse = $this->actingAs($user)
            ->post('/ocr/scans', [
                'file' => $upload,
                'driver' => 'fixture',
                'profile' => 'balanced',
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('requires_password', false)
            ->assertJsonStructure(['scan_id', 'preview_urls', 'result' => ['id', 'text', 'pages', 'trace']]);

        $previewUrl = (string) $scanResponse->json('preview_urls.1');
        expect($previewUrl)->toContain('signature=');

        // 2. browser_wasm pre-extracted JSON with zero_server_image -> no uploaded file stored.
        $browserResult = OcrResult::mock(text: 'CLIENT WASM TEXT', driver: 'browser_wasm')->toArray();
        $this->actingAs($user)
            ->postJson('/ocr/scans', [
                'driver' => 'browser_wasm',
                'original_filename' => 'client-only.png',
                'browser_result' => $browserResult,
                'zero_server_image' => true,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('result.trace.data_locality', 'browser')
            ->assertJsonPath('preview_urls', []);

        // 3. Encrypted PDF -> 422 pdf_password_required.
        $encryptedPdfPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anagnosis-enc-'.bin2hex(random_bytes(6)).'.pdf';
        $encryptedPdfBytes = "%PDF-1.4\n"
            ."1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
            ."2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n"
            ."3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] >>\nendobj\n"
            ."trailer\n<< /Size 4 /Root 1 0 R /Encrypt 4 0 R >>\nstartxref\n0\n%%EOF\n";
        file_put_contents($encryptedPdfPath, $encryptedPdfBytes);

        try {
            $encUpload = new UploadedFile($encryptedPdfPath, 'locked.pdf', 'application/pdf', null, true);
            $this->actingAs($user)
                ->post('/ocr/scans', ['file' => $encUpload, 'driver' => 'fixture'], ['Accept' => 'application/json'])
                ->assertStatus(422)
                ->assertJsonPath('code', 'pdf_password_required')
                ->assertJsonStructure(['scan_id']);
        } finally {
            @unlink($encryptedPdfPath);
        }

        // 4. Magic-byte MIME mismatch (PHP payload disguised as .png).
        $spoofedPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anagnosis-spoof-'.bin2hex(random_bytes(6)).'.png';
        file_put_contents($spoofedPath, "<?php echo 'evil';");

        try {
            $spoofedUpload = new UploadedFile($spoofedPath, 'fake.png', 'image/png', null, true);
            $this->actingAs($user)
                ->post('/ocr/scans', ['file' => $spoofedUpload, 'driver' => 'fixture'], ['Accept' => 'application/json'])
                ->assertStatus(415)
                ->assertJsonPath('code', 'unsupported_format');
        } finally {
            @unlink($spoofedPath);
        }

        // 5. AntivirusScanner hook rejection -> 422 security_violation.
        config()->set('ocr.security.antivirus_hook', RejectingTestAvScanner::class);
        $this->actingAs($user)
            ->post('/ocr/scans', ['file' => $doc->toUploadedFile('av-test.png', 'png'), 'driver' => 'fixture'], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'security_violation');
    } finally {
        config()->set('ocr.security.antivirus_hook', null);
        $doc->cleanup();
    }
});

it('enforces IDOR protection (403) and signed preview URL tamper rejection (403)', function (): void {
    Storage::fake('local');
    $owner = makeSecurityUser(1);
    $attacker = makeSecurityUser(2);
    $doc = OcrTestDocument::make(300, 400)->heading('OWNER PRIVATE');

    try {
        $response = $this->actingAs($owner)
            ->post('/ocr/scans', ['file' => $doc->toUploadedFile('private.png', 'png'), 'driver' => 'fixture'], ['Accept' => 'application/json'])
            ->assertOk();

        $scanId = (string) $response->json('scan_id');
        $signedPreviewUrl = (string) $response->json('preview_urls.1');

        // Owner can access signed preview cleanly.
        $this->actingAs($owner)
            ->get($signedPreviewUrl)
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Tampered signature must be rejected with 403.
        $tamperedUrl = str_contains($signedPreviewUrl, 'signature=')
            ? (string) preg_replace('/signature=[^&]+/', 'signature=deadbeef', $signedPreviewUrl)
            : $signedPreviewUrl.'&signature=deadbeef';

        $this->actingAs($owner)
            ->get($tamperedUrl)
            ->assertForbidden();

        // Cross-user IDOR attempts must all return 403.
        $this->actingAs($attacker)->getJson("/ocr/scans/{$scanId}")->assertForbidden();
        $this->actingAs($attacker)->get($signedPreviewUrl)->assertForbidden();
        $this->actingAs($attacker)->getJson("/ocr/scans/{$scanId}/export/txt")->assertForbidden();
        $this->actingAs($attacker)->deleteJson("/ocr/scans/{$scanId}")->assertForbidden();

        // Owner delete purges the scan.
        $this->actingAs($owner)->deleteJson("/ocr/scans/{$scanId}")->assertOk()->assertJsonPath('deleted', true);
        $this->actingAs($owner)->getJson("/ocr/scans/{$scanId}")->assertNotFound();
    } finally {
        $doc->cleanup();
    }
});

it('burns redactions, patches searchable PDF text layers, and exports all v1.0 formats with nosniff', function (): void {
    Storage::fake('local');
    $user = makeSecurityUser(7);
    $doc = OcrTestDocument::make(400, 300)->heading('EXPORT AND REDACT');

    try {
        $scanResponse = $this->actingAs($user)
            ->post('/ocr/scans', ['file' => $doc->toUploadedFile('redact-me.png', 'png'), 'driver' => 'fixture'], ['Accept' => 'application/json'])
            ->assertOk();

        $scanId = (string) $scanResponse->json('scan_id');

        // Redact a box and verify burned-in PNG preview returns black pixels at box center.
        $redactResponse = $this->actingAs($user)
            ->postJson("/ocr/scans/{$scanId}/redact", [
                'boxes' => [
                    [
                        'page' => 1,
                        'bbox' => ['x' => 0.1, 'y' => 0.1, 'w' => 0.5, 'h' => 0.4],
                        'fill_color' => '#000000',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('verified', true)
            ->assertJsonPath('box_count', 1);

        $redactedDocUrl = (string) $redactResponse->json('redacted_preview_url');
        expect($redactedDocUrl)->toContain('signature=');

        $redactedBytes = $this->actingAs($user)->get($redactedDocUrl)->assertOk()->streamedContent();
        $img = @imagecreatefromstring($redactedBytes);
        expect($img)->toBeInstanceOf(GdImage::class);
        $pixel = imagecolorat($img, 140, 90);
        expect($pixel)->toBe(0);
        unset($img);

        // Patch text layer without re-OCR and confirm PDF export carries the patched word.
        $this->actingAs($user)
            ->postJson("/ocr/scans/{$scanId}/patch-text-layer", [
                'pages' => [
                    [
                        'page_number' => 1,
                        'words' => [
                            ['text' => 'PATCHEDWORD', 'confidence' => 0.99, 'x' => 0.1, 'y' => 0.1, 'w' => 0.3, 'h' => 0.08],
                        ],
                    ],
                ],
                'dpi' => 150,
            ])
            ->assertOk()
            ->assertJsonPath('scan_id', $scanId)
            ->assertJsonPath('page_count', 1);

        $pdfResponse = $this->actingAs($user)
            ->get("/ocr/scans/{$scanId}/export/pdf")
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $pdfPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anagnosis-patched-export-'.bin2hex(random_bytes(6)).'.pdf';
        file_put_contents($pdfPath, $pdfResponse->getContent());

        try {
            expect((new PurePhpPdfInspector)->extractText($pdfPath))->toContain('PATCHEDWORD');
        } finally {
            @unlink($pdfPath);
        }

        // Verify all remaining v1.0 export formats return 200 with nosniff.
        foreach (['txt', 'md', 'json', 'csv', 'tsv'] as $format) {
            $this->actingAs($user)
                ->get("/ocr/scans/{$scanId}/export/{$format}")
                ->assertOk()
                ->assertHeader('X-Content-Type-Options', 'nosniff');
        }

        $this->actingAs($user)
            ->getJson("/ocr/scans/{$scanId}/export/nonexistent")
            ->assertStatus(415)
            ->assertJsonPath('code', 'unsupported_format');
    } finally {
        $doc->cleanup();
    }
});

it('supports OcrFake assertions alongside OcrTestDocument', function (): void {
    $fake = OcrFake::fake(OcrResult::mock(
        text: 'MOCKED OUTPUT',
        driver: 'fake',
        templateMatch: new TemplateMatchResult(
            decision: 'auto_applied',
            appliedTemplateId: 'tpl-1',
            appliedTemplateName: 'Mock Template',
            score: 0.96,
        ),
    ));
    $doc = OcrTestDocument::make(320, 240)->heading('FAKE TEST');

    try {
        $path = $doc->toPath('png');
        $result = $fake->scan(OcrDocumentInput::fromPath($path, 'invoice-sample.png'), new OcrOptions(templateId: 'tpl-1'));

        expect($result->text)->toBe('MOCKED OUTPUT');
        $fake->assertScanned('invoice-sample.png')
            ->assertScannedTimes(1)
            ->assertDriverUsed('fake')
            ->assertTemplateMatched('tpl-1');
    } finally {
        app(OcrManager::class)->clearFake();
        $doc->cleanup();
    }
});

it('runs ocr:install --components with import rewriting, ocr:doctor, ocr:prune, template CLI, and make:ocr-target', function (): void {
    $tempRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anagnosis-cli-'.bin2hex(random_bytes(8));
    $componentsDir = $tempRoot.'/components';
    $templatesDir = $tempRoot.'/templates';
    $scratchDir = $tempRoot.'/scratch';
    $oldScratchDir = $scratchDir.'/old-job';
    mkdir($oldScratchDir, 0700, true);
    touch($oldScratchDir, time() - 7200);

    $publishedConfig = config_path('ocr.php');
    $hadConfig = file_exists($publishedConfig);
    $originalConfigBytes = $hadConfig ? file_get_contents($publishedConfig) : null;

    $generatedTargetPath = app_path('Ocr/Targets/SampleRecordTarget.php');
    $hadTarget = file_exists($generatedTargetPath);

    config()->set('ocr.templates.store', 'json_files');
    config()->set('ocr.templates.json_path', $templatesDir);
    config()->set('ocr.storage.scratch_path', $scratchDir);

    try {
        // 1. ocr:install --components rewrites '../...' imports to '@phoenixpev/anagnosis' and preserves './*.vue'.
        $this->artisan('ocr:install', [
            '--components' => true,
            '--components-path' => $componentsDir,
            '--force' => true,
        ])->assertSuccessful();

        $vueFiles = glob($componentsDir.'/*.vue') ?: [];
        expect($vueFiles)->toHaveCount(11);

        $panelSource = (string) file_get_contents($componentsDir.'/OcrAiAssistPanel.vue');
        expect($panelSource)->toContain("from '@phoenixpev/anagnosis'");
        expect(preg_match('/from\s+[\'"]\.\.\//', $panelSource))->toBe(0);

        // 2. ocr:doctor exits cleanly even when optional binaries are missing.
        $this->artisan('ocr:doctor')
            ->expectsOutputToContain('Anagnosis OCR Environment Diagnostics')
            ->assertSuccessful();

        // 3. ocr:prune dry-run preserves dir; live prune removes old scratch dir.
        $this->artisan('ocr:prune', ['--hours' => 1, '--dry-run' => true])->assertSuccessful();
        expect(is_dir($oldScratchDir))->toBeTrue();

        $this->artisan('ocr:prune', ['--hours' => 1])->assertSuccessful();
        expect(is_dir($oldScratchDir))->toBeFalse();

        // 4. ocr:templates:import (--dry-run + real) and ocr:templates:export round-trip.
        $packPath = $tempRoot.'/sample-pack.json';
        $packPayload = [
            'format' => 'phoenixpev.anagnosis.template_pack',
            'schema_version' => 1,
            'exported_at' => '2026-12-24T00:00:00Z',
            'templates' => [
                [
                    'slug' => 'cli-demo-template',
                    'name' => 'CLI Demo Template',
                    'description' => 'Imported via Artisan CLI',
                    'target_key' => null,
                    'ocr_profile' => 'balanced',
                    'mode' => 'standard',
                    'schema_version' => 1,
                    'version' => 1,
                    'filename_pattern' => null,
                    'auto_tags' => ['cli'],
                    'definition' => ['zones' => []],
                ],
            ],
        ];
        file_put_contents($packPath, json_encode($packPayload, JSON_THROW_ON_ERROR));

        $this->artisan('ocr:templates:import', ['path' => $packPath, '--dry-run' => true])
            ->expectsOutputToContain('[DRY RUN]')
            ->assertSuccessful();

        $this->artisan('ocr:templates:import', ['path' => $packPath])
            ->expectsOutputToContain('cli-demo-template')
            ->assertSuccessful();

        $exportedPath = $tempRoot.'/exported-pack.json';
        $this->artisan('ocr:templates:export', ['--slug' => 'cli-demo-template', '--output' => $exportedPath])
            ->assertSuccessful();
        expect($exportedPath)->toBeFile();

        $exportedData = json_decode((string) file_get_contents($exportedPath), true, 512, JSON_THROW_ON_ERROR);
        expect($exportedData['templates'][0]['slug'] ?? null)->toBe('cli-demo-template');

        // 5. make:ocr-target generates a valid class stub.
        $this->artisan('make:ocr-target', ['name' => 'SampleRecordTarget', '--force' => true])
            ->assertSuccessful();
        expect($generatedTargetPath)->toBeFile();
        expect((string) file_get_contents($generatedTargetPath))->toContain('class SampleRecordTarget extends OcrTarget');
    } finally {
        if ($hadConfig && is_string($originalConfigBytes)) {
            file_put_contents($publishedConfig, $originalConfigBytes);
        } elseif (! $hadConfig && file_exists($publishedConfig)) {
            @unlink($publishedConfig);
        }

        if (! $hadTarget && file_exists($generatedTargetPath)) {
            @unlink($generatedTargetPath);
        }

        File::deleteDirectory($tempRoot);
    }
});

it('returns 404 when PreviewController variant=redacted or preprocessed is missing instead of falling back to original', function (): void {
    Storage::fake('local');
    $owner = makeSecurityUser(21);
    $doc = OcrTestDocument::make(320, 240)->heading('PREVIEW VARIANT CHECK');

    try {
        $scanResponse = $this->actingAs($owner)
            ->post('/ocr/scans', ['file' => $doc->toUploadedFile('variant-check.png', 'png'), 'driver' => 'fixture'], ['Accept' => 'application/json'])
            ->assertOk();

        $scanId = (string) $scanResponse->json('scan_id');
        $originalUrl = (string) $scanResponse->json('preview_urls.1');

        // Confirm original preview exists and serves 200.
        $this->actingAs($owner)->get($originalUrl)->assertOk();

        // Missing redacted variant must return 404 redaction_not_found, never the original image.
        $missingRedactedUrl = URL::temporarySignedRoute(
            'ocr.scans.page.preview',
            now()->addMinutes(15),
            ['scan' => $scanId, 'page' => 1, 'variant' => 'redacted'],
        );
        $this->actingAs($owner)
            ->get($missingRedactedUrl)
            ->assertNotFound()
            ->assertJsonPath('code', 'redaction_not_found');

        // Missing preprocessed variant must return 404 preview_not_found.
        $missingPreprocessedUrl = URL::temporarySignedRoute(
            'ocr.scans.page.preview',
            now()->addMinutes(15),
            ['scan' => $scanId, 'page' => 1, 'variant' => 'preprocessed'],
        );
        $this->actingAs($owner)
            ->get($missingPreprocessedUrl)
            ->assertNotFound()
            ->assertJsonPath('code', 'preview_not_found');

        // Unknown variant must also return 404 preview_not_found.
        $unknownVariantUrl = URL::temporarySignedRoute(
            'ocr.scans.page.preview',
            now()->addMinutes(15),
            ['scan' => $scanId, 'page' => 1, 'variant' => 'thumbnail'],
        );
        $this->actingAs($owner)
            ->get($unknownVariantUrl)
            ->assertNotFound()
            ->assertJsonPath('code', 'preview_not_found');
    } finally {
        $doc->cleanup();
    }
});

it('forbids authenticated users from mutating or deleting global templates (HTTP 403)', function (): void {
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_01_01_000001_create_ocr_templates_table.php';
    $migration->up();

    config()->set('ocr.templates.store', 'database');

    $store = app(DatabaseTemplateStore::class);
    $global = $store->save(new OcrTemplateData(
        id: null,
        slug: 'global-shared-layout',
        name: 'Global Shared Layout',
        definition: ['zones' => []],
    ), null);

    expect($global->ownerScopeKey)->toBe('global');

    $user = makeSecurityUser(33);

    // Read-only fallback access succeeds.
    $this->actingAs($user)
        ->getJson('/ocr/templates/global-shared-layout')
        ->assertOk()
        ->assertJsonPath('slug', 'global-shared-layout');

    // Update attempt returns 403 forbidden.
    $this->actingAs($user)
        ->putJson('/ocr/templates/global-shared-layout', [
            'name' => 'Tampered Global Layout',
            'definition' => ['zones' => []],
        ])
        ->assertForbidden()
        ->assertJsonPath('code', 'forbidden');

    // Delete attempt returns 403 forbidden.
    $this->actingAs($user)
        ->deleteJson('/ocr/templates/global-shared-layout')
        ->assertForbidden()
        ->assertJsonPath('code', 'forbidden');

    // Global template remains unchanged and active.
    $reloaded = $store->find('global-shared-layout', null);
    expect($reloaded)->not->toBeNull();
    expect($reloaded?->name)->toBe('Global Shared Layout');
    expect($reloaded?->version)->toBe($global->version);
});

it('handles Request, ProcessOcrDocument, and ProcessOcrBatch in the ocr rate limiter without TypeError', function (): void {
    config()->set('ocr.limits.rate_limit_per_minute', 60);

    $limiter = RateLimiter::limiter('ocr');
    expect($limiter)->toBeCallable();

    $user = makeSecurityUser(71);
    $authRequest = Request::create('/ocr/scans', 'POST', [], [], [], ['REMOTE_ADDR' => '198.51.100.10']);
    $authRequest->setUserResolver(static fn (): User => $user);

    $anonRequest = Request::create('/ocr/scans', 'POST', [], [], [], ['REMOTE_ADDR' => '198.51.100.11']);
    $anonRequest->setUserResolver(static fn (): ?User => null);

    $authLimit = $limiter($authRequest);
    $anonLimit = $limiter($anonRequest);
    expect($authLimit)->toBeInstanceOf(Limit::class);
    expect($anonLimit)->toBeInstanceOf(Limit::class);

    $docJob = new ProcessOcrDocument(scanId: 'scan-rl-1', driver: 'fixture', userId: '71');
    $batchJob = new ProcessOcrBatch(batchId: 'batch-rl-1', scanIds: ['scan-rl-1'], driver: 'fixture', userId: '71');
    $anonDocJob = new ProcessOcrDocument(scanId: 'scan-rl-2', driver: 'fixture', userId: null);
    $anonBatchJob = new ProcessOcrBatch(batchId: 'batch-rl-2', scanIds: ['scan-rl-2'], driver: 'fixture', userId: null);

    expect($limiter($docJob))->toBeInstanceOf(Limit::class);
    expect($limiter($batchJob))->toBeInstanceOf(Limit::class);
    expect($limiter($anonDocJob))->toBeInstanceOf(Limit::class);
    expect($limiter($anonBatchJob))->toBeInstanceOf(Limit::class);

    $middleware = new RateLimited('ocr');

    $docRan = false;
    $middleware->handle($docJob, static function () use (&$docRan): void {
        $docRan = true;
    });
    expect($docRan)->toBeTrue();

    $batchRan = false;
    $middleware->handle($batchJob, static function () use (&$batchRan): void {
        $batchRan = true;
    });
    expect($batchRan)->toBeTrue();
});

it('fails closed with 403 on TemplateCrudActions mutations when an authenticated user resolves to null owner', function (): void {
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_01_01_000001_create_ocr_templates_table.php';
    $migration->up();

    config()->set('ocr.templates.store', 'database');
    config()->set('ocr.templates.multi_tenant', true);
    config()->set('ocr.templates.owner_resolver', static fn (): mixed => null);

    try {
        $store = app(DatabaseTemplateStore::class);
        $global = $store->save(new OcrTemplateData(
            id: null,
            slug: 'tenant-fail-closed-tpl',
            name: 'Tenant Fail Closed Template',
            definition: ['zones' => []],
        ), null);

        $user = makeSecurityUser(44);
        $actions = app(TemplateCrudActions::class);

        $operations = [
            'store' => static fn (): mixed => $actions->store([
                'slug' => 'unauthorized-created-tpl',
                'name' => 'Unauthorized Created Template',
                'definition' => ['zones' => []],
            ], $user),
            'update' => static fn (): mixed => $actions->update('tenant-fail-closed-tpl', [
                'name' => 'Tampered Name',
                'definition' => ['zones' => []],
            ], $user),
            'destroy' => static fn (): mixed => $actions->destroy('tenant-fail-closed-tpl', $user),
            'importPack' => static fn (): mixed => $actions->importPack([
                'format' => TemplatePackValidator::FORMAT_IDENTIFIER,
                'schema_version' => 1,
                'exported_at' => '2026-12-24T00:00:00Z',
                'templates' => [
                    [
                        'slug' => 'unauthorized-imported-tpl',
                        'name' => 'Unauthorized Imported Template',
                        'description' => null,
                        'target_key' => null,
                        'ocr_profile' => 'balanced',
                        'mode' => 'standard',
                        'schema_version' => 1,
                        'version' => 1,
                        'filename_pattern' => null,
                        'auto_tags' => [],
                        'definition' => ['zones' => []],
                    ],
                ],
            ], $user),
        ];

        foreach ($operations as $operation => $callback) {
            try {
                $callback();
                test()->fail("Expected TemplateCrudActions::{$operation}() to fail closed with HTTP 403.");
            } catch (OcrException $e) {
                expect($e->httpStatus, "operation {$operation} HTTP status")->toBe(403);
                expect($e->errorCode, "operation {$operation} error code")->toBe('forbidden');
            }
        }

        $reloaded = $store->find('tenant-fail-closed-tpl', null);
        expect($reloaded)->not->toBeNull();
        expect($reloaded?->name)->toBe('Tenant Fail Closed Template');
        expect($reloaded?->version)->toBe($global->version);
        expect($store->find('unauthorized-created-tpl', null))->toBeNull();
        expect($store->find('unauthorized-imported-tpl', null))->toBeNull();
    } finally {
        config()->set('ocr.templates.multi_tenant', false);
        config()->set('ocr.templates.owner_resolver', null);
    }
});
