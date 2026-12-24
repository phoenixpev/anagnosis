<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

/**
 * Result of Phase 1 typed parsing for an OcrTarget field.
 *
 * @api
 */
final readonly class ParsedFieldValue
{
    /**
     * @param  list<array{code: string, message: string}>  $warnings
     * @param  array<string, mixed>                        $metadata
     */
    public function __construct(
        public mixed $raw,
        public mixed $normalized,
        public bool $parsedOk,
        public ?string $error = null,
        public array $warnings = [],
        public array $metadata = [],
    ) {}

    /**
     * @param  list<array{code: string, message: string}>  $warnings
     * @param  array<string, mixed>                        $metadata
     */
    public static function ok(mixed $raw, mixed $normalized, array $warnings = [], array $metadata = []): self
    {
        return new self(
            raw: $raw,
            normalized: $normalized,
            parsedOk: true,
            error: null,
            warnings: $warnings,
            metadata: $metadata,
        );
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public static function fail(mixed $raw, string $error, array $metadata = []): self
    {
        return new self(
            raw: $raw,
            normalized: null,
            parsedOk: false,
            error: $error,
            warnings: [],
            metadata: $metadata,
        );
    }

    /**
     * @return array{raw: mixed, normalized: mixed, parsed_ok: bool, error?: string}
     */
    public function toArray(): array
    {
        $payload = [
            'raw' => $this->raw,
            'normalized' => $this->normalized,
            'parsed_ok' => $this->parsedOk,
        ];

        if ($this->error !== null) {
            $payload['error'] = $this->error;
        }

        return $payload;
    }
}
