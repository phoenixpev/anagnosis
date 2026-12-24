<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

/**
 * @api
 */
final readonly class DocumentQualityReport
{
    /**
     * @param  list<string>  $tips
     */
    public function __construct(
        public int $overallScore,
        public int $estimatedDpi = 300,
        public float $skewAngleDegrees = 0.0,
        public float $contrastRatio = 1.0,
        public float $lightingVariance = 0.0,
        public float $blurScore = 1.0,
        public float $inkCoverageRatio = 0.0,
        public array $tips = [],
    ) {}

    public static function default(): self
    {
        return new self(overallScore: 100);
    }

    /**
     * @return array{
     *     overall_score: int,
     *     estimated_dpi: int,
     *     skew_angle_degrees: float,
     *     contrast_ratio: float,
     *     lighting_variance: float,
     *     blur_score: float,
     *     ink_coverage_ratio: float,
     *     tips: list<string>
     * }
     */
    public function toArray(): array
    {
        return [
            'overall_score' => $this->overallScore,
            'estimated_dpi' => $this->estimatedDpi,
            'skew_angle_degrees' => $this->skewAngleDegrees,
            'contrast_ratio' => $this->contrastRatio,
            'lighting_variance' => $this->lightingVariance,
            'blur_score' => $this->blurScore,
            'ink_coverage_ratio' => $this->inkCoverageRatio,
            'tips' => $this->tips,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $tips = [];
        $rawTips = $data['tips'] ?? null;
        if (is_array($rawTips)) {
            foreach ($rawTips as $tip) {
                if (is_string($tip)) {
                    $tips[] = $tip;
                }
            }
        }

        return new self(
            overallScore: is_int($data['overall_score'] ?? null) ? $data['overall_score'] : 100,
            estimatedDpi: is_int($data['estimated_dpi'] ?? null) ? $data['estimated_dpi'] : 300,
            skewAngleDegrees: self::toFloat($data['skew_angle_degrees'] ?? 0.0),
            contrastRatio: self::toFloat($data['contrast_ratio'] ?? 1.0),
            lightingVariance: self::toFloat($data['lighting_variance'] ?? 0.0),
            blurScore: self::toFloat($data['blur_score'] ?? 1.0),
            inkCoverageRatio: self::toFloat($data['ink_coverage_ratio'] ?? 0.0),
            tips: $tips,
        );
    }

    private static function toFloat(mixed $value): float
    {
        return is_int($value) || is_float($value) || is_numeric($value) ? (float) $value : 0.0;
    }
}
