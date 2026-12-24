<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets;

use Phoenixpev\Anagnosis\Contracts\FieldTypeRegistry as FieldTypeRegistryContract;
use Phoenixpev\Anagnosis\Contracts\OcrFieldType;
use Phoenixpev\Anagnosis\Targets\FieldTypes\BooleanFieldType;
use Phoenixpev\Anagnosis\Targets\FieldTypes\DateFieldType;
use Phoenixpev\Anagnosis\Targets\FieldTypes\DateTimeFieldType;
use Phoenixpev\Anagnosis\Targets\FieldTypes\DecimalFieldType;
use Phoenixpev\Anagnosis\Targets\FieldTypes\EmailFieldType;
use Phoenixpev\Anagnosis\Targets\FieldTypes\EnumFieldType;
use Phoenixpev\Anagnosis\Targets\FieldTypes\IntegerFieldType;
use Phoenixpev\Anagnosis\Targets\FieldTypes\MoneyFieldType;
use Phoenixpev\Anagnosis\Targets\FieldTypes\PhoneFieldType;
use Phoenixpev\Anagnosis\Targets\FieldTypes\StringFieldType;
use Phoenixpev\Anagnosis\Targets\FieldTypes\TextFieldType;
use Phoenixpev\Anagnosis\Targets\FieldTypes\UrlFieldType;

/**
 * Default registry for built-in and custom OcrFieldType implementations.
 *
 * @api
 */
final class FieldTypeRegistry implements FieldTypeRegistryContract
{
    /** @var array<string, OcrFieldType> */
    private array $types = [];

    public function __construct(bool $registerBuiltIns = true)
    {
        if ($registerBuiltIns) {
            $this->registerBuiltIns();
        }
    }

    public function register(OcrFieldType $fieldType): void
    {
        $this->types[$fieldType->name()] = $fieldType;
    }

    public function get(string $name): ?OcrFieldType
    {
        return $this->types[$name] ?? null;
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->types);
    }

    /**
     * @return array<string, OcrFieldType>
     */
    public function all(): array
    {
        return $this->types;
    }

    private function registerBuiltIns(): void
    {
        $builtIns = [
            new StringFieldType,
            new TextFieldType,
            new IntegerFieldType,
            new DecimalFieldType,
            new MoneyFieldType,
            new DateFieldType,
            new DateTimeFieldType,
            new BooleanFieldType,
            new EnumFieldType,
            new EmailFieldType,
            new PhoneFieldType,
            new UrlFieldType,
        ];

        foreach ($builtIns as $type) {
            $this->register($type);
        }
    }
}
