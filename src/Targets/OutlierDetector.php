<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets;

/**
 * Statistical IQR, z-score, and median-ratio outlier detector comparing a numeric
 * value against historical peer values. Always returns soft warning arrays and
 * never throws or produces hard validation errors.
 *
 * @api
 */
final class OutlierDetector
{
    public function __construct(
        private readonly float $iqrMultiplier = 1.5,
        private readonly float $zScoreThreshold = 3.0,
        private readonly float $maxRatio = 3.0,
        private readonly int $minSamples = 4,
    ) {}

    /**
     * Evaluate a numeric value using the requested method (`iqr`, `z_score`, or `ratio`)
     * and return a soft warning array when anomalous, or `null` otherwise.
     *
     * @param  list<int|float|string|null>  $peers
     * @param  'iqr'|'z_score'|'ratio'  $method
     * @return array{code: string, message: string, method: 'iqr'|'z_score'|'ratio', value: float, peer_count: int, metrics: array<string, float>}|null
     */
    public function detect(
        int|float|string $value,
        array $peers,
        string $method = 'iqr',
        ?string $fieldLabel = null,
    ): ?array {
        $numericValue = $this->toFiniteFloat($value);
        if ($numericValue === null) {
            return null;
        }

        $cleanPeers = $this->filterPeers($peers);

        return match ($method) {
            'z_score' => $this->checkZScore($numericValue, $cleanPeers, $fieldLabel),
            'ratio' => $this->checkRatio($numericValue, $cleanPeers, $fieldLabel),
            default => $this->checkIqr($numericValue, $cleanPeers, $fieldLabel),
        };
    }

    /**
     * Evaluate all configured methods and return any soft warnings triggered.
     *
     * @param  list<int|float|string|null>  $peers
     * @param  list<'iqr'|'z_score'|'ratio'>  $methods
     * @return list<array{code: string, message: string, method: 'iqr'|'z_score'|'ratio', value: float, peer_count: int, metrics: array<string, float>}>
     */
    public function detectAll(
        int|float|string $value,
        array $peers,
        array $methods = ['iqr', 'z_score', 'ratio'],
        ?string $fieldLabel = null,
    ): array {
        $warnings = [];

        foreach ($methods as $method) {
            $warning = $this->detect($value, $peers, $method, $fieldLabel);
            if ($warning !== null) {
                $warnings[] = $warning;
            }
        }

        return $warnings;
    }

    /**
     * @param  list<float>  $peers
     * @return array{code: string, message: string, method: 'iqr', value: float, peer_count: int, metrics: array<string, float>}|null
     */
    private function checkIqr(float $value, array $peers, ?string $fieldLabel): ?array
    {
        $count = count($peers);
        if ($count < max(4, $this->minSamples)) {
            return null;
        }

        sort($peers, SORT_NUMERIC);
        $q1 = $this->percentile($peers, 0.25);
        $q3 = $this->percentile($peers, 0.75);
        $iqr = $q3 - $q1;

        if ($iqr <= 0.0) {
            if (abs($value - $q1) <= 1e-9) {
                return null;
            }

            $label = $fieldLabel ?? 'value';

            return [
                'code' => 'outlier_iqr',
                'message' => "The {$label} ({$this->formatNum($value)}) deviates from constant historical peers ({$this->formatNum($q1)}).",
                'method' => 'iqr',
                'value' => $value,
                'peer_count' => $count,
                'metrics' => [
                    'q1' => round($q1, 4),
                    'q3' => round($q3, 4),
                    'iqr' => 0.0,
                    'lower_fence' => round($q1, 4),
                    'upper_fence' => round($q3, 4),
                ],
            ];
        }

        $multiplier = max(0.0, $this->iqrMultiplier);
        $lowerFence = $q1 - ($multiplier * $iqr);
        $upperFence = $q3 + ($multiplier * $iqr);

        if ($value >= $lowerFence && $value <= $upperFence) {
            return null;
        }

        $label = $fieldLabel ?? 'value';

        return [
            'code' => 'outlier_iqr',
            'message' => "The {$label} ({$this->formatNum($value)}) falls outside the expected IQR range [{$this->formatNum($lowerFence)}, {$this->formatNum($upperFence)}].",
            'method' => 'iqr',
            'value' => $value,
            'peer_count' => $count,
            'metrics' => [
                'q1' => round($q1, 4),
                'q3' => round($q3, 4),
                'iqr' => round($iqr, 4),
                'lower_fence' => round($lowerFence, 4),
                'upper_fence' => round($upperFence, 4),
            ],
        ];
    }

