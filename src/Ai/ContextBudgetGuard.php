<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai;

use Illuminate\Support\Facades\Facade;
use Phoenixpev\Anagnosis\Data\AiProviderLimits;
use Phoenixpev\Anagnosis\Data\AiRequest;
use Phoenixpev\Anagnosis\Exceptions\AiContextBudgetExceededException;

/**
 * Deterministic token, image-pixel, and cost budget estimator for AI requests.
 *
 * Performs local-only calculations and rejects oversized requests with HTTP 422
 * before any outbound provider call is initiated.
 *
 * @api
 */
final class ContextBudgetGuard
{
    public const int BYTES_PER_TOKEN = 4;

    public const int TOKENS_PER_IMAGE_DEFAULT = 765;

    private const int IMAGE_BASE_TOKENS = 85;

    private const int IMAGE_TILE_TOKENS = 170;

    private const int IMAGE_TILE_SIZE_PX = 512;

    /**
     * Fallback USD pricing per 1M tokens when provider config omits explicit rates.
     *
     * @var array<string, array{input: float, output: float}>
     */
    private const array DEFAULT_COST_PER_MILLION_USD = [
        'openai' => ['input' => 0.40, 'output' => 1.60],
        'anthropic' => ['input' => 3.00, 'output' => 15.00],
        'gemini' => ['input' => 0.30, 'output' => 2.50],
        'ollama' => ['input' => 0.0, 'output' => 0.0],
        'browser' => ['input' => 0.0, 'output' => 0.0],
        'fake' => ['input' => 0.0, 'output' => 0.0],
    ];

    /**
     * Deterministically estimate input tokens for text plus optional attached images.
     */
    public function estimateTokens(
        string $text,
        int $imageCount = 0,
        ?int $imageWidthPx = null,
        ?int $imageHeightPx = null,
    ): int {
        $textTokens = $text === '' ? 0 : (int) ceil(strlen($text) / self::BYTES_PER_TOKEN);
        $safeImageCount = max(0, $imageCount);

        if ($safeImageCount === 0) {
            return $textTokens;
        }

        $perImageTokens = $imageWidthPx !== null && $imageHeightPx !== null && $imageWidthPx > 0 && $imageHeightPx > 0
            ? $this->estimateImageTokensFromDimensions($imageWidthPx, $imageHeightPx)
            : self::TOKENS_PER_IMAGE_DEFAULT;

        return $textTokens + ($safeImageCount * $perImageTokens);
    }

    /**
     * Estimate vision tokens for a single image using 512x512 tiling rules.
     */
    public function estimateImageTokensFromDimensions(int $widthPx, int $heightPx): int
    {
        if ($widthPx <= 0 || $heightPx <= 0) {
            return self::TOKENS_PER_IMAGE_DEFAULT;
        }

        $width = (float) $widthPx;
        $height = (float) $heightPx;

        // Fit within a 2048x2048 bounding box before scaling shortest edge to 768px.
        $maxEdge = max($width, $height);
        if ($maxEdge > 2048.0) {
            $scale = 2048.0 / $maxEdge;
            $width *= $scale;
            $height *= $scale;
        }

        $minEdge = min($width, $height);
        if ($minEdge > 768.0) {
            $scale = 768.0 / $minEdge;
            $width *= $scale;
            $height *= $scale;
        }

        $tilesX = max(1, (int) ceil($width / self::IMAGE_TILE_SIZE_PX));
        $tilesY = max(1, (int) ceil($height / self::IMAGE_TILE_SIZE_PX));

        return self::IMAGE_BASE_TOKENS + (self::IMAGE_TILE_TOKENS * $tilesX * $tilesY);
    }

    /**
     * Estimate USD cost for input and output tokens for the given provider key.
     */
    public function estimateCostUsd(string $providerKey, int $inputTokens, int $outputTokens = 0): float
    {
        $rates = $this->resolveRates($providerKey);
        $safeInput = max(0, $inputTokens);
        $safeOutput = max(0, $outputTokens);

        $cost = (($safeInput * $rates['input']) + ($safeOutput * $rates['output'])) / 1_000_000;

        return round($cost, 6);
    }

