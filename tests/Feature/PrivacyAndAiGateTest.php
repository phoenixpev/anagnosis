<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Phoenixpev\Anagnosis\Actions\RedactScanAction;
use Phoenixpev\Anagnosis\Actions\RunAiAssistAction;
use Phoenixpev\Anagnosis\Ai\OcrAiManager;
use Phoenixpev\Anagnosis\Ai\Privacy\AuditLogger;
use Phoenixpev\Anagnosis\Ai\Privacy\SensitivePayloadStripper;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Data\AiRequest;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrWord;
use Phoenixpev\Anagnosis\Data\PrivacyProfile;
use Phoenixpev\Anagnosis\Enums\AuditAction;
use Phoenixpev\Anagnosis\Enums\ContextScope;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Events\AiOcrConsentGranted;
use Phoenixpev\Anagnosis\Events\AiUsageRecorded;
use Phoenixpev\Anagnosis\Exceptions\AiConsentRequiredException;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\PrivacyBoundaryEscalationException;
use Phoenixpev\Anagnosis\Http\Middleware\EnsureAiProviderActive;
use Phoenixpev\Anagnosis\Models\OcrAuditLog;
use Phoenixpev\Anagnosis\Support\ConsentPolicyHasher;
use Phoenixpev\Anagnosis\Targets\OcrField;
use Phoenixpev\Anagnosis\Targets\OcrTarget;
use Phoenixpev\Anagnosis\Targets\OcrTargetRegistry;
use Phoenixpev\Anagnosis\Testing\OcrAiFake;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    Http::preventStrayRequests();
});

function makeAuthUser(int $id = 1, string $email = 'user@example.test'): User
{
    $user = new User;
    $user->forceFill([
        'id' => $id,
        'name' => 'Test User '.$id,
        'email' => $email,
    ]);
    $user->exists = true;

    return $user;
}

function seedWorkspaceScan(User $user, OcrResult $result, array $extraMeta = []): string
{
    $scanId = $result->id !== '' ? $result->id : 'scan-ai-test-1';

    app(WorkspaceStore::class)->putScan($scanId, [
        'scanId' => $scanId,
        'status' => 'completed',
        'progress' => ['processed_pages' => 1, 'total_pages' => 1, 'percent' => 100],
        'ownerType' => $user->getMorphClass(),
        'ownerId' => (string) $user->getAuthIdentifier(),
        'sessionId' => null,
        'originalFilename' => 'sample.png',
        'mimeType' => 'image/png',
        'fileHash' => $result->fileHash,
        'disk' => 'local',
        'originalPath' => null,
        'pageCount' => count($result->pages),
        'driver' => 'fixture',
        'profile' => 'balanced',
        'targetKey' => $extraMeta['targetKey'] ?? null,
        'retentionPolicy' => 'ephemeral',
        'passwordRequired' => false,
        ...$extraMeta,
    ], $result);

    return $scanId;
}

function mountAiRouteForRuntimeTest(): void
{
    config()->set('ocr.routes.ai_enabled', true);

    Route::middleware(['web', 'auth'])
        ->prefix('ocr')
        ->group(dirname(__DIR__, 2).'/routes/web.php');
}

function migrateAuditTable(): void
{
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_01_01_000009_create_ocr_audit_logs_table.php';
    $migration->up();
}

it('makes zero outbound HTTP calls and returns 404 ai_disabled when ai.default is null', function (): void {
    $user = makeAuthUser();
    $scanId = seedWorkspaceScan($user, OcrResult::mock(text: 'Hello local scan', id: 'scan-null-ai'));

    // Default boot has ai.default = null and routes.ai_enabled = null -> route omitted.
    expect(config('ocr.ai.default'))->toBeNull();
    expect(Route::has('ocr.scans.ai.assist'))->toBeFalse();

    $this->actingAs($user)
        ->getJson('/ocr/capabilities')
        ->assertOk()
        ->assertJsonPath('ai.enabled', false)
        ->assertJsonPath('ai.active_provider', null)
        ->assertJsonPath('ai.privacy_profile', null)
        ->assertJsonPath('ai.consent_policy_hash', null)
        ->assertJsonPath('ai.actions', [])
        ->assertJsonPath('ai.providers', []);

    $this->actingAs($user)
        ->postJson("/ocr/scans/{$scanId}/ai/assist", ['prompt' => 'Summarize'])
        ->assertNotFound();

    // When routes.ai_enabled = true but ai.default = null, middleware must return 404 ai_disabled.
    $middleware = app(EnsureAiProviderActive::class);
    $request = Request::create("/ocr/scans/{$scanId}/ai/assist", 'POST');
    $response = $middleware->handle($request, static fn (): Response => response('should-not-run', 200));

    expect($response->getStatusCode())->toBe(404);
    expect(json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR))
        ->toMatchArray(['code' => 'ai_disabled']);

    $manager = app(OcrAiManager::class);
    expect(static fn () => $manager->run(new AiRequest(prompt: 'Summarize')))
        ->toThrow(OcrException::class, 'AI assistance is currently disabled.');

    Http::assertNothingSent();
});

