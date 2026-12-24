<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use InvalidArgumentException;

final class OcrSchema
{
    public const string GLOBAL_OWNER_SCOPE_KEY = 'global';

    private const int STRING_KEY_LENGTH = 64;

    private const int OWNER_SCOPE_KEY_MAX_LENGTH = 191;

    /** @var list<'string'|'id'|'uuid'|'ulid'> */
    private const array ALLOWED_MORPH_KEY_TYPES = ['string', 'id', 'uuid', 'ulid'];

    public static function connection(): ?string
    {
        $connection = config('ocr.database.connection');

        if (! is_string($connection)) {
            return null;
        }

        $normalized = trim($connection);

        return $normalized !== '' ? $normalized : null;
    }

    /**
     * @return 'string'|'id'|'uuid'|'ulid'
     */
    public static function morphKeyType(): string
    {
        $keyType = config('ocr.database.morph_key_type', 'string');

        if (! is_string($keyType) || ! in_array($keyType, self::ALLOWED_MORPH_KEY_TYPES, true)) {
            $received = is_string($keyType) ? $keyType : get_debug_type($keyType);

            throw new InvalidArgumentException(
                "Invalid OCR morph key type [{$received}]. Allowed values: ".implode(', ', self::ALLOWED_MORPH_KEY_TYPES).'.',
            );
        }

        return $keyType;
    }

    public static function nullableMorphs(Blueprint $table, string $name, ?string $indexName = null): void
    {
        switch (self::morphKeyType()) {
            case 'id':
                $table->nullableNumericMorphs($name, $indexName);
                break;
            case 'uuid':
                $table->nullableUuidMorphs($name, $indexName);
                break;
            case 'ulid':
                $table->nullableUlidMorphs($name, $indexName);
                break;
            case 'string':
                $table->string("{$name}_type")->nullable();
                $table->string("{$name}_id", self::STRING_KEY_LENGTH)->nullable();
                $table->index(["{$name}_type", "{$name}_id"], $indexName);
                break;
        }
    }

    public static function userColumn(
        Blueprint $table,
        string $name,
        bool $nullable = true,
        bool $indexed = true,
    ): ColumnDefinition {
        $column = match (self::morphKeyType()) {
            'id' => $table->unsignedBigInteger($name),
            'uuid' => $table->uuid($name),
            'ulid' => $table->ulid($name),
            'string' => $table->string($name, self::STRING_KEY_LENGTH),
        };

        if ($nullable) {
            $column->nullable();
        }

        if ($indexed) {
            $column->index();
        }

        return $column;
    }

    public static function ownerScopeKey(?string $morphClass, string|int|null $id): string
    {
        if ($morphClass === null || $morphClass === '' || $id === null || $id === '') {
            return self::GLOBAL_OWNER_SCOPE_KEY;
        }

        $scopeKey = "{$morphClass}:{$id}";

        if (strlen($scopeKey) > self::OWNER_SCOPE_KEY_MAX_LENGTH) {
            throw new InvalidArgumentException(
                'OCR owner scope key exceeds the '.self::OWNER_SCOPE_KEY_MAX_LENGTH.'-character column limit.',
            );
        }

        return $scopeKey;
    }
}
