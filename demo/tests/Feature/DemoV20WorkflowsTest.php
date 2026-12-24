<?php

declare(strict_types=1);

use App\Http\Controllers\DemoPlaygroundController;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Phoenixpev\Anagnosis\Contracts\TemplateStore;
use Phoenixpev\Anagnosis\Enums\ExportFormat;
use Phoenixpev\Anagnosis\Models\OcrDropLink;
use Phoenixpev\Anagnosis\Models\OcrExtraction;
use Phoenixpev\Anagnosis\Support\WebhookSigner;

it('exposes v2.0 playground props including targets, debug-gated pipeline inspector, 14 export formats, container limits, custody preview, and webhook preview', function (): void {
    $this->seed(DemoSeeder::class);

    $this->get('/playground')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('Playground')
            ->has('targets', 2)
            ->where('targets.0.key', 'invoice')
            ->where('targets.1.key', 'contact')
            ->where('debugEnabled', true)
            ->has('pipelineTrace', fn (AssertableInertia $trace): AssertableInertia => $trace
                ->hasAll(['engine', 'driver', 'data_locality', 'stage_timings_ms', 'cache_hit', 'retry_count'])
            )
            ->has('stageSnapshots', 6)
            ->has('exportFormats', 14)
            ->has('containerLimits', fn (AssertableInertia $limits): AssertableInertia => $limits
                ->hasAll([
                    'allow_container_uploads',
                    'max_container_files',
                    'max_container_nesting_depth',
                    'max_container_uncompressed_kb',
                    'allowed_mime_types',
                ])
            )
            ->has('chainOfCustodyPreview', fn (AssertableInertia $custody): AssertableInertia => $custody
                ->where('algorithm', 'sha256')
                ->where('schema_version', 1)
                ->where('verified', true)
                ->has('chain_hash')
                ->has('payload_hash')
                ->etc()
            )
            ->has('webhookPreview', fn (AssertableInertia $webhook): AssertableInertia => $webhook
                ->where('signature_header', WebhookSigner::SIGNATURE_HEADER)
                ->where('algorithm', 'hmac-sha256')
                ->where('verified', true)
                ->where('ephemeral_preview_only', true)
                ->has('signature')
                ->etc()
            )
        );

    config()->set('demo.debug_inspector', false);

    $this->get('/playground')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('Playground')
            ->where('debugEnabled', false)
            ->where('pipelineTrace', null)
            ->where('stageSnapshots', [])
        );
});

it('returns all 14 ExportFormat cases (6 v1.0 + 8 v2.0) and container limits from GET /playground/formats', function (): void {
    $this->seed(DemoSeeder::class);

    $response = $this->getJson('/playground/formats')
        ->assertOk()
        ->assertJsonCount(14, 'formats')
        ->assertJsonStructure([
            'formats' => [
                '*' => ['format', 'label', 'mime_type', 'extension', 'version', 'available'],
            ],
            'containers' => [
                'allow_container_uploads',
                'max_container_files',
                'max_container_nesting_depth',
                'max_container_uncompressed_kb',
                'allowed_mime_types',
            ],
        ]);

    /** @var list<array{format: string, version: string}> $formats */
    $formats = $response->json('formats');
    $expectedFormats = array_map(
        static fn (ExportFormat $format): string => $format->value,
        ExportFormat::cases(),
    );
    $actualFormats = array_column($formats, 'format');
    expect($actualFormats)->toBe($expectedFormats);

    $v10Formats = array_column(
        array_filter($formats, static fn (array $entry): bool => $entry['version'] === 'v1.0'),
        'format',
    );
    $v20Formats = array_column(
        array_filter($formats, static fn (array $entry): bool => $entry['version'] === 'v2.0'),
        'format',
    );
    expect($v10Formats)->toHaveCount(6);
    expect($v20Formats)->toHaveCount(8);

    // Unauthenticated JSON requests outside local/testing fail closed with 401.
    $originalEnv = app()['env'];
    try {
        Auth::logout();
        app()['env'] = 'staging';
        config()->set('demo.auto_auth_enabled', false);

        $this->getJson('/playground/formats')->assertUnauthorized();
    } finally {
        Auth::logout();
        app()['env'] = $originalEnv;
    }
});