it('enforces HTTP 428 consent gate and rejects missing or tampered ai_consent_policy_hash', function (): void {
    Event::fake([AiOcrConsentGranted::class, AiUsageRecorded::class]);
    mountAiRouteForRuntimeTest();
    config()->set('ocr.ai.default', 'fake');

    $user = makeAuthUser();
    $scanId = seedWorkspaceScan($user, OcrResult::mock(text: 'Reference document body', id: 'scan-consent-1'));

    $caps = $this->actingAs($user)->getJson('/ocr/capabilities')->assertOk();
    $policyHash = (string) $caps->json('ai.consent_policy_hash');
    expect($policyHash)->toHaveLength(64);

    // 1. Missing consent -> 428.
    $this->actingAs($user)
        ->postJson("/ocr/scans/{$scanId}/ai/assist", [
            'provider' => 'fake',
            'action_key' => 'summarize',
            'stream' => false,
        ])
        ->assertStatus(428)
        ->assertJsonPath('code', 'ai_consent_required')
        ->assertJsonPath('required_provider', 'fake')
        ->assertJsonPath('consent_policy_hash', $policyHash);

    // 2. Tampered hash -> 428.
    $this->actingAs($user)
        ->postJson("/ocr/scans/{$scanId}/ai/assist", [
            'provider' => 'fake',
            'action_key' => 'summarize',
            'stream' => false,
            'ai_consent_confirmed' => true,
            'ai_consent_provider' => 'fake',
            'ai_consent_policy_hash' => str_repeat('0', 64),
        ])
        ->assertStatus(428)
        ->assertJsonPath('code', 'ai_consent_required');

    // 3. Mismatched provider confirmation -> 428.
    $this->actingAs($user)
        ->postJson("/ocr/scans/{$scanId}/ai/assist", [
            'provider' => 'fake',
            'action_key' => 'summarize',
            'stream' => false,
            'ai_consent_confirmed' => true,
            'ai_consent_provider' => 'openai',
            'ai_consent_policy_hash' => $policyHash,
        ])
        ->assertStatus(428)
        ->assertJsonPath('code', 'ai_consent_required');

    // 4. Valid consent (non-streaming JSON) -> 200.
    $this->actingAs($user)
        ->postJson("/ocr/scans/{$scanId}/ai/assist", [
            'provider' => 'fake',
            'action_key' => 'summarize',
            'stream' => false,
            'ai_consent_confirmed' => true,
            'ai_consent_provider' => 'fake',
            'ai_consent_policy_hash' => $policyHash,
        ])
        ->assertOk()
        ->assertJsonPath('provider', 'fake');

    Event::assertDispatched(AiOcrConsentGranted::class);
    Event::assertDispatched(AiUsageRecorded::class);

    // 5. Valid consent (SSE stream) -> 200 with meta/delta/done events.
    $sseResponse = $this->actingAs($user)
        ->postJson("/ocr/scans/{$scanId}/ai/assist", [
            'provider' => 'fake',
            'action_key' => 'summarize',
            'stream' => true,
            'ai_consent_confirmed' => true,
            'ai_consent_provider' => 'fake',
            'ai_consent_policy_hash' => $policyHash,
        ])
        ->assertOk();

    expect((string) $sseResponse->headers->get('Content-Type'))->toContain('text/event-stream');
    $sseBody = $sseResponse->streamedContent();
    expect($sseBody)
        ->toContain('event: meta')
        ->toContain('event: delta')
        ->toContain('event: done');

    Http::assertNothingSent();
});

