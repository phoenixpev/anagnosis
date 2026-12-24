<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Phoenixpev\Anagnosis\Enums\AuditAction;
use Phoenixpev\Anagnosis\Enums\DataLocality;

/**
 * Append-only compliance and AI consent audit log model (Tier 4).
 *
 * Direct updates and deletes throw \LogicException; explicit GDPR erasure
 * helpers are provided for authorized data-subject requests.
 *
 * @property string $id
 * @property int|string|null $user_id
 * @property string|null $owner_type
 * @property int|string|null $owner_id
 * @property AuditAction $action
 * @property string|null $driver
 * @property string|null $ai_provider
 * @property DataLocality $data_locality
 * @property CarbonImmutable|null $consent_accepted_at
 * @property string|null $consent_policy_hash
 * @property string|null $file_hash
 * @property string|null $payload_scope
 * @property int|null $estimated_tokens
 * @property string|null $ip_hash
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable|null $created_at
 *
 * @api
 */
class OcrAuditLog extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'ocr_audit_logs';

    private bool $allowGdprMutation = false;

    /** @var list<string> */
    protected $fillable = [
        'id',
        'user_id',
        'owner_type',
        'owner_id',
        'action',
        'driver',
        'ai_provider',
        'data_locality',
        'consent_accepted_at',
        'consent_policy_hash',
        'file_hash',
        'payload_scope',
        'estimated_tokens',
        'ip_hash',
        'metadata',
        'created_at',
    ];

    public function getConnectionName(): ?string
    {
        $connection = config('ocr.database.connection');

        return is_string($connection) && $connection !== '' ? $connection : parent::getConnectionName();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'action' => AuditAction::class,
            'data_locality' => DataLocality::class,
            'consent_accepted_at' => 'immutable_datetime',
            'estimated_tokens' => 'integer',
            'metadata' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (self $model): void {
            if (! $model->allowGdprMutation) {
                throw new \LogicException('OcrAuditLog records are append-only and cannot be updated.');
            }
        });

        static::deleting(static function (self $model): void {
            if (! $model->allowGdprMutation) {
                throw new \LogicException('OcrAuditLog records are append-only and cannot be deleted.');
            }
        });
    }

    /**
     * Explicitly unlink subject identifiers during an authorized GDPR erasure workflow.
     */
    public function anonymizeForGdpr(): bool
    {
        $metadata = is_array($this->metadata) ? $this->metadata : [];
        $metadata['gdpr_anonymized'] = true;

        $this->user_id = null;
        $this->owner_type = null;
        $this->owner_id = null;
        $this->ip_hash = null;
        $this->metadata = $metadata;

        $this->allowGdprMutation = true;

        try {
            return $this->save();
        } finally {
            $this->allowGdprMutation = false;
        }
    }

    /**
     * Explicitly delete this audit log entry during an authorized GDPR erasure workflow.
     */
    public function forceDeleteForGdpr(): ?bool
    {
        $this->allowGdprMutation = true;

        try {
            return $this->delete();
        } finally {
            $this->allowGdprMutation = false;
        }
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }
}