it('returns schema for registered invoice target and 404 for unknown or unregistered class names on GET /playground/targets/{target}', function (): void {
    $this->seed(DemoSeeder::class);

    $targetResponse = $this->getJson('/playground/targets/invoice')
        ->assertOk()
        ->assertJsonPath('key', 'invoice')
        ->assertJsonPath('model_name', 'Invoice')
        ->assertJsonPath('can_create', true)
        ->assertJsonStructure([
            'key',
            'label',
            'model_name',
            'can_create',
            'fields',
            'relations',
            'rules',
            'field_rules',
            'scaffolded_fields',
            'attribute_metadata',
        ]);

    /** @var list<array{key: string, rules?: list<string>}> $targetFields */
    $targetFields = $targetResponse->json('fields');
    expect($targetFields)->not->toBeEmpty();
    expect($targetFields[0])->toHaveKey('rules');
    expect($targetFields[0]['rules'])->toBeArray();

    $currencyField = collect($targetFields)->firstWhere('key', 'currency');
    expect($currencyField)->not->toBeNull();
    expect($currencyField['rules'])->toBe(['size:3']);
    expect($targetResponse->json('field_rules.currency'))->toBe(['size:3']);

    foreach (['unknown-target', 'stdClass', 'User', 'App-Models-User', 'App%5CModels%5CUser'] as $candidate) {
        $this->getJson("/playground/targets/{$candidate}")->assertNotFound();
    }

    $this->getJson('/playground/targets/unregistered')
        ->assertNotFound()
        ->assertJsonPath('code', 'target_not_found');

    $originalEnv = app()['env'];
    try {
        Auth::logout();
        app()['env'] = 'staging';
        config()->set('demo.auto_auth_enabled', false);

        $this->getJson('/playground/targets/invoice')->assertUnauthorized();
    } finally {
        Auth::logout();
        app()['env'] = $originalEnv;
    }
});

it('creates signed handoff and drop-link URLs with expiry and quota without exposing raw token, token_hash, or filesystem paths', function (): void {
    $this->seed(DemoSeeder::class);

    $handoffResponse = $this->postJson('/playground/handoff', [
        'target_key' => 'invoice',
        'max_uploads' => 1,
        'expires_in_minutes' => 15,
    ])
        ->assertCreated()
        ->assertJsonMissingPath('token')
        ->assertJsonMissingPath('token_hash')
        ->assertJsonPath('target_key', 'invoice')
        ->assertJsonPath('max_uploads', 1)
        ->assertJsonPath('upload_count', 0)
        ->assertJsonPath('remaining_uploads', 1)
        ->assertJsonStructure([
            'id',
            'url',
            'qr_url',
            'upload_url',
            'target_key',
            'max_uploads',
            'upload_count',
            'remaining_uploads',
            'expires_at',
        ]);

    $handoffId = (string) $handoffResponse->json('id');
    $handoffUrl = (string) $handoffResponse->json('url');
    $handoffUploadUrl = (string) $handoffResponse->json('upload_url');
    expect($handoffUrl)->toContain('/handoff/');
    expect($handoffUrl)->toContain('signature=');
    expect($handoffUrl)->toContain('expires=');
    expect($handoffUploadUrl)->toContain('signature=');
    expect($handoffResponse->json('qr_url'))->toBe($handoffUrl);

    $handoffRecord = OcrDropLink::query()->findOrFail($handoffId);
    expect($handoffRecord->token_hash)->toMatch('/^[0-9a-f]{64}$/');
    $handoffBody = (string) $handoffResponse->getContent();
    expect($handoffBody)->not->toContain($handoffRecord->token_hash);
    foreach ([storage_path(), base_path(), sys_get_temp_dir()] as $internalPath) {
        expect($handoffBody)->not->toContain($internalPath);
        expect($handoffBody)->not->toContain(str_replace('\\', '\\\\', $internalPath));
    }

    $dropLinkResponse = $this->postJson('/playground/drop-links', [
        'target_key' => 'invoice',
        'max_uploads' => 5,
        'expires_in_minutes' => 30,
    ])
        ->assertCreated()
        ->assertJsonMissingPath('token')
        ->assertJsonMissingPath('token_hash')
        ->assertJsonPath('target_key', 'invoice')
        ->assertJsonPath('max_uploads', 5)
        ->assertJsonPath('upload_count', 0)
        ->assertJsonPath('remaining_uploads', 5)
        ->assertJsonStructure([
            'id',
            'url',
            'upload_url',
            'target_key',
            'max_uploads',
            'upload_count',
            'remaining_uploads',
            'expires_at',
        ]);

    $dropLinkId = (string) $dropLinkResponse->json('id');
    $dropLinkUrl = (string) $dropLinkResponse->json('url');
    expect($dropLinkUrl)->toContain('/drop/');
    expect($dropLinkUrl)->toContain('signature=');
    expect($dropLinkUrl)->toContain('expires=');

    $dropLinkRecord = OcrDropLink::query()->findOrFail($dropLinkId);
    expect($dropLinkRecord->token_hash)->toMatch('/^[0-9a-f]{64}$/');
    $dropLinkBody = (string) $dropLinkResponse->getContent();
    expect($dropLinkBody)->not->toContain($dropLinkRecord->token_hash);
    foreach ([storage_path(), base_path(), sys_get_temp_dir()] as $internalPath) {
        expect($dropLinkBody)->not->toContain($internalPath);
        expect($dropLinkBody)->not->toContain(str_replace('\\', '\\\\', $internalPath));
    }

    // Invalid target key and excessive expiry fail validation with 422.
    $this->postJson('/playground/handoff', [
        'target_key' => 'unregistered_target',
        'expires_in_minutes' => 15,
    ])->assertUnprocessable();

    $this->postJson('/playground/handoff', [
        'target_key' => 'invoice',
        'expires_in_minutes' => 120,
    ])->assertUnprocessable();

    $this->postJson('/playground/drop-links', [
        'target_key' => 'invoice',
        'expires_in_minutes' => 20000,
    ])->assertUnprocessable();
});

