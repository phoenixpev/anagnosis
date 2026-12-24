<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets;

use Phoenixpev\Anagnosis\Enums\ExtractionStatus;

/**
 * Deterministic or CSPRNG quality-assurance sampler for routing a configurable
 * proportion of committed extractions to `ExtractionStatus::PendingApproval`.
 *
 * @api
 */
final class QaSampler
{
    private const float UINT32_MODULUS = 4294967296.0;

    private const int RANDOM_SCALE = 1000000;

    public function shouldSample(?float $rate = null, ?string $seed = null): bool
    {
        $effectiveRate = $this->clampRate($rate ?? $this->configuredRate());

        if ($effectiveRate <= 0.0) {
            return false;
        }

        if ($effectiveRate >= 1.0) {
            return true;
        }

        if ($seed !== null && $seed !== '') {
            $digest = hash('sha256', $seed);
            $bucket = (float) hexdec(substr($digest, 0, 8)) / self::UINT32_MODULUS;

            return $bucket < $effectiveRate;
        }

        $sample = (float) random_int(0, self::RANDOM_SCALE - 1) / (float) self::RANDOM_SCALE;

        return $sample < $effectiveRate;
    }

    public function configuredRate(): float
    {
        if (! function_exists('app') || ! app()->bound('config')) {
            return 0.0;
        }

        $raw = config('ocr.targets.qa_sampling_rate', 0.0);
        if (! is_int($raw) && ! is_float($raw) && ! (is_string($raw) && is_numeric($raw))) {
            return 0.0;
        }

        return $this->clampRate((float) $raw);
    }

    public function resolveExtractionStatus(
        ExtractionStatus $defaultStatus = ExtractionStatus::Committed,
        ?float $rate = null,
        ?string $seed = null,
    ): ExtractionStatus {
        return $this->shouldSample($rate, $seed)
            ? ExtractionStatus::PendingApproval
            : $defaultStatus;
    }

    private function clampRate(float $rate): float
    {
        if (! is_finite($rate) || $rate <= 0.0) {
            return 0.0;
        }

        if ($rate >= 1.0) {
            return 1.0;
        }

        return $rate;
    }
}