it('blocks privacy boundary escalation when ollama attempts fallback to external fake provider (HTTP 403)', function (): void {
    Http::fake([
        'http://127.0.0.1:11434/api/chat' => Http::response(['error' => 'upstream down'], 500),
    ]);

    mountAiRouteForRuntimeTest();
    config()->set('ocr.ai.default', 'ollama');
    config()->set('ocr.ai.fallback', 'fake');
    config()->set('ocr.ai.providers.ollama.retry_times', 0);

    $manager = app(OcrAiManager::class);
    expect($manager->canFallback('ollama', 'fake'))->toBeFalse();
    expect(static fn () => $manager->assertFallbackAllowed('ollama', 'fake'))
        ->toThrow(PrivacyBoundaryEscalationException::class);

    $user = makeAuthUser();
    $scanId = seedWorkspaceScan($user, OcrResult::mock(text: 'Private self-hosted text', id: 'scan-escalate-1'));

    $this->actingAs($user)
        ->postJson("/ocr/scans/{$scanId}/ai/assist", [
            'provider' => 'ollama',
            'action_key' => 'summarize',
            'stream' => false,
        ])
        ->assertStatus(403)
        ->assertJsonPath('code', 'privacy_boundary_escalation');
});

it('strips ->sensitive(), ->pii(), and redaction-zone values before outbound AiRequest reaches provider', function (): void {
    mountAiRouteForRuntimeTest();
    config()->set('ocr.ai.default', 'fake');

    $fake = OcrAiFake::fake('Clean summary');
    $target = OcrTarget::make('secure_record')
        ->fields([
            OcrField::make('title')->type('string'),
            OcrField::make('national_tax_ref')->type('string')->sensitive()->pii(),
        ]);
    app(OcrTargetRegistry::class)->registerTarget($target);

    $user = makeAuthUser();
    $result = OcrResult::mock(
        text: 'Public Title SecretValue123 RedactedToken99',
        words: [
            new OcrWord('Public', 0.99, new BoundingBox(0.05, 0.05, 0.12, 0.03)),
            new OcrWord('Title', 0.99, new BoundingBox(0.20, 0.05, 0.10, 0.03)),
            new OcrWord('SecretValue123', 0.99, new BoundingBox(0.35, 0.05, 0.25, 0.03)),
            new OcrWord('RedactedToken99', 0.99, new BoundingBox(0.05, 0.20, 0.30, 0.04)),
        ],
        id: 'scan-strip-1',
        extractedFields: [
            'title' => 'Public Title',
            'national_tax_ref' => 'SecretValue123',
        ],
    );

    $scanId = seedWorkspaceScan($user, $result, [
        'targetKey' => 'secure_record',
        'redactionZones' => [
            ['page' => 1, 'bbox' => ['x' => 0.04, 'y' => 0.19, 'w' => 0.34, 'h' => 0.06]],
        ],
    ]);

    $profile = $fake->privacyProfile();
    $hash = ConsentPolicyHasher::forProvider('fake', $profile);

    $this->actingAs($user)
        ->postJson("/ocr/scans/{$scanId}/ai/assist", [
            'provider' => 'fake',
            'prompt' => 'Review Public Title SecretValue123 RedactedToken99',
            'scope' => ContextScope::TextOnly->value,
            'stream' => false,
            'ai_consent_confirmed' => true,
            'ai_consent_provider' => 'fake',
            'ai_consent_policy_hash' => $hash,
        ])
        ->assertOk();

    $fake->assertSentTo('fake', static function (AiRequest $request): bool {
        return ! str_contains((string) $request->documentText, 'SecretValue123')
            && ! str_contains((string) $request->documentText, 'RedactedToken99')
            && ! str_contains($request->prompt, 'SecretValue123')
            && ! str_contains($request->prompt, 'RedactedToken99')
            && str_contains((string) $request->documentText, '[REDACTED]')
            && str_contains((string) $request->documentText, 'Public Title');
    });

    // Also test OcrAiFake standalone assertion helpers.
    $untouchedFake = new OcrAiFake(providerName: 'sandbox', profile: new PrivacyProfile('Sandbox', DataLocality::External, true));
    $untouchedFake->assertNothingSent();
    $untouchedFake->recordConsentVerified('sandbox');
    $untouchedFake->assertConsentVerifiedFor('sandbox');
});