it('runs dry-run pattern learning via POST /playground/pattern-learn without modifying stored templates', function (): void {
    $this->seed(DemoSeeder::class);
    $demoUser = User::query()->where('email', 'demo@anagnosis.test')->firstOrFail();

    $templateStore = app(TemplateStore::class);
    $before = $templateStore->activeFor($demoUser)
        ->first(static fn ($candidate): bool => $candidate->slug === 'acme-invoice');
    expect($before)->not->toBeNull();

    $templateKey = $before->id ?? $before->slug;
    $originalVersion = $before->version;
    $originalDefinition = $before->definition;

    $response = $this->postJson('/playground/pattern-learn', [
        'template_id' => $templateKey,
        'corrections' => [
            [
                'field_key' => 'invoice_number',
                'zone_id' => 'z_field_invoice_number',
                'original_value' => 'INV-2026-001',
                'corrected_value' => 'INV-2026-001',
                'corrected_bbox' => [
                    'x' => 0.42,
                    'y' => 0.14,
                    'w' => 0.2,
                    'h' => 0.03,
                ],
            ],
        ],
    ])
        ->assertOk()
        ->assertJsonPath('template_slug', 'acme-invoice')
        ->assertJsonPath('dry_run', true)
        ->assertJsonPath('persisted', false)
        ->assertJsonPath('base_version', $originalVersion)
        ->assertJsonPath('preview_version', $originalVersion + 1)
        ->assertJsonStructure([
            'template_id',
            'template_slug',
            'dry_run',
            'persisted',
            'base_version',
            'preview_version',
            'suggestion_count',
            'suggestions',
            'preview_zones',
        ]);

    expect((int) $response->json('suggestion_count'))->toBeGreaterThanOrEqual(1);

    // Reload template and assert stored state is completely unmodified.
    $after = $templateStore->activeFor($demoUser)
        ->first(static fn ($candidate): bool => $candidate->slug === 'acme-invoice');
    expect($after)->not->toBeNull();
    expect($after->version)->toBe($originalVersion);
    expect($after->definition)->toBe($originalDefinition);

    $this->postJson('/playground/pattern-learn', [
        'template_id' => 'does-not-exist-template',
        'corrections' => [
            [
                'field_key' => 'invoice_number',
                'corrected_value' => 'INV-2026-001',
            ],
        ],
    ])
        ->assertNotFound()
        ->assertJsonPath('code', 'template_not_found');

    $this->postJson('/playground/pattern-learn', [
        'template_id' => $templateKey,
        'corrections' => [],
    ])->assertUnprocessable();
});

