<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

/**
 * Outcome of 2-phase parse and validation for an OcrTarget dry-run.
 *
 * @api
 */
final readonly class TargetValidationResult
{
    /**
     * @param  array<string, ParsedFieldValue>                    $parsedValues
     * @param  array<string, mixed>                               $computedValues
     * @param  array<string, mixed>                               $resolvedRelations
     * @param  array<string, list<string>>                        $errors
     * @param  array<string, list<array{code: string, message: string}>>  $warnings
     */
    public function __construct(
        public bool $valid,
        public bool $requiresWarningAcknowledgement,
        public array $parsedValues = [],
        public array $computedValues = [],
        public array $resolvedRelations = [],
        public array $errors = [],
        public array $warnings = [],
    ) {}

    public function hasErrors(): bool
    {
        return $this->errors !== [];
    }

    public function hasWarnings(): bool
    {
        return $this->warnings !== [];
    }

    /**
     * @return array{
     *     valid: bool,
     *     requires_warning_acknowledgement: bool,
     *     parsed_values: array<string, array{raw: mixed, normalized: mixed, parsed_ok: bool, error?: string}>,
     *     computed_values: array<string, mixed>,
     *     resolved_relations: array<string, mixed>,
     *     errors: array<string, list<string>>,
     *     warnings: array<string, list<array{code: string, message: string}>>
     * }
     */
    public function toArray(): array
    {
        $parsed = [];
        foreach ($this->parsedValues as $field => $value) {
            $parsed[$field] = $value->toArray();
        }

        return [
            'valid' => $this->valid,
            'requires_warning_acknowledgement' => $this->requiresWarningAcknowledgement,
            'parsed_values' => $parsed,
            'computed_values' => $this->computedValues,
            'resolved_relations' => $this->resolvedRelations,
            'errors' => $this->errors,
            'warnings' => $this->warnings,
        ];
    }
}
