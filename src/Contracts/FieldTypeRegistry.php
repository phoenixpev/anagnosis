<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Contracts;

/**
 * Contract for registering and resolving OcrFieldType implementations.
 *
 * @api
 */
interface FieldTypeRegistry
{
    public function register(OcrFieldType $fieldType): void;

    public function get(string $name): ?OcrFieldType;

    public function has(string $name): bool;

    /**
     * @return array<string, OcrFieldType>
     */
    public function all(): array;
}
