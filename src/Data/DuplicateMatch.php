<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

/**
 * @api
 */
final readonly class DuplicateMatch
{
    public function __construct(
        public ?string $documentId,
        public string $fileHash,
        public ?string $scanId = null,
        public float $similarity = 1.0,
        public string $reason = 'file_hash',
    ) {}

    /**
     * @return array{document_id: ?string, scan_id: ?string, file_hash: string, similarity: float, reason: string}
     */
    public function toArray(): array
    {
        return [
            'document_id' => $this->documentId,
            'scan_id' => $this->scanId,
            'file_hash' => $this->fileHash,
            'similarity' => $this->similarity,
            'reason' => $this->reason,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $similarityRaw = $data['similarity'] ?? 1.0;

        return new self(
            documentId: is_string($data['document_id'] ?? null) ? $data['document_id'] : null,
            fileHash: is_string($data['file_hash'] ?? null) ? $data['file_hash'] : '',
            scanId: is_string($data['scan_id'] ?? null) ? $data['scan_id'] : null,
            similarity: is_int($similarityRaw) || is_float($similarityRaw) || is_numeric($similarityRaw) ? (float) $similarityRaw : 1.0,
            reason: is_string($data['reason'] ?? null) ? $data['reason'] : 'file_hash',
        );
    }
}