it('no-ops gracefully in Tier 1 without ocr_audit_logs and records append-only entries in Tier 4', function (): void {
    $user = makeAuthUser();

    // Tier 1: table not migrated -> AuditLogger returns null and /ocr/audit-logs returns empty list.
    $tier1Id = app(AuditLogger::class)->log(
        action: AuditAction::Scan,
        locality: DataLocality::LocalServer,
        driver: 'fixture',
    );
    expect($tier1Id)->toBeNull();

    $this->actingAs($user)
        ->getJson('/ocr/audit-logs')
        ->assertOk()
        ->assertJsonPath('data', []);

    // Tier 4: migrate ocr_audit_logs and verify AI assist records consent hash + hashed IP.
    migrateAuditTable();
    mountAiRouteForRuntimeTest();
    config()->set('ocr.ai.default', 'fake');

    $scanId = seedWorkspaceScan($user, OcrResult::mock(text: 'Audit trail sample', id: 'scan-audit-1'));
    $hash = app(OcrAiManager::class)->consentPolicyHash('fake');
    expect($hash)->toBeString()->toHaveLength(64);

    $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.42'])
        ->postJson("/ocr/scans/{$scanId}/ai/assist", [
            'provider' => 'fake',
            'action_key' => 'summarize',
            'stream' => false,
            'ai_consent_confirmed' => true,
            'ai_consent_provider' => 'fake',
            'ai_consent_policy_hash' => $hash,
        ])
        ->assertOk();

    $log = OcrAuditLog::query()->first();
    expect($log)->not->toBeNull();
    expect($log?->action)->toBe(AuditAction::AiAssist);
    expect($log?->ai_provider)->toBe('fake');
    expect($log?->data_locality)->toBe(DataLocality::External);
    expect($log?->consent_policy_hash)->toBe($hash);
    expect($log?->consent_accepted_at)->not->toBeNull();
    expect($log?->ip_hash)->not->toBeNull()->not->toBe('203.0.113.42');

    // Verify immutability error thrown directly if caller tries to mutate logged record.
    expect(static fn (): ?bool => $log?->delete())->toThrow(LogicException::class);

    $this->actingAs($user)
        ->getJson('/ocr/audit-logs')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ai_provider', 'fake')
        ->assertJsonPath('data.0.consent_policy_hash', $hash);

    // Unauthenticated call is denied.
    auth()->logout();
    $this->getJson('/ocr/audit-logs')->assertUnauthorized();

    // Direct AiConsentRequiredException contract check.
    expect((new AiConsentRequiredException('fake', (string) $hash))->httpStatus)->toBe(428);
});

