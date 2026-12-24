<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

/**
 * @api
 */
final readonly class AiProviderLimits
{
    public function __construct(
        public int $maxContextTokens,
        public int $maxOutputTokens,
        public int $maxImagesPerRequest = 0,
        public ?int $maxImageBytes = null,
        public ?float $inputCostPerMillionUsd = null,
        public ?float $outputCostPerMillionUsd = null,
    ) {}

    /**
     * @return array{
     *     max_context_tokens: int,
     *     max_output_tokens: int,
     *     max_images_per_request: int,
     *     max_image_bytes: ?int,
     *     input_cost_per_million_usd: ?float,
     *     output_cost_per_million_usd: ?float
     * }
     */
    public function toArray(): array
    {
        return [
            'max_context_tokens' => $this->maxContextTokens,
            'max_output_tokens' => $this->maxOutputTokens,
            'max_images_per_request' => $this->maxImagesPerRequest,
            'max_image_bytes' => $this->maxImageBytes,
            'input_cost_per_million_usd' => $this->inputCostPerMillionUsd,
            'output_cost_per_million_usd' => $this->outputCostPerMillionUsd,
        ];
    }
}
