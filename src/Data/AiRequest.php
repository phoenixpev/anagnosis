<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

use Phoenixpev\Anagnosis\Enums\ContextScope;

/**
 * Immutable sanitized request passed to an AiProvider.
 *
 * @api
 */
final readonly class AiRequest
{
    /**
     * @param  list<string>               $imagePaths
     * @param  array<string, mixed>|null  $responseSchema
     * @param  list<string>               $strippedSensitiveFields
     * @param  array<string, mixed>       $metadata
     */
    public function __construct(
        public string $prompt,
        public ?string $systemPrompt = null,
        public ?string $actionKey = null,
        public ContextScope $scope = ContextScope::TextOnly,
        public ?string $documentText = null,
        public array $imagePaths = [],
        public ?array $responseSchema = null,
        public ?float $temperature = null,
        public ?int $maxOutputTokens = null,
        public bool $stream = false,
        public array $strippedSensitiveFields = [],
        public int $pseudonymizedCount = 0,
        public array $metadata = [],
    ) {}

    public function estimateInputTokens(): int
    {
        $textBytes = strlen($this->prompt)
            + strlen($this->systemPrompt ?? '')
            + strlen($this->documentText ?? '');

        $textTokens = (int) ceil($textBytes / 4);
        $imageTokens = count($this->imagePaths) * 765;

        return $textTokens + $imageTokens;
    }
}