it('enforces ocr.ai.allowed_providers allowlist and rejects disallowed or non-string provider overrides with 403', function (): void {
    mountAiRouteForRuntimeTest();
    config()->set('ocr.ai.default', 'fake');
    config()->set('ocr.ai.allowed_providers', null);

    $user = makeAuthUser();
    $scanId = seedWorkspaceScan($user, OcrResult::mock(text: 'Allowlist gate body', id: 'scan-allowlist-1'));
    $hash = ConsentPolicyHasher::forProvider('fake', new PrivacyProfile('Mock External AI (Sandbox)', DataLocality::External, true, 'Local Mock Sandbox'));

    // With allowed_providers = null, overriding to another provider must be denied with 403.
    $this->actingAs($user)
        ->postJson("/ocr/scans/{$scanId}/ai/assist", [
            'provider' => 'ollama',
            'action_key' => 'summarize',
            'stream' => false,
        ])
        ->assertStatus(403)
        ->assertJsonPath('code', 'ai_provider_not_allowed');

    // Non-string provider value must also be denied with 403.
    $this->actingAs($user)
        ->postJson("/ocr/scans/{$scanId}/ai/assist", [
            'provider' => ['ollama'],
            'action_key' => 'summarize',
            'stream' => false,
        ])
        ->assertStatus(403)
        ->assertJsonPath('code', 'ai_provider_not_allowed');

    // Explicit allowlist excluding 'ollama' still denies 'ollama' via HTTP and RunAiAssistAction directly.
    config()->set('ocr.ai.allowed_providers', ['fake']);
    $this->actingAs($user)
        ->postJson("/ocr/scans/{$scanId}/ai/assist", [
            'provider' => 'ollama',
            'action_key' => 'summarize',
            'stream' => false,
        ])
        ->assertStatus(403)
        ->assertJsonPath('code', 'ai_provider_not_allowed');

    try {
        app(RunAiAssistAction::class)->execute($scanId, [
            'provider' => 'ollama',
            'action_key' => 'summarize',
            'stream' => false,
        ], $user);
        test()->fail('Expected RunAiAssistAction to reject disallowed provider override.');
    } catch (OcrException $e) {
        expect($e->httpStatus)->toBe(403);
        expect($e->errorCode)->toBe('ai_provider_not_allowed');
    }

    // Active default provider continues to succeed when allowlisted.
    $this->actingAs($user)
        ->postJson("/ocr/scans/{$scanId}/ai/assist", [
            'provider' => 'fake',
            'action_key' => 'summarize',
            'stream' => false,
            'ai_consent_confirmed' => true,
            'ai_consent_provider' => 'fake',
            'ai_consent_policy_hash' => $hash,
        ])
        ->assertOk()
        ->assertJsonPath('provider', 'fake');

    // When 'ollama' is explicitly allowlisted, middleware permits the override through to execution.
    Http::fake([
        'http://127.0.0.1:11434/api/chat' => Http::response(['message' => ['content' => 'Self-hosted reply']], 200),
    ]);
    config()->set('ocr.ai.allowed_providers', ['fake', 'ollama']);
    $this->actingAs($user)
        ->postJson("/ocr/scans/{$scanId}/ai/assist", [
            'provider' => 'ollama',
            'action_key' => 'summarize',
            'stream' => false,
        ])
        ->assertOk()
        ->assertJsonPath('provider', 'ollama');
});

it('pseudonymizes PII consistently in SensitivePayloadStripper for external and self-hosted profiles', function (): void {
    $stripper = new SensitivePayloadStripper;
    $externalProfile = new PrivacyProfile('External AI', DataLocality::External, true);
    $selfHostedProfile = new PrivacyProfile('Local Ollama', DataLocality::SelfHosted, false);

    $request = new AiRequest(
        prompt: 'Follow up with Alice@Example.Test and check DE89 3704 0044 0532 0130 00 plus SecretRef99',
        documentText: 'Contact alice@example.test or bob@example.test; IBAN DE89 3704 0044 0532 0130 00; ref SecretRef99.',
        metadata: ['pseudonymize_pii' => true],
    );

    $externalOutcome = $stripper->strip(
        request: $request,
        sensitiveValues: ['tax_ref' => 'SecretRef99'],
        profile: $externalProfile,
    );

    $sanitizedDoc = (string) $externalOutcome['request']->documentText;
    $sanitizedPrompt = $externalOutcome['request']->prompt;

    expect($externalOutcome['stripped_keys'])->toContain('tax_ref');
    expect($externalOutcome['pseudonymized_count'])->toBe(5);
    expect($sanitizedDoc)
        ->toContain('[EMAIL_1]')
        ->toContain('[EMAIL_2]')
        ->toContain('[IBAN_1]')
        ->toContain('[REDACTED]')
        ->not->toContain('alice@example.test')
        ->not->toContain('bob@example.test')
        ->not->toContain('DE89 3704 0044 0532 0130 00')
        ->not->toContain('SecretRef99');
    expect($sanitizedPrompt)
        ->toContain('[EMAIL_1]')
        ->toContain('[IBAN_1]')
        ->toContain('[REDACTED]')
        ->not->toContain('Alice@Example.Test')
        ->not->toContain('SecretRef99');

    // Self-hosted profile without pseudonymization skips both stripping and pseudonymization.
    $plainRequest = new AiRequest(
        prompt: 'Check alice@example.test',
        documentText: 'Doc alice@example.test',
    );
    $untouched = $stripper->strip(
        request: $plainRequest,
        sensitiveValues: ['tax_ref' => 'alice@example.test'],
        profile: $selfHostedProfile,
        pseudonymizePii: false,
    );
    expect($untouched['stripped_keys'])->toBe([]);
    expect($untouched['pseudonymized_count'])->toBe(0);
    expect($untouched['request']->documentText)->toBe('Doc alice@example.test');

    // Self-hosted profile with explicit pseudonymizePii=true still replaces PII deterministically.
    $selfHostedPseudo = $stripper->strip(
        request: $plainRequest,
        profile: $selfHostedProfile,
        pseudonymizePii: true,
    );
    expect($selfHostedPseudo['stripped_keys'])->toBe([]);
    expect($selfHostedPseudo['pseudonymized_count'])->toBe(2);
    expect($selfHostedPseudo['request']->documentText)->toBe('Doc [EMAIL_1]');
    expect($selfHostedPseudo['request']->prompt)->toBe('Check [EMAIL_1]');
});

