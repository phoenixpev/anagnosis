<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Contracts;

use Phoenixpev\Anagnosis\Data\ParsedFieldValue;

/**
 * Contract for pluggable field parsers and validation-rule providers used by OcrTarget.
 *
 * @api
 */
interface OcrFieldType
{
    public function name(): string;

    /**
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $documentContext
     */
    public function parse(mixed $raw, array $options, array $documentContext): ParsedFieldValue;

    /**
     * @param  array<string, mixed>  $options
     * @return list<mixed>
     */
    public function defaultRules(array $options): array;

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function describeForFrontend(array $options): array;
}
