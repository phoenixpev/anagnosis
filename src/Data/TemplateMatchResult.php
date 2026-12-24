<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

/**
 * @api
 */
final readonly class TemplateMatchResult
{
    /**
     * @param  'auto_applied'|'suggested'|'none'|'manual'  $decision
     * @param  list<TemplateCandidateScore>                $candidates
     */
    public function __construct(
        public string $decision,
        public ?string $appliedTemplateId = null,
        public ?string $appliedTemplateName = null,
        public float $score = 0.0,
        public ?ShiftVector $shift = null,
        public array $candidates = [],
    ) {}

    /**
     * @return array{
     *     decision: 'auto_applied'|'suggested'|'none'|'manual',
     *     applied_template_id: ?string,
     *     applied_template_name: ?string,
     *     score: float,
     *     shift: ?array{dx: float, dy: float, sx: float, sy: float},
     *     candidates: list<array<string, mixed>>
     * }
     */
    public function toArray(): array
    {
        return [
            'decision' => $this->decision,
            'applied_template_id' => $this->appliedTemplateId,
            'applied_template_name' => $this->appliedTemplateName,
            'score' => $this->score,
            'shift' => $this->shift?->toArray(),
            'candidates' => array_map(
                static fn (TemplateCandidateScore $candidate): array => $candidate->toArray(),
                $this->candidates,
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $decisionRaw = $data['decision'] ?? 'none';
        $decision = match ($decisionRaw) {
            'auto_applied', 'suggested', 'manual' => $decisionRaw,
            default => 'none',
        };

        $rawShift = $data['shift'] ?? null;
        $shift = is_array($rawShift) ? ShiftVector::fromArray(self::stringKeyedArray($rawShift)) : null;
        $candidates = [];
        $rawCandidates = $data['candidates'] ?? null;

        if (is_array($rawCandidates)) {
            foreach ($rawCandidates as $rawCandidate) {
                if (is_array($rawCandidate)) {
                    $candidates[] = TemplateCandidateScore::fromArray(self::stringKeyedArray($rawCandidate));
                }
            }
        }

        $scoreRaw = $data['score'] ?? 0.0;

        return new self(
            decision: $decision,
            appliedTemplateId: is_string($data['applied_template_id'] ?? null) ? $data['applied_template_id'] : null,
            appliedTemplateName: is_string($data['applied_template_name'] ?? null) ? $data['applied_template_name'] : null,
            score: is_int($scoreRaw) || is_float($scoreRaw) || is_numeric($scoreRaw) ? (float) $scoreRaw : 0.0,
            shift: $shift,
            candidates: $candidates,
        );
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private static function stringKeyedArray(array $input): array
    {
        $result = [];
        foreach ($input as $k => $v) {
            if (is_string($k)) {
                $result[$k] = $v;
            }
        }

        return $result;
    }
}