it('fails closed with 422 redaction_preview_required when redaction zones are not covered by the flattened preview hash', function (): void {
    Storage::fake('local');
    config()->set('ocr.ai.default', 'fake');
    config()->set('ocr.ai.allow_image_context', true);

    $user = makeAuthUser(88);
    $image = imagecreatetruecolor(120, 120);
    expect($image)->toBeInstanceOf(GdImage::class);
    $white = imagecolorallocate($image, 255, 255, 255);
    imagefilledrectangle($image, 0, 0, 120, 120, (int) $white);
    ob_start();
    imagepng($image, null, 6);
    $pngBytes = (string) ob_get_clean();
    unset($image);

    try {
        $result = OcrResult::mock(text: 'Redaction coverage check', id: 'scan-redact-hash-1');
        $scanId = seedWorkspaceScan($user, $result);
        $previewPath = "anagnosis/scans/{$scanId}/previews/page-1.png";
        Storage::disk('local')->put($previewPath, $pngBytes);

        $workspaceStore = app(WorkspaceStore::class);
        $workspaceStore->putPagePreview($scanId, 1, 'local', $previewPath, 'image/png', 120, 120);

        $initialZone = [
            'page' => 1,
            'bbox' => ['x' => 0.1, 'y' => 0.1, 'w' => 0.2, 'h' => 0.2],
            'fill_color' => '#000000',
        ];
        app(RedactScanAction::class)->execute($scanId, [$initialZone], $user);

        $profile = new PrivacyProfile('Mock External AI (Sandbox)', DataLocality::External, true, 'Local Mock Sandbox');
        $policyHash = ConsentPolicyHasher::forProvider('fake', $profile);
        $baseParams = [
            'provider' => 'fake',
            'action_key' => 'summarize',
            'scope' => ContextScope::ImageAndText->value,
            'page_numbers' => [1],
            'stream' => false,
            'ai_consent_confirmed' => true,
            'ai_consent_provider' => 'fake',
            'ai_consent_policy_hash' => $policyHash,
        ];

        $action = app(RunAiAssistAction::class);

        // 1. Caller sends ad-hoc redaction_zones not covered by the flattened preview hash -> 422.
        try {
            $action->execute($scanId, [
                ...$baseParams,
                'redaction_zones' => [
                    ['page' => 1, 'bbox' => ['x' => 0.6, 'y' => 0.6, 'w' => 0.2, 'h' => 0.2]],
                ],
            ], $user);
            test()->fail('Expected RunAiAssistAction to reject uncovered ad-hoc redaction_zones.');
        } catch (OcrException $e) {
            expect($e->httpStatus)->toBe(422);
            expect($e->errorCode)->toBe('redaction_preview_required');
        }

        // 2. Scan metadata gains a new zone after flattening -> 422.
        $meta = $workspaceStore->getMeta($scanId);
        expect($meta)->not->toBeNull();
        $meta['redactionZones'] = [
            ...($meta['redactionZones'] ?? []),
            ['page' => 1, 'bbox' => ['x' => 0.5, 'y' => 0.5, 'w' => 0.2, 'h' => 0.2]],
        ];
        $workspaceStore->putScan($scanId, $meta);

        try {
            $action->execute($scanId, $baseParams, $user);
            test()->fail('Expected RunAiAssistAction to reject stale flattened preview after new metadata zone.');
        } catch (OcrException $e) {
            expect($e->httpStatus)->toBe(422);
            expect($e->errorCode)->toBe('redaction_preview_required');
        }
    } finally {
        config()->set('ocr.ai.allow_image_context', false);
    }
});
