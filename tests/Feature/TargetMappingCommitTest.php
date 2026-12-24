<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Phoenixpev\Anagnosis\Actions\GetTargetSchemaAction;
use Phoenixpev\Anagnosis\Ai\OcrAiManager;
use Phoenixpev\Anagnosis\Data\TargetCommitResult;
use Phoenixpev\Anagnosis\Enums\ExtractionStatus;
use Phoenixpev\Anagnosis\OcrManager;
use Phoenixpev\Anagnosis\OcrServiceProvider;
use Phoenixpev\Anagnosis\Storage\BinaryLocator;
use Phoenixpev\Anagnosis\Targets\OcrField;
use Phoenixpev\Anagnosis\Targets\OcrRelation;
use Phoenixpev\Anagnosis\Targets\OcrTarget;
use Phoenixpev\Anagnosis\Targets\OcrTargetRegistry;
use Phoenixpev\Anagnosis\Targets\TargetPersister;
use Phoenixpev\Anagnosis\Targets\TargetValidator;
use Phoenixpev\Anagnosis\Testing\OcrFake;

final class TargetTestPartner extends Model
{
    protected $table = 'test_partners';

    protected $guarded = [];
}

final class TargetTestRecord extends Model
{
    protected $table = 'test_records';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'ocr_provenance' => 'array',
        ];
    }

    /**
     * @return BelongsTo<TargetTestPartner, $this>
     */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(TargetTestPartner::class, 'partner_id');
    }
}

final class TargetTestUser extends User
{
    protected $table = 'test_users';

    protected $guarded = [];
}

final class TargetTwoArgTestPolicy
{
    public function create(?Authenticatable $user): bool
    {
        return true;
    }

    public function viewAny(?Authenticatable $user): bool
    {
        return true;
    }

    public function update(Authenticatable $user, TargetTestRecord $record): bool
    {
        return true;
    }

    public function reviewRecord(Authenticatable $user, TargetTestRecord $record): bool
    {
        return true;
    }
}

final class OctaneRequestTerminatedStub
{
    public function __construct(public readonly ?object $sandbox = null) {}
}

final class OctaneTaskTerminatedStub
{
    public function __construct(public readonly ?object $sandbox = null) {}
}

beforeEach(function (): void {
    Schema::create('test_users', function (Blueprint $table): void {
        $table->id();
        $table->unsignedInteger('tenant_id');
        $table->string('name');
        $table->string('email')->unique();
        $table->timestamps();
    });

    Schema::create('test_partners', function (Blueprint $table): void {
        $table->id();
        $table->unsignedInteger('tenant_id');
        $table->string('name');
        $table->timestamps();
    });

    Schema::create('test_records', function (Blueprint $table): void {
        $table->id();
        $table->unsignedInteger('tenant_id')->default(1);
        $table->foreignId('partner_id')->nullable()->constrained('test_partners')->nullOnDelete();
        $table->string('reference_code')->unique();
        $table->date('issued_at')->nullable();
        $table->decimal('subtotal', 10, 2)->default(0);
        $table->decimal('total_amount', 10, 2)->default(0);
        $table->boolean('is_admin')->default(false);
        $table->json('ocr_provenance')->nullable();
        $table->timestamps();
    });

    $target = OcrTarget::make('test_record')
        ->label('Test Record')
        ->model(TargetTestRecord::class)
        ->summaryColumn('reference_code')
        ->provenanceColumn('ocr_provenance')
        ->fields([
            OcrField::make('reference_code')->type('string')->required(),
            OcrField::make('issued_at')->type('date')->nullable(),
            OcrField::make('subtotal')->type('money')->default('0.00'),
            OcrField::make('total_amount')->type('money')->default('0.00'),
        ])
        ->relations([
            OcrRelation::belongsTo('partner')
                ->model(TargetTestPartner::class)
                ->displayColumn('name')
                ->scopeQuery(static function (Builder $query, ?Authenticatable $user): void {
                    $tenantId = $user instanceof TargetTestUser ? (int) $user->tenant_id : -1;
                    $query->where('tenant_id', '=', $tenantId);
                })
                ->nullable(),
        ])
        ->validateAfter(static function (array $parsedData): array {
            $warnings = [];
            $subtotal = is_numeric($parsedData['subtotal'] ?? null) ? (float) $parsedData['subtotal'] : 0.0;
            $total = is_numeric($parsedData['total_amount'] ?? null) ? (float) $parsedData['total_amount'] : 0.0;

            if (abs($subtotal - $total) > 0.01) {
                $warnings['total_amount'][] = [
                    'code' => 'math_mismatch',
                    'message' => "Subtotal ({$subtotal}) does not match total ({$total}).",
                ];
            }

            return ['errors' => [], 'warnings' => $warnings];
        })
        ->duplicateCheck(['reference_code']);

    app(OcrTargetRegistry::class)->registerTarget($target);
});

