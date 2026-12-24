<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Phoenixpev\Anagnosis\Ai\OcrAiManager;
use Phoenixpev\Anagnosis\Ai\Privacy\AuditLogger;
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
