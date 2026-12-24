<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\ValidationRules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;
use InvalidArgumentException;

/**
 * Laravel `ValidationRule` verifying that a field's OCR confidence meets or exceeds
 * the configured minimum threshold unless the field has been manually verified.
 *
 * @api
 */
final class OcrMinConfidence implements ValidationRule
{
    public function __construct(
        private readonly float $threshold,
        private readonly ?float $confidence = null,
        private readonly bool $manuallyVerified = false,
        private readonly ?string $fieldLabel = null,
    ) {
        if (! is_finite($threshold) || $threshold < 0.0 || $threshold > 1.0) {
            throw new InvalidArgumentException('Minimum OCR confidence threshold must be a finite number in [0.0, 1.0].');
        }
    }

    public static function forField(
        float $threshold,
        ?float $confidence,
        bool $manuallyVerified = false,
        ?string $fieldLabel = null,
    ): self {
        return new self($threshold, $confidence, $manuallyVerified, $fieldLabel);
    }

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $manualOverride = $this->manuallyVerified;
        $resolvedConfidence = $this->confidence;

        if (is_array($value)) {
            if (array_key_exists('manually_verified', $value)) {
                $manualOverride = $manualOverride || (bool) $value['manually_verified'];
            }

            if ($resolvedConfidence === null && array_key_exists('confidence', $value)) {
                $rawConf = $value['confidence'];
                if (is_int($rawConf) || is_float($rawConf)) {
                    $resolvedConfidence = (float) $rawConf;
                }
            }
        }

        if ($manualOverride) {
            return;
        }

        if ($resolvedConfidence === null && ($value === null || $value === '')) {
            return;
        }

        $label = $this->fieldLabel ?? $attribute;
        $minPct = rtrim(rtrim(number_format($this->threshold * 100.0, 1, '.', ''), '0'), '.');

        if ($resolvedConfidence === null || ! is_finite($resolvedConfidence)) {
            $fail("OCR confidence for {$label} is missing and must be at least {$minPct}% (or manually verified).");

            return;
        }

        if ($resolvedConfidence < $this->threshold) {
            $actualPct = rtrim(rtrim(number_format(max(0.0, $resolvedConfidence) * 100.0, 1, '.', ''), '0'), '.');
            $fail("OCR confidence for {$label} is {$actualPct}%, which is below the required {$minPct}% threshold. Verify this field manually to continue.");
        }
    }
}