it('returns deterministic custody hashes and ephemeral HMAC webhook signatures without reading secret config keys', function (): void {
    $this->seed(DemoSeeder::class);

    $custodyInputA = [
        'scan_id' => '11111111-1111-4111-8111-111111111111',
        'file_hash' => str_repeat('a', 64),
        'template_version' => 2,
        'driver' => 'fixture',
        'previous_hash' => str_repeat('b', 64),
        'committed_at' => '2026-12-24T12:00:00Z',
        'extracted_payload' => [
            'total_amount' => '504.00',
            'invoice_number' => 'INV-2026-001',
        ],
    ];
    $custodyInputB = [
        ...$custodyInputA,
        'extracted_payload' => [
            'invoice_number' => 'INV-2026-001',
            'total_amount' => '504.00',
        ],
    ];

    $custodyA = $this->postJson('/playground/custody-preview', $custodyInputA)
        ->assertOk()
        ->assertJsonPath('algorithm', 'sha256')
        ->assertJsonPath('schema_version', 1)
        ->assertJsonPath('verified', true);

    $custodyB = $this->postJson('/playground/custody-preview', $custodyInputB)
        ->assertOk()
        ->assertJsonPath('verified', true);

    expect((string) $custodyA->json('payload_hash'))->toMatch('/^[0-9a-f]{64}$/');
    expect((string) $custodyA->json('chain_hash'))->toMatch('/^[0-9a-f]{64}$/');
    expect($custodyB->json('payload_hash'))->toBe($custodyA->json('payload_hash'));
    expect($custodyB->json('chain_hash'))->toBe($custodyA->json('chain_hash'));

    $this->postJson('/playground/custody-preview', [
        'file_hash' => 'not-a-sha256-hash',
    ])->assertUnprocessable();

    $productionSecret = 'super-secret-prod-webhook-key-never-leak';
    config()->set('ocr.webhooks.signing_secret', $productionSecret);

    $webhookTimestamp = 1766577600;
    $webhookInput = [
        'event' => 'ocr.extraction.approved',
        'timestamp' => $webhookTimestamp,
        'payload' => [
            'event' => 'ocr.extraction.approved',
            'target_key' => 'invoice',
            'status' => 'committed',
        ],
    ];

    $webhookA = $this->postJson('/playground/webhook-preview', $webhookInput)
        ->assertOk()
        ->assertJsonPath('signature_header', WebhookSigner::SIGNATURE_HEADER)
        ->assertJsonPath('algorithm', 'hmac-sha256')
        ->assertJsonPath('event', 'ocr.extraction.approved')
        ->assertJsonPath('timestamp', $webhookTimestamp)
        ->assertJsonPath('verified', true)
        ->assertJsonPath('ephemeral_preview_only', true);

    $webhookB = $this->postJson('/playground/webhook-preview', $webhookInput)
        ->assertOk();

    $signature = (string) $webhookA->json('signature');
    $payloadPreview = (string) $webhookA->json('payload_preview');
    expect($signature)->toMatch('/^t=1766577600,v1=[0-9a-f]{64}$/');
    expect($webhookB->json('signature'))->toBe($signature);

    $secretSignature = app(WebhookSigner::class)->sign($payloadPreview, $productionSecret, $webhookTimestamp);
    expect($signature)->not->toBe($secretSignature);
    expect($webhookA->getContent())->not->toContain($productionSecret);

    $this->postJson('/playground/webhook-preview', [
        'event' => 'invalid event name!',
    ])->assertUnprocessable();
});

