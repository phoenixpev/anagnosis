<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

/**
 * @api
 */
final readonly class TemplateCandidateScore
{
    /**
     * @param  list<string>  $matchedAnchors
     * @param  list<string>  $failedAnchors
     */
    public function __construct(
        public string $templateId,
        public string $name,
        public float $score,
        public float $textScore = 0.0,
        public float $layoutScore = 0.0,
        public float $visualScore = 0.0,
        public float $structureScore = 0.0,
        public array $matchedAnchors = [],
        public array $failedAnchors = [],
        public bool $negativeAnchorTriggered = false,
    ) {}

    /**
     * @return array{
     *     template_id: string,
     *     name: string,
     *     score: float,
     *     text_score: float,
     *     layout_score: float,
     *     visual_score: float,
     *     structure_score: float,
     *     matched_anchors: list<string>,
     *     failed_anchors: list<string>,
     *     negative_anchor_triggered: bool
     * }
     */
    public function toArray(): array
    {
        return [
            'template_id' => $this->templateId,
            'name' => $this->name,
            'score' => $this->score,
            'text_score' => $this->textScore,
            'layout_score' => $this->layoutScore,
            'visual_score' => $this->visualScore,
            'structure_score' => $this->structureScore,
            'matched_anchors' => $this->matchedAnchors,
            'failed_anchors' => $this->failedAnchors,
            'negative_anchor_triggered' => $this->negativeAnchorTriggered,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            templateId: is_string($data['template_id'] ?? null) ? $data['template_id'] : '',
            name: is_string($data['name'] ?? null) ? $data['name'] : '',
            score: self::toFloat($data['score'] ?? 0.0),
            textScore: self::toFloat($data['text_score'] ?? 0.0),
            layoutScore: self::toFloat($data['layout_score'] ?? 0.0),
            visualScore: self::toFloat($data['visual_score'] ?? 0.0),
            structureScore: self::toFloat($data['structure_score'] ?? 0.0),
            matchedAnchors: self::stringList($data['matched_anchors'] ?? []),
            failedAnchors: self::stringList($data['failed_anchors'] ?? []),
            negativeAnchorTriggered: (bool) ($data['negative_anchor_triggered'] ?? false),
        );
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $items = [];
        foreach ($value as $item) {
            if (is_string($item)) {
                $items[] = $item;
            }
        }

        return $items;
    }

    private static function toFloat(mixed $value): float
    {
        return is_int($value) || is_float($value) || is_numeric($value) ? (float) $value : 0.0;
    }
}
