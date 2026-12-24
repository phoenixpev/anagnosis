<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

/**
 * @api
 */
final readonly class AiResponse
{
    /**
     * @param  array<string, mixed>|null  $structuredData
     * @param  array<string, mixed>       $metadata
     */
    public function __construct(
        public string $content,
        public ?array $structuredData = null,
        public string $provider = '',
        public string $model = '',
        public ?int $inputTokens = null,
        public ?int $outputTokens = null,
        public ?string $finishReason = null,
        public array $metadata = [],
    ) {}

    /**
     * @return array{
     *     content: string,
     *     structured_data: array<string, mixed>|null,
     *     provider: string,
     *     model: string,
     *     input_tokens: ?int,
     *     output_tokens: ?int,
     *     finish_reason: ?string,
     *     metadata: array<string, mixed>
     * }
     */
    public function toArray(): array
    {
        return [
            'content' => $this->content,
            'structured_data' => $this->structuredData,
            'provider' => $this->provider,
            'model' => $this->model,
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'finish_reason' => $this->finishReason,
            'metadata' => $this->metadata,
        ];
    }
}