it('includes trace and stage_snapshots from POST /demo/playground/debug-match only when demo.debug_inspector is enabled', function (): void {
    $this->seed(DemoSeeder::class);

    config()->set('demo.debug_inspector', true);

    $enabledResponse = $this->postJson('/demo/playground/debug-match', [
        'sample_id' => '10-acme-invoice-2-tilted',
    ])
        ->assertOk()
        ->assertJsonPath('debug_enabled', true)
        ->assertJsonStructure([
            'debug_enabled',
            'trace' => [
                'engine',
                'driver',
                'data_locality',
                'stage_timings_ms' => ['ocr_extract', 'template_match'],
                'cache_hit',
                'retry_count',
            ],
            'stage_snapshots' => [
                '*' => ['stage', 'label', 'duration_ms', 'status', 'summary', 'metrics'],
            ],
        ]);

    expect($enabledResponse->json('stage_snapshots'))->toHaveCount(2);

    config()->set('demo.debug_inspector', false);

    $this->postJson('/demo/playground/debug-match', [
        'sample_id' => '10-acme-invoice-2-tilted',
    ])
        ->assertOk()
        ->assertJsonPath('debug_enabled', false)
        ->assertJsonPath('trace', null)
        ->assertJsonPath('stage_snapshots', []);

    // In production with APP_DEBUG=false, debug inspector stays disabled even if demo.debug_inspector is true.
    $originalEnv = app()['env'];
    $originalDebug = config('app.debug');
    try {
        config()->set('demo.debug_inspector', true);
        config()->set('app.debug', false);
        app()['env'] = 'production';

        $controller = app(DemoPlaygroundController::class);
        $debugMethod = new ReflectionMethod($controller, 'isDebugInspectorEnabled');
        expect($debugMethod->invoke($controller))->toBeFalse();

        $this->withSession(['_token' => 'test-csrf-token'])
            ->postJson(
                '/demo/playground/debug-match',
                ['sample_id' => '10-acme-invoice-2-tilted'],
                ['X-CSRF-TOKEN' => 'test-csrf-token'],
            )
            ->assertOk()
            ->assertJsonPath('debug_enabled', false)
            ->assertJsonPath('trace', null)
            ->assertJsonPath('stage_snapshots', []);

        // Unauthenticated requests outside local/testing fail closed with 401.
        Auth::logout();
        app()['env'] = 'staging';
        config()->set('demo.auto_auth_enabled', false);

        $this->withSession(['_token' => 'test-csrf-token'])
            ->postJson(
                '/demo/playground/debug-match',
                ['sample_id' => '10-acme-invoice-2-tilted'],
                ['X-CSRF-TOKEN' => 'test-csrf-token'],
            )
            ->assertUnauthorized();
    } finally {
        Auth::logout();
        app()['env'] = $originalEnv;
        config()->set('app.debug', $originalDebug);
    }
});

it('exposes four-eyes demo props on /batch and guards POST /batch/switch-reviewer strictly by allowlist and environment', function (): void {
    $this->seed(DemoSeeder::class);

    $this->get('/batch')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('Batch')
            ->where('currentUser.email', 'demo@anagnosis.test')
            ->has('fourEyesDemoUsers', 2)
            ->where('canSwitchReviewer', true)
            ->where('fourEyesEnabled', true)
        );

    // Switch demo@anagnosis.test -> reviewer@anagnosis.test via JSON.
    $this->postJson('/batch/switch-reviewer', [
        'email' => 'reviewer@anagnosis.test',
    ])
        ->assertOk()
        ->assertJsonPath('switched', true)
        ->assertJsonPath('current_user.email', 'reviewer@anagnosis.test');
    expect(Auth::user()?->email)->toBe('reviewer@anagnosis.test');

    // Switch back to demo@anagnosis.test via JSON.
    $this->postJson('/batch/switch-reviewer', [
        'email' => 'demo@anagnosis.test',
    ])
        ->assertOk()
        ->assertJsonPath('switched', true)
        ->assertJsonPath('current_user.email', 'demo@anagnosis.test');
    expect(Auth::user()?->email)->toBe('demo@anagnosis.test');

    // Non-JSON request redirects back to /batch.
    $redirect = $this->post('/batch/switch-reviewer', [
        'email' => 'reviewer@anagnosis.test',
    ])->assertRedirect();
    expect((string) $redirect->headers->get('Location'))->toContain('/batch');

    // Reject arbitrary non-allowlisted email with 422.
    $this->postJson('/batch/switch-reviewer', [
        'email' => 'attacker@evil.example',
    ])->assertUnprocessable();

    // Fail closed with 403 outside local/testing environments (keep CSRF active with a matching token).
    $originalEnv = app()['env'];
    try {
        app()['env'] = 'production';
        $this->withSession(['_token' => 'test-csrf-token'])
            ->postJson(
                '/batch/switch-reviewer',
                ['email' => 'demo@anagnosis.test'],
                ['X-CSRF-TOKEN' => 'test-csrf-token'],
            )
            ->assertForbidden()
            ->assertJsonPath('code', 'demo_reviewer_switch_forbidden');
        expect(Auth::user()?->email)->toBe('reviewer@anagnosis.test');
    } finally {
        app()['env'] = $originalEnv;
    }
});