    /**
     * @param  list<float>  $peers
     * @return array{code: string, message: string, method: 'z_score', value: float, peer_count: int, metrics: array<string, float>}|null
     */
    private function checkZScore(float $value, array $peers, ?string $fieldLabel): ?array
    {
        $count = count($peers);
        if ($count < max(2, $this->minSamples)) {
            return null;
        }

        $mean = array_sum($peers) / $count;
        $varianceSum = 0.0;

        foreach ($peers as $peer) {
            $diff = $peer - $mean;
            $varianceSum += $diff * $diff;
        }

        $stdDev = sqrt($varianceSum / ($count - 1));
        if ($stdDev <= 1e-12) {
            return null;
        }

        $zScore = ($value - $mean) / $stdDev;
        if (abs($zScore) <= max(0.0, $this->zScoreThreshold)) {
            return null;
        }

        $label = $fieldLabel ?? 'value';

        return [
            'code' => 'outlier_z_score',
            'message' => "The {$label} ({$this->formatNum($value)}) has a z-score of {$this->formatNum($zScore)} against historical mean {$this->formatNum($mean)}.",
            'method' => 'z_score',
            'value' => $value,
            'peer_count' => $count,
            'metrics' => [
                'mean' => round($mean, 4),
                'std_dev' => round($stdDev, 4),
                'z_score' => round($zScore, 4),
                'threshold' => round($this->zScoreThreshold, 4),
            ],
        ];
    }

    /**
     * @param  list<float>  $peers
     * @return array{code: string, message: string, method: 'ratio', value: float, peer_count: int, metrics: array<string, float>}|null
     */
    private function checkRatio(float $value, array $peers, ?string $fieldLabel): ?array
    {
        $count = count($peers);
        if ($count < 3) {
            return null;
        }

        sort($peers, SORT_NUMERIC);
        $median = $this->percentile($peers, 0.5);

        if (abs($median) <= 1e-12) {
            return null;
        }

        $ratio = $value / $median;
        $maxRatio = max(1.0, $this->maxRatio);
        $signFlip = ($value * $median) < 0.0;
        $tooHigh = abs($ratio) > $maxRatio;
        $tooLow = ! $signFlip && abs($ratio) < (1.0 / $maxRatio);

        if (! $signFlip && ! $tooHigh && ! $tooLow) {
            return null;
        }

        $label = $fieldLabel ?? 'value';

        return [
            'code' => 'outlier_ratio',
            'message' => "The {$label} ({$this->formatNum($value)}) is {$this->formatNum($ratio)}x the historical median ({$this->formatNum($median)}).",
            'method' => 'ratio',
            'value' => $value,
            'peer_count' => $count,
            'metrics' => [
                'median' => round($median, 4),
                'ratio' => round($ratio, 4),
                'max_ratio' => round($maxRatio, 4),
            ],
        ];
    }

    /**
     * @param  list<int|float|string|null>  $peers
     * @return list<float>
     */
    private function filterPeers(array $peers): array
    {
        $clean = [];

        foreach ($peers as $peer) {
            if ($peer === null) {
                continue;
            }

            $float = $this->toFiniteFloat($peer);
            if ($float !== null) {
                $clean[] = $float;
            }
        }

        return $clean;
    }

    private function toFiniteFloat(int|float|string $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            $float = (float) $value;

            return is_finite($float) ? $float : null;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || ! is_numeric($trimmed)) {
            return null;
        }

        $float = (float) $trimmed;

        return is_finite($float) ? $float : null;
    }

    /**
     * Linear-interpolated percentile on a non-empty sorted list of floats.
     *
     * @param  list<float>  $sorted
     */
    private function percentile(array $sorted, float $p): float
    {
        $count = count($sorted);
        if ($count === 1) {
            return $sorted[0];
        }

        $position = $p * ($count - 1);
        $lower = (int) floor($position);
        $upper = (int) ceil($position);

        if ($lower === $upper) {
            return $sorted[$lower];
        }

        $fraction = $position - $lower;

        return $sorted[$lower] + (($sorted[$upper] - $sorted[$lower]) * $fraction);
    }

    private function formatNum(float $value): string
    {
        $formatted = number_format($value, 2, '.', '');

        return rtrim(rtrim($formatted, '0'), '.');
    }
}
