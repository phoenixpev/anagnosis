<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

/**
 * Result returned by a deterministic v2.0 EnrichmentResolver hook.
 *
 * @api
 */
final readonly class EnrichmentResult
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $key,
        public bool $found,
        public mixed $value = null,
        public array $metadata = [],
        public ?string $source = null,
    ) {}

    /**
     * @return array{key: string, found: bool, value: mixed, metadata: array<string, mixed>, source: ?string}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'found' => $this->found,
            'value' => $this->value,
            'metadata' => $this->metadata,
            'source' => $this->source,
        ];
    }
}