it('enforces end-to-end four-eyes approval blocking self-approval (403) and succeeding after reviewer switch (200)', function (): void {
    Storage::fake('local');
    $this->seed(DemoSeeder::class);

    $demoUser = User::query()->where('email', 'demo@anagnosis.test')->firstOrFail();
    $reviewerUser = User::query()->where('email', 'reviewer@anagnosis.test')->firstOrFail();

    $originalStoragePath = app()->storagePath();
    $tempStoragePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anagnosis-demo-four-eyes-'.bin2hex(random_bytes(8));
    app()->useStoragePath($tempStoragePath);

    try {
        $this->artisan('demo:generate-samples')->assertSuccessful();

        $seedResponse = $this->postJson('/demo/batches/seed-sample')
            ->assertCreated();

        $batchId = (string) $seedResponse->json('batch_id');
        /** @var list<array{id: string}> $seededExtractions */
        $seededExtractions = $seedResponse->json('extractions');
        expect($seededExtractions)->toHaveCount(3);
        $firstExtractionId = $seededExtractions[0]['id'];
        $secondExtractionId = $seededExtractions[1]['id'];

        // 1. Submitter requests approval -> pending_approval (v2).
        $requested = $this->postJson("/ocr/extractions/{$firstExtractionId}/request-approval", [
            'version_lock' => 1,
            'reason' => 'Ready for independent review',
        ])
            ->assertOk()
            ->assertJsonPath('status', 'pending_approval')
            ->assertJsonPath('version_lock', 2);

        expect((string) $requested->json('committed_by_user_id'))->toBe((string) $demoUser->id);

        // 2. Self-approval by submitter fails closed with 403.
        $this->postJson("/ocr/extractions/{$firstExtractionId}/four-eyes/approve", [
            'version_lock' => 2,
            'note' => 'Attempted self-approval',
        ])
            ->assertForbidden()
            ->assertJsonPath('code', 'four_eyes_self_approval_forbidden');

        // /batch marks can_current_user_approve as false for the submitter.
        $this->get("/batch?batch={$batchId}")
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($firstExtractionId): void {
                $props = $page->toArray()['props'];
                /** @var list<array{id: string, can_current_user_approve: bool}> $items */
                $items = $props['extractions'];
                $target = collect($items)->firstWhere('id', $firstExtractionId);
                expect($target)->not->toBeNull();
                expect($target['can_current_user_approve'])->toBeFalse();
            });

        // Request approval on second extraction too so we can verify reject + optimistic lock conflict.
        $this->postJson("/ocr/extractions/{$secondExtractionId}/request-approval", [
            'version_lock' => 1,
            'reason' => 'Needs second verification',
        ])->assertOk()->assertJsonPath('status', 'pending_approval');

        // 3. Switch active demo reviewer to second account.
        $this->postJson('/batch/switch-reviewer', [
            'email' => 'reviewer@anagnosis.test',
        ])
            ->assertOk()
            ->assertJsonPath('switched', true);

        // /batch marks can_current_user_approve as true for the second reviewer.
        $this->get("/batch?batch={$batchId}")
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($firstExtractionId): void {
                $props = $page->toArray()['props'];
                /** @var list<array{id: string, can_current_user_approve: bool}> $items */
                $items = $props['extractions'];
                $target = collect($items)->firstWhere('id', $firstExtractionId);
                expect($target)->not->toBeNull();
                expect($target['can_current_user_approve'])->toBeTrue();
            });

        // 4. Stale version_lock fails closed with 409 Conflict.
        $this->postJson("/ocr/extractions/{$firstExtractionId}/four-eyes/approve", [
            'version_lock' => 1,
            'note' => 'Stale version attempt',
        ])->assertConflict();

        // 5. Second reviewer approves cleanly -> committed (v3).
        $approved = $this->postJson("/ocr/extractions/{$firstExtractionId}/four-eyes/approve", [
            'version_lock' => 2,
            'note' => 'Verified totals independently',
        ])
            ->assertOk()
            ->assertJsonPath('status', 'committed')
            ->assertJsonPath('version_lock', 3);

        expect((string) $approved->json('approved_by_user_id'))->toBe((string) $reviewerUser->id);
        expect($approved->json('approved_at'))->not->toBeNull();

        $persisted = OcrExtraction::query()->findOrFail($firstExtractionId);
        expect($persisted->status->value)->toBe('committed');
        expect((string) $persisted->approved_by_user_id)->toBe((string) $reviewerUser->id);

        // 6. Second reviewer rejects the other pending extraction.
        $this->postJson("/ocr/extractions/{$secondExtractionId}/four-eyes/reject", [
            'version_lock' => 2,
            'reason' => 'Totals unreadable',
        ])
            ->assertOk()
            ->assertJsonPath('status', 'rejected')
            ->assertJsonPath('version_lock', 3);
    } finally {
        app()->useStoragePath($originalStoragePath);
        File::deleteDirectory($tempStoragePath);
    }
});