it('strips unannounced keys and rejects cross-tenant BelongsTo IDs in search and Rule::exists()', function (): void {
    $userA = TargetTestUser::query()->create(['tenant_id' => 1, 'name' => 'Tenant A', 'email' => 'a@example.test']);
    $partnerA = TargetTestPartner::query()->create(['tenant_id' => 1, 'name' => 'Alpha Partner']);
    $partnerB = TargetTestPartner::query()->create(['tenant_id' => 2, 'name' => 'Beta Secret Partner']);

    // Search only returns Tenant A's partner.
    $this->actingAs($userA)
        ->getJson('/ocr/targets/test_record/relations/partner/search?q=Partner')
        ->assertOk()
        ->assertJsonCount(1, 'candidates')
        ->assertJsonPath('candidates.0.id', $partnerA->id);

    // Cross-tenant partner ID must be rejected with 422 on validate and commit.
    $this->actingAs($userA)
        ->postJson('/ocr/targets/test_record/validate', [
            'values' => [
                'reference_code' => 'REF-CROSS-1',
                'partner' => ['mode' => 'match', 'id' => $partnerB->id],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('valid', false)
        ->assertJsonStructure(['errors' => ['partner']]);

    $this->actingAs($userA)
        ->postJson('/ocr/targets/test_record/commit', [
            'values' => [
                'reference_code' => 'REF-CROSS-1',
                'partner' => ['mode' => 'match', 'id' => $partnerB->id],
                'is_admin' => true,
                'tenant_id' => 999,
            ],
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed');

    // Valid commit strips unannounced keys (is_admin, tenant_id).
    $commit = $this->actingAs($userA)
        ->postJson('/ocr/targets/test_record/commit', [
            'values' => [
                'reference_code' => 'REF-SAFE-1',
                'issued_at' => '24/12/2026',
                'subtotal' => '100.00',
                'total_amount' => '100.00',
                'partner' => ['mode' => 'match', 'id' => $partnerA->id],
                'is_admin' => true,
                'tenant_id' => 999,
            ],
        ])
        ->assertCreated();

    $record = TargetTestRecord::query()->find($commit->json('model_id'));
    expect($record)->not->toBeNull();
    expect((bool) $record?->is_admin)->toBeFalse();
    expect((int) $record?->tenant_id)->toBe(1);
    expect((int) $record?->partner_id)->toBe($partnerA->id);
});

it('handles 2-phase parse -> validate with Precognition headers and partial Precognition-Validate-Only', function (): void {
    $user = TargetTestUser::query()->create(['tenant_id' => 1, 'name' => 'Precog User', 'email' => 'p@example.test']);

    $this->actingAs($user)
        ->postJson('/ocr/targets/test_record/validate', [
            'values' => [
                'reference_code' => 'REF-PRECOG-1',
                'issued_at' => 'O1/12/2026',
                'subtotal' => '100.00',
                'total_amount' => '100.00',
            ],
        ], ['Precognition' => 'true'])
        ->assertStatus(422)
        ->assertHeader('Precognition', 'true')
        ->assertJsonPath('valid', false)
        ->assertJsonPath('parsed_values.issued_at.parsed_ok', false)
        ->assertJsonStructure(['errors' => ['issued_at']]);

    // Precognition-Validate-Only scopes validation to the requested field path.
    $this->actingAs($user)
        ->postJson('/ocr/targets/test_record/validate', [
            'values' => [
                'reference_code' => 'REF-PRECOG-1',
                'issued_at' => 'O1/12/2026',
                'subtotal' => '100.00',
                'total_amount' => '100.00',
            ],
        ], [
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'reference_code',
        ])
        ->assertOk()
        ->assertHeader('Precognition', 'true')
        ->assertHeader('Precognition-Success', 'true')
        ->assertJsonPath('valid', true)
        ->assertJsonPath('errors', []);
});

it('blocks unacknowledged soft warnings, returns 409 duplicate_conflict, persists provenance, and supports undo rollback', function (): void {
    $user = TargetTestUser::query()->create(['tenant_id' => 1, 'name' => 'Commit User', 'email' => 'c@example.test']);
    $otherUser = TargetTestUser::query()->create(['tenant_id' => 1, 'name' => 'Other User', 'email' => 'o@example.test']);

    $payload = [
        'scan_id' => 'scan-prov-1',
        'values' => [
            'reference_code' => 'REF-COMMIT-1',
            'issued_at' => '24/12/2026',
            'subtotal' => '100.00',
            'total_amount' => '125.00',
        ],
        'provenance' => [
            'reference_code' => [
                'page' => 1,
                'bbox' => ['x' => 0.1, 'y' => 0.1, 'w' => 0.2, 'h' => 0.03],
                'raw_text' => 'REF-COMMIT-1',
                'confidence' => 0.99,
                'source' => 'template',
                'template_version' => 1,
            ],
        ],
    ];

    // 1. Validate surfaces soft warning without hard errors.
    $this->actingAs($user)
        ->postJson('/ocr/targets/test_record/validate', $payload)
        ->assertOk()
        ->assertJsonPath('valid', true)
        ->assertJsonPath('requires_warning_acknowledgement', true)
        ->assertJsonPath('warnings.total_amount.0.code', 'math_mismatch');

    // 2. Commit without acknowledgement -> 422 warnings_unacknowledged.
    $this->actingAs($user)
        ->postJson('/ocr/targets/test_record/commit', $payload)
        ->assertStatus(422)
        ->assertJsonPath('code', 'warnings_unacknowledged');

    // 3. Commit with acknowledgement -> 201 + provenance JSON + undo_token.
    $commit = $this->actingAs($user)
        ->postJson('/ocr/targets/test_record/commit', [...$payload, 'acknowledge_warnings' => true])
        ->assertCreated()
        ->assertJsonPath('status', 'committed')
        ->assertJsonStructure(['model_id', 'undo_token', 'undo_expires_at', 'chain_of_custody_hash']);

    $modelId = (string) $commit->json('model_id');
    $undoToken = (string) $commit->json('undo_token');

    $saved = TargetTestRecord::query()->find($modelId);
    expect($saved?->ocr_provenance['fields']['reference_code']['raw_text'] ?? null)->toBe('REF-COMMIT-1');

    // 4. Duplicate commit -> 409 duplicate_conflict.
    $this->actingAs($user)
        ->postJson('/ocr/targets/test_record/commit', [...$payload, 'acknowledge_warnings' => true])
        ->assertStatus(409)
        ->assertJsonPath('code', 'duplicate_conflict')
        ->assertJsonPath('duplicate.model_id', $modelId);

    // 5. Update existing via duplicate_resolution -> returns diff.
    $updatePayload = [...$payload, 'acknowledge_warnings' => true, 'duplicate_resolution' => 'update_existing'];
    $updatePayload['values']['total_amount'] = '100.00';
    $updateResponse = $this->actingAs($user)
        ->postJson('/ocr/targets/test_record/commit', $updatePayload)
        ->assertCreated()
        ->assertJsonPath('diff.total_amount.after', '100.00');

    // Undo update restores previous total_amount.
    $updateUndoToken = (string) $updateResponse->json('undo_token');
    $this->actingAs($user)
        ->postJson("/ocr/commits/{$updateUndoToken}/undo")
        ->assertOk()
        ->assertJsonPath('undone', true);
    expect((string) TargetTestRecord::query()->find($modelId)?->total_amount)->toBe('125.00');

    // Explicit update route returns 200 OK with diff.
    $explicitUpdatePayload = [...$payload, 'acknowledge_warnings' => true];
    $explicitUpdatePayload['values']['total_amount'] = '100.00';
    $explicitUpdate = $this->actingAs($user)
        ->postJson("/ocr/targets/test_record/{$modelId}/commit", $explicitUpdatePayload)
        ->assertOk()
        ->assertJsonPath('diff.total_amount.before', '125.00')
        ->assertJsonPath('diff.total_amount.after', '100.00');
    $explicitUndoToken = (string) $explicitUpdate->json('undo_token');
    $this->actingAs($user)
        ->postJson("/ocr/commits/{$explicitUndoToken}/undo")
        ->assertOk()
        ->assertJsonPath('undone', true);
    expect((string) TargetTestRecord::query()->find($modelId)?->total_amount)->toBe('125.00');

    // 6. Cross-user undo token consumption is forbidden (403).
    $this->actingAs($otherUser)
        ->postJson("/ocr/commits/{$undoToken}/undo")
        ->assertForbidden()
        ->assertJsonPath('code', 'forbidden');

    // 7. Actor undo deletes newly created record; reusing token returns 404.
    $this->actingAs($user)
        ->postJson("/ocr/commits/{$undoToken}/undo")
        ->assertOk()
        ->assertJsonPath('undone', true);
    expect(TargetTestRecord::query()->find($modelId))->toBeNull();

    $this->actingAs($user)
        ->postJson("/ocr/commits/{$undoToken}/undo")
        ->assertNotFound()
        ->assertJsonPath('code', 'undo_token_expired');
});

it('keeps OcrManager, OcrAiManager, and BinaryLocator stateless across Octane flush cycles', function (): void {
    $ocrManager = app(OcrManager::class);
    $aiManager = app(OcrAiManager::class);
    $binaryLocator = app(BinaryLocator::class);

    $pendingA = $ocrManager->driver('fixture');
    $pendingB = $ocrManager->driver('fixture');
    expect($pendingA)->not->toBe($pendingB);

    OcrFake::fake();
    expect($ocrManager->isFaked())->toBeTrue();

    $ocrManager->flush();
    $aiManager->flush();
    $binaryLocator->flush();

    expect($ocrManager->isFaked())->toBeFalse();
    expect($ocrManager->resolveDriver('fixture')->name())->toBe('fixture');
});

it('preserves boot-time inline OcrTarget::make() definitions across OcrServiceProvider Octane flushes', function (): void {
    $requestEvent = 'Laravel\\Octane\\Events\\RequestTerminated';
    $taskEvent = 'Laravel\\Octane\\Events\\TaskTerminated';

    if (! class_exists($requestEvent)) {
        class_alias(OctaneRequestTerminatedStub::class, $requestEvent);
    }
    if (! class_exists($taskEvent)) {
        class_alias(OctaneTaskTerminatedStub::class, $taskEvent);
    }

    $inlineTarget = OcrTarget::make('boot_inline_persist')
        ->label('Boot Inline Persist')
        ->model(TargetTestRecord::class)
        ->fields([OcrField::make('reference_code')->type('string')]);

    $registry = app(OcrTargetRegistry::class);
    $registry->registerTarget($inlineTarget);

    $provider = app()->getProvider(OcrServiceProvider::class);
    expect($provider)->not->toBeNull();
    $registerListeners = new ReflectionMethod($provider, 'registerOctaneFlushListeners');
    $registerListeners->invoke($provider);

    $ocrManager = app(OcrManager::class);
    OcrFake::fake();
    expect($ocrManager->isFaked())->toBeTrue();

    // class_alias() instances report their original stub name via get_class(), so dispatch under the aliased Octane class name.
    app('events')->dispatch($requestEvent, [new $requestEvent(app())]);
    expect($ocrManager->isFaked())->toBeFalse();
    expect($registry->get('boot_inline_persist'))->toBe($inlineTarget);

    OcrFake::fake();
    expect($ocrManager->isFaked())->toBeTrue();

    app('events')->dispatch($taskEvent, [new $taskEvent(app())]);
    expect($ocrManager->isFaked())->toBeFalse();
    expect($registry->get('boot_inline_persist'))->toBe($inlineTarget);
});

it('returns a non-null undoToken when TargetPersister::commit() runs inside an outer DB::transaction()', function (): void {
    $user = TargetTestUser::query()->create([
        'tenant_id' => 1,
        'name' => 'Nested Tx User',
        'email' => 'nested-tx@example.test',
    ]);
    $target = app(OcrTargetRegistry::class)->getOrFail('test_record');
    $persister = app(TargetPersister::class);

    $commitResult = null;
    DB::transaction(static function () use ($persister, $target, $user, &$commitResult): void {
        $commitResult = $persister->commit(
            $target,
            [
                'reference_code' => 'REF-NESTED-TX-1',
                'subtotal' => '50.00',
                'total_amount' => '50.00',
            ],
            ['user' => $user],
        );
    });

    expect($commitResult)->toBeInstanceOf(TargetCommitResult::class);
    expect($commitResult?->status)->toBe(ExtractionStatus::Committed);
    expect($commitResult?->undoToken)->toBeString()->not->toBe('');
    expect($commitResult?->undoExpiresAt)->toBeString()->not->toBe('');

    $undone = $persister->rollbackUndoToken((string) $commitResult?->undoToken, $user);
    expect($undone)->toBeTrue();
    expect(TargetTestRecord::query()->where('reference_code', 'REF-NESTED-TX-1')->exists())->toBeFalse();
});

it('does not emit an "is required" error when a required BelongsToMany receives a valid ID alongside unmatched text', function (): void {
    $user = TargetTestUser::query()->create([
        'tenant_id' => 1,
        'name' => 'BTM User',
        'email' => 'btm@example.test',
    ]);
    $partner = TargetTestPartner::query()->create([
        'tenant_id' => 1,
        'name' => 'Matched Label',
    ]);

    $target = OcrTarget::make('required_btm_record')
        ->label('Required BTM Record')
        ->model(TargetTestRecord::class)
        ->fields([OcrField::make('reference_code')->type('string')->required()])
        ->relations([
            OcrRelation::belongsToMany('labels')
                ->model(TargetTestPartner::class)
                ->displayColumn('name')
                ->required(),
        ]);

    $validator = app(TargetValidator::class);
    $validation = $validator->validate(
        $target,
        [
            'reference_code' => 'REF-BTM-1',
            'labels' => [$partner->id, 'UnmatchedText'],
        ],
        user: $user,
    );

    expect($validation->resolvedRelations['labels']['selected_ids'] ?? [])->toBe([$partner->id]);
    foreach ($validation->errors['labels'] ?? [] as $message) {
        expect(stripos($message, 'is required'))->toBeFalse();
    }

    // Boundary: empty list on required BelongsToMany still reports a required error.
    $emptyValidation = $validator->validate(
        $target,
        [
            'reference_code' => 'REF-BTM-EMPTY',
            'labels' => [],
        ],
        user: $user,
    );
    expect($emptyValidation->valid)->toBeFalse();
    expect(implode(' ', $emptyValidation->errors['labels'] ?? []))->toContain('required');
});

it('handles authorize("") and string abilities targeting 2-arg policy methods without ArgumentCountError', function (): void {
    Gate::policy(TargetTestRecord::class, TargetTwoArgTestPolicy::class);

    $user = TargetTestUser::query()->create([
        'tenant_id' => 1,
        'name' => 'Policy User',
        'email' => 'policy@example.test',
    ]);
    $existingRecord = TargetTestRecord::query()->create([
        'tenant_id' => 1,
        'reference_code' => 'REF-POLICY-1',
    ]);

    $emptyAuthTarget = OcrTarget::make('empty_auth_record')
        ->label('Empty Auth Record')
        ->model(TargetTestRecord::class)
        ->authorize('')
        ->fields([OcrField::make('reference_code')->type('string')]);

    $twoArgAbilityTarget = OcrTarget::make('two_arg_ability_record')
        ->label('Two Arg Ability Record')
        ->model(TargetTestRecord::class)
        ->authorize('reviewRecord')
        ->fields([OcrField::make('reference_code')->type('string')]);

    $registry = app(OcrTargetRegistry::class);
    $registry->registerTarget($emptyAuthTarget);
    $registry->registerTarget($twoArgAbilityTarget);

    $schema = app(GetTargetSchemaAction::class)->execute('empty_auth_record', $user);
    expect($schema['can_create'])->toBeTrue();
    expect($schema['can_update'])->toBeFalse();

    $this->actingAs($user)
        ->getJson('/ocr/targets/empty_auth_record/schema')
        ->assertOk()
        ->assertJsonPath('can_create', true)
        ->assertJsonPath('can_update', false);

    expect($twoArgAbilityTarget->isAuthorized($user, null, 'update'))->toBeFalse();
    expect($twoArgAbilityTarget->isAuthorized($user, $existingRecord, 'update'))->toBeTrue();

    $this->actingAs($user)
        ->getJson('/ocr/targets/two_arg_ability_record/schema')
        ->assertForbidden()
        ->assertJsonPath('code', 'forbidden');
});

it('accepts empty values object under present rule while rejecting omitted values key', function (): void {
    $user = TargetTestUser::query()->create(['tenant_id' => 1, 'name' => 'Empty Values User', 'email' => 'empty@example.test']);

    $optionalTarget = OcrTarget::make('optional_record')
        ->label('Optional Record')
        ->model(TargetTestRecord::class)
        ->fields([
            OcrField::make('reference_code')->type('string')->default('REF-AUTO-EMPTY'),
            OcrField::make('issued_at')->type('date')->nullable(),
        ]);
    app(OcrTargetRegistry::class)->registerTarget($optionalTarget);

    // Omitting 'values' completely must fail the 'present' rule with 422.
    $this->actingAs($user)
        ->postJson('/ocr/targets/optional_record/validate', [])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['values']]);

    $this->actingAs($user)
        ->postJson('/ocr/targets/optional_record/commit', [])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['values']]);

    // Raw JSON {"values":{}} must pass 'present' validation on optional target.
    $this->actingAs($user)
        ->call(
            'POST',
            '/ocr/targets/optional_record/validate',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            '{"values":{}}',
        )
        ->assertOk()
        ->assertJsonPath('valid', true)
        ->assertJsonPath('errors', []);

    $this->actingAs($user)
        ->call(
            'POST',
            '/ocr/targets/optional_record/commit',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            '{"values":{}}',
        )
        ->assertCreated()
        ->assertJsonPath('status', 'committed');

    // On a target with a required field, {"values":{}} reaches Phase 2 field rules rather than failing 'values'.
    $this->actingAs($user)
        ->call(
            'POST',
            '/ocr/targets/test_record/validate',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            '{"values":{}}',
        )
        ->assertOk()
        ->assertJsonPath('valid', false)
        ->assertJsonStructure(['errors' => ['reference_code']]);
});

it('preserves omitted fields and foreign keys during update-mode partial commits and cross-field validation', function (): void {
    $user = TargetTestUser::query()->create(['tenant_id' => 1, 'name' => 'Partial Update User', 'email' => 'partial@example.test']);
    $partner = TargetTestPartner::query()->create(['tenant_id' => 1, 'name' => 'Preserved Partner']);

    $existing = TargetTestRecord::query()->create([
        'tenant_id' => 1,
        'partner_id' => $partner->id,
        'reference_code' => 'REF-PARTIAL-1',
        'issued_at' => '2026-12-01',
        'subtotal' => '100.00',
        'total_amount' => '100.00',
    ]);

    $partialTarget = OcrTarget::make('partial_record')
        ->label('Partial Record')
        ->model(TargetTestRecord::class)
        ->summaryColumn('reference_code')
        ->fields([
            OcrField::make('reference_code')->type('string')->nullable(),
            OcrField::make('issued_at')->type('date')->nullable(),
            OcrField::make('subtotal')->type('money')->nullable(),
            OcrField::make('total_amount')->type('money')->nullable(),
        ])
        ->relations([
            OcrRelation::belongsTo('partner')
                ->model(TargetTestPartner::class)
                ->displayColumn('name')
                ->nullable(),
        ])
        ->validateAfter(static function (array $data): array {
            $warnings = [];
            $subtotal = is_numeric($data['subtotal'] ?? null) ? (float) $data['subtotal'] : 0.0;
            $total = is_numeric($data['total_amount'] ?? null) ? (float) $data['total_amount'] : 0.0;

            if (abs($subtotal - $total) > 0.01) {
                $warnings['total_amount'][] = [
                    'code' => 'math_mismatch',
                    'message' => "Subtotal ({$subtotal}) does not match total ({$total}).",
                ];
            }

            return ['errors' => [], 'warnings' => $warnings];
        });
    app(OcrTargetRegistry::class)->registerTarget($partialTarget);

    // Updating total_amount to match existing omitted subtotal (100.00) must produce zero warnings.
    $this->actingAs($user)
        ->postJson("/ocr/targets/partial_record/{$existing->id}/commit", [
            'values' => ['total_amount' => '100.00'],
        ])
        ->assertOk()
        ->assertJsonPath('status', 'committed');

    // Updating total_amount to mismatch existing omitted subtotal (100.00) must surface math_mismatch warning.
    $this->actingAs($user)
        ->postJson("/ocr/targets/partial_record/{$existing->id}/commit", [
            'values' => ['total_amount' => '125.00'],
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', 'warnings_unacknowledged')
        ->assertJsonPath('warnings.total_amount.0.code', 'math_mismatch');

    // Committing partial update with acknowledgement updates ONLY total_amount and preserves all omitted keys.
    $commit = $this->actingAs($user)
        ->postJson("/ocr/targets/partial_record/{$existing->id}/commit", [
            'values' => ['total_amount' => '125.00'],
            'acknowledge_warnings' => true,
        ])
        ->assertOk()
        ->assertJsonPath('diff.total_amount.before', '100.00')
        ->assertJsonPath('diff.total_amount.after', '125.00');

    expect(array_keys($commit->json('diff')))->toBe(['total_amount']);

    $reloaded = TargetTestRecord::query()->find($existing->id);
    expect($reloaded?->reference_code)->toBe('REF-PARTIAL-1');
    expect($reloaded?->issued_at)->toBe('2026-12-01');
    expect((string) $reloaded?->subtotal)->toBe('100.00');
    expect((string) $reloaded?->total_amount)->toBe('125.00');
    expect((int) $reloaded?->partner_id)->toBe($partner->id);
});

it('runs Phase 2 Laravel validation rules on BelongsTo and BelongsToMany allowCreate payloads', function (): void {
    $user = TargetTestUser::query()->create(['tenant_id' => 1, 'name' => 'AllowCreate User', 'email' => 'create@example.test']);

    $allowCreateTarget = OcrTarget::make('allow_create_record')
        ->label('AllowCreate Record')
        ->model(TargetTestRecord::class)
        ->fields([
            OcrField::make('reference_code')->type('string')->required(),
        ])
        ->relations([
            OcrRelation::belongsTo('category')
                ->model(TargetTestPartner::class)
                ->displayColumn('name')
                ->allowCreate()
                ->fields([
                    OcrField::make('name')->type('string')->required(),
                    OcrField::make('code')->type('string')->rules(['alpha_dash', 'min:3']),
                ]),
            OcrRelation::belongsToMany('labels')
                ->model(TargetTestPartner::class)
                ->displayColumn('name')
                ->allowCreate()
                ->fields([
                    OcrField::make('name')->type('string')->required(),
                    OcrField::make('code')->type('string')->rules(['min:3']),
                ]),
        ]);
    app(OcrTargetRegistry::class)->registerTarget($allowCreateTarget);

    // Invalid nested create payloads must fail Phase 2 validation rules.
    $this->actingAs($user)
        ->postJson('/ocr/targets/allow_create_record/validate', [
            'values' => [
                'reference_code' => 'REF-CREATE-1',
                'category' => [
                    'mode' => 'create',
                    'attributes' => [
                        'name' => 'New Category',
                        'code' => 'x!',
                    ],
                ],
                'labels' => [
                    [
                        'mode' => 'create',
                        'attributes' => [
                            'name' => 'New Label',
                            'code' => 'ab',
                        ],
                    ],
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('valid', false)
        ->assertJsonStructure([
            'errors' => [
                'category.create.code',
                'labels.create.0.code',
            ],
        ]);

    // Valid nested create payloads must pass Phase 2 validation rules cleanly.
    $this->actingAs($user)
        ->postJson('/ocr/targets/allow_create_record/validate', [
            'values' => [
                'reference_code' => 'REF-CREATE-2',
                'category' => [
                    'mode' => 'create',
                    'attributes' => [
                        'name' => 'Valid Category',
                        'code' => 'cat_01',
                    ],
                ],
                'labels' => [
                    [
                        'mode' => 'create',
                        'attributes' => [
                            'name' => 'Valid Label',
                            'code' => 'lbl_01',
                        ],
                    ],
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('valid', true)
        ->assertJsonPath('errors', []);
});
