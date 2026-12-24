<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Schema;
use Phoenixpev\Anagnosis\Ai\OcrAiManager;
use Phoenixpev\Anagnosis\OcrManager;
use Phoenixpev\Anagnosis\Storage\BinaryLocator;
use Phoenixpev\Anagnosis\Targets\OcrField;
use Phoenixpev\Anagnosis\Targets\OcrRelation;
use Phoenixpev\Anagnosis\Targets\OcrTarget;
use Phoenixpev\Anagnosis\Targets\OcrTargetRegistry;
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