it('exposes all 14 export formats, empty aiCompareProviders (zero egress), and zeroServerImageDefault false on /quick-scan and /importer', function (): void {
    Http::fake();
    $this->seed(DemoSeeder::class);
    config()->set('ocr.ai.default', null);

    $expectedFormats = array_map(
        static fn (ExportFormat $format): string => $format->value,
        ExportFormat::cases(),
    );

    foreach (['/quick-scan' => 'QuickScan', '/importer' => 'Importer'] as $route => $component) {
        $this->get($route)
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($component, $expectedFormats): void {
                $page->component($component)
                    ->has('availableExportFormats', 14)
                    ->where('aiCompareProviders', [])
                    ->where('zeroServerImageDefault', false);

                /** @var list<array{format: string, version: string}> $formats */
                $formats = $page->toArray()['props']['availableExportFormats'];
                expect(array_column($formats, 'format'))->toBe($expectedFormats);
                expect(array_filter($formats, static fn (array $entry): bool => $entry['version'] === 'v1.0'))->toHaveCount(6);
                expect(array_filter($formats, static fn (array $entry): bool => $entry['version'] === 'v2.0'))->toHaveCount(8);
            });
    }

    Http::assertNothingSent();
});

it('ships a valid demo/public/manifest.webmanifest with share_target pointing to /quick-scan using multipart/form-data', function (): void {
    $manifestPath = public_path('manifest.webmanifest');
    expect(is_file($manifestPath))->toBeTrue();

    $raw = file_get_contents($manifestPath);
    expect($raw)->toBeString();

    /** @var array<string, mixed> $manifest */
    $manifest = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

    expect($manifest['start_url'] ?? null)->toBe('/');
    expect($manifest['display'] ?? null)->toBe('standalone');
    expect($manifest['share_target'] ?? null)->toBeArray();

    /** @var array<string, mixed> $shareTarget */
    $shareTarget = $manifest['share_target'];
    expect($shareTarget['action'] ?? null)->toBe('/quick-scan');
    expect($shareTarget['method'] ?? null)->toBe('POST');
    expect($shareTarget['enctype'] ?? null)->toBe('multipart/form-data');

    /** @var array{files?: list<array{name?: string, accept?: list<string>}>} $params */
    $params = $shareTarget['params'] ?? [];
    expect($params['files'] ?? [])->not->toBeEmpty();
    expect($params['files'][0]['name'] ?? null)->toBe('files');
    expect($params['files'][0]['accept'] ?? [])->toContain('image/*', 'application/pdf');
    expect($params['files'][0]['accept'] ?? [])->not->toContain('text/plain');
    expect($params['files'][0]['accept'] ?? [])->toBe(['image/*', 'application/pdf']);
});