    /**
     * Assert that an `AiRequest` fits within the provider's context token and image limits.
     *
     * @return array{
     *     estimated_input_tokens: int,
     *     estimated_text_tokens: int,
     *     estimated_image_tokens: int,
     *     image_count: int,
     *     max_context_tokens: int,
     *     max_images_per_request: int,
     *     estimated_output_tokens: int,
     *     estimated_cost_usd: ?float
     * }
     *
     * @throws AiContextBudgetExceededException
     */
    public function assertWithinBudget(
        AiRequest $request,
        AiProviderLimits $limits,
        ?string $providerKey = null,
    ): array {
        $textBytes = strlen($request->prompt)
            + strlen($request->systemPrompt ?? '')
            + strlen($request->documentText ?? '');

        $textTokens = $textBytes === 0 ? 0 : (int) ceil($textBytes / self::BYTES_PER_TOKEN);
        $imageCount = count($request->imagePaths);
        $imageTokens = $this->estimateAttachedImageTokens($request->imagePaths);
        $estimatedInputTokens = $textTokens + $imageTokens;

        if ($imageCount > $limits->maxImagesPerRequest) {
            throw new AiContextBudgetExceededException(
                estimatedTokens: $estimatedInputTokens,
                maxContextTokens: $limits->maxContextTokens,
                message: "The request attaches {$imageCount} image(s), exceeding the provider limit of {$limits->maxImagesPerRequest}.",
                context: [
                    'reason' => 'image_count_exceeded',
                    'image_count' => $imageCount,
                    'max_images_per_request' => $limits->maxImagesPerRequest,
                ],
            );
        }

        if ($estimatedInputTokens > $limits->maxContextTokens) {
            throw new AiContextBudgetExceededException(
                estimatedTokens: $estimatedInputTokens,
                maxContextTokens: $limits->maxContextTokens,
                context: [
                    'reason' => 'context_tokens_exceeded',
                    'estimated_text_tokens' => $textTokens,
                    'estimated_image_tokens' => $imageTokens,
                    'image_count' => $imageCount,
                ],
            );
        }

        $estimatedOutputTokens = $request->maxOutputTokens !== null
            ? max(0, min($request->maxOutputTokens, $limits->maxOutputTokens))
            : $limits->maxOutputTokens;

        $estimatedCostUsd = $this->computeBudgetCost(
            providerKey: $providerKey,
            limits: $limits,
            inputTokens: $estimatedInputTokens,
            outputTokens: $estimatedOutputTokens,
        );

        return [
            'estimated_input_tokens' => $estimatedInputTokens,
            'estimated_text_tokens' => $textTokens,
            'estimated_image_tokens' => $imageTokens,
            'image_count' => $imageCount,
            'max_context_tokens' => $limits->maxContextTokens,
            'max_images_per_request' => $limits->maxImagesPerRequest,
            'estimated_output_tokens' => $estimatedOutputTokens,
            'estimated_cost_usd' => $estimatedCostUsd,
        ];
    }

    /**
     * @param  list<string>  $imagePaths
     */
    private function estimateAttachedImageTokens(array $imagePaths): int
    {
        $total = 0;

        foreach ($imagePaths as $path) {
            // Never inspect stream wrappers or remote URIs (local header reads only).
            if ($path === '' || str_contains($path, '://') || ! is_file($path) || ! is_readable($path)) {
                $total += self::TOKENS_PER_IMAGE_DEFAULT;

                continue;
            }

            $dimensions = @getimagesize($path);
            if (is_array($dimensions) && isset($dimensions[0], $dimensions[1]) && $dimensions[0] > 0 && $dimensions[1] > 0) {
                $total += $this->estimateImageTokensFromDimensions($dimensions[0], $dimensions[1]);
            } else {
                $total += self::TOKENS_PER_IMAGE_DEFAULT;
            }
        }

        return $total;
    }

    private function computeBudgetCost(
        ?string $providerKey,
        AiProviderLimits $limits,
        int $inputTokens,
        int $outputTokens,
    ): ?float {
        if ($limits->inputCostPerMillionUsd !== null || $limits->outputCostPerMillionUsd !== null) {
            $inputRate = max(0.0, $limits->inputCostPerMillionUsd ?? 0.0);
            $outputRate = max(0.0, $limits->outputCostPerMillionUsd ?? 0.0);

            return round((($inputTokens * $inputRate) + ($outputTokens * $outputRate)) / 1_000_000, 6);
        }

        if ($providerKey !== null && trim($providerKey) !== '') {
            return $this->estimateCostUsd(trim($providerKey), $inputTokens, $outputTokens);
        }

        return null;
    }

    /**
     * @return array{input: float, output: float}
     */
    private function resolveRates(string $providerKey): array
    {
        $normalizedKey = trim($providerKey);
        $fallback = self::DEFAULT_COST_PER_MILLION_USD[$normalizedKey] ?? ['input' => 0.0, 'output' => 0.0];

        if (Facade::getFacadeApplication() === null || $normalizedKey === '') {
            return $fallback;
        }

        try {
            $rawInput = config("ocr.ai.providers.{$normalizedKey}.input_cost_per_million_usd");
            $rawOutput = config("ocr.ai.providers.{$normalizedKey}.output_cost_per_million_usd");
        } catch (\Throwable) {
            return $fallback;
        }

        $inputRate = is_int($rawInput) || is_float($rawInput) || (is_string($rawInput) && is_numeric($rawInput))
            ? max(0.0, (float) $rawInput)
            : $fallback['input'];
        $outputRate = is_int($rawOutput) || is_float($rawOutput) || (is_string($rawOutput) && is_numeric($rawOutput))
            ? max(0.0, (float) $rawOutput)
            : $fallback['output'];

        return [
            'input' => $inputRate,
            'output' => $outputRate,
        ];
    }
}
