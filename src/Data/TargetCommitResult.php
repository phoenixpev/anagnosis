<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

use Phoenixpev\Anagnosis\Enums\ExtractionStatus;

/**
 * Outcome of a transactional OcrTarget commit.
 *
 * @api
 */
final readonly class TargetCommitResult
{
    /**
     * @param  array<string, array{before: mixed, after: mixed}>|null  $diff
     */
    public function __construct(
        public ExtractionStatus $status,
        public string $modelType,
        public string $modelId,
        public ?string $modelSummary = null,
        public ?array $diff = null,
        public ?string $undoToken = null,
        public ?string $undoExpiresAt = null,
        public ?string $extractionId = null,
        public ?string $chainOfCustodyHash = null,
    ) {}

    /**
     * @return array{
     *     status: string,
     *     model_type: string,
     *     model_id: string,
     *     model_summary: ?string,
     *     diff: array<string, array{before: mixed, after: mixed}>|null,
     *     undo_token: ?string,
     *     undo_expires_at: ?string,
     *     extraction_id: ?string,
     *     chain_of_custody_hash: ?string
     * }
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'model_type' => $this->modelType,
            'model_id' => $this->modelId,
            'model_summary' => $this->modelSummary,
            'diff' => $this->diff,
            'undo_token' => $this->undoToken,
            'undo_expires_at' => $this->undoExpiresAt,
            'extraction_id' => $this->extractionId,
            'chain_of_custody_hash' => $this->chainOfCustodyHash,
        ];
    }
}
