<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Phoenixpev\Anagnosis\Contracts\FieldTypeRegistry as FieldTypeRegistryContract;

/**
 * Fluent descriptor for Eloquent relations mapped through an OcrTarget.
 *
 * @api
 */
final class OcrRelation
{
    public const string KIND_BELONGS_TO = 'belongs_to';

    public const string KIND_HAS_ONE = 'has_one';

    public const string KIND_HAS_MANY = 'has_many';

    public const string KIND_BELONGS_TO_MANY = 'belongs_to_many';

    private string $label;

    /** @var class-string<Model>|null */
    private ?string $modelClass = null;

    private string $displayColumn = 'name';

    /** @var list<string> */
    private array $searchColumns = [];

    /** @var (Closure(Builder<Model>, ?Authenticatable): void)|null */
    private ?Closure $scopeQuery = null;

    private bool $allowCreate = false;

    /** @var list<OcrField> */
    private array $fields = [];

    private ?int $minItems = null;

    private ?int $maxItems = null;

    private bool $required = false;

    private bool $nullable = true;

    private function __construct(
        private readonly string $key,
        private readonly string $kind,
    ) {
        $this->label = ucwords(str_replace(['_', '-'], ' ', $key));
    }

    public static function belongsTo(string $key): self
    {
        return new self($key, self::KIND_BELONGS_TO);
    }

    public static function hasOne(string $key): self
    {
        return new self($key, self::KIND_HAS_ONE);
    }

    public static function hasMany(string $key): self
    {
        return new self($key, self::KIND_HAS_MANY);
    }

    public static function belongsToMany(string $key): self
    {
        return new self($key, self::KIND_BELONGS_TO_MANY);
    }

    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    public function model(string $modelClass): self
    {
        $this->modelClass = $modelClass;

        return $this;
    }

    public function displayColumn(string $column): self
    {
        $this->displayColumn = $column;

        return $this;
    }

    /**
     * @param  list<string>  $columns
     */
    public function searchColumns(array $columns): self
    {
        $this->searchColumns = array_values($columns);

        return $this;
    }

    /**
     * Apply identical tenant/ownership scoping during both autocomplete search and Rule::exists().
     *
     * @param  (Closure(Builder<Model>, ?Authenticatable): void)|null  $callback
     */
    public function scopeQuery(?Closure $callback): self
    {
        $this->scopeQuery = $callback;

        return $this;
    }

    public function allowCreate(bool $allow = true): self
    {
        $this->allowCreate = $allow;

        return $this;
    }

    /**
     * @param  list<OcrField>  $fields
     */
    public function fields(array $fields): self
    {
        $this->fields = array_values($fields);

        return $this;
    }

    public function minItems(?int $min): self
    {
        $this->minItems = $min;

        return $this;
    }

    public function maxItems(?int $max): self
    {
        $this->maxItems = $max;

        return $this;
    }

    public function required(bool $required = true): self
    {
        $this->required = $required;

        if ($required) {
            $this->nullable = false;
        }

        return $this;
    }

    public function nullable(bool $nullable = true): self
    {
        $this->nullable = $nullable;

        return $this;
    }

    public function key(): string
    {
        return $this->key;
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    /**
     * @return class-string<Model>|null
     */
    public function getModelClass(): ?string
    {
        return $this->modelClass;
    }

    public function getDisplayColumn(): string
    {
        return $this->displayColumn;
    }

    /**
     * @return list<string>
     */
    public function getSearchColumns(): array
    {
        return $this->searchColumns !== [] ? $this->searchColumns : [$this->displayColumn];
    }

    /**
     * @return (Closure(Builder<Model>, ?Authenticatable): void)|null
     */
    public function getScopeQuery(): ?Closure
    {
        return $this->scopeQuery;
    }

    public function allowsCreate(): bool
    {
        return $this->allowCreate;
    }

    /**
     * @return list<OcrField>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    public function getMinItems(): ?int
    {
        return $this->minItems;
    }

    public function getMaxItems(): ?int
    {
        return $this->maxItems;
    }

    public function isRequired(): bool
    {
        return $this->required;
    }

    public function isNullable(): bool
    {
        return $this->nullable;
    }

    /**
     * @return list<string>
     */
    public function allowedNestedFieldKeys(): array
    {
        return array_map(static fn (OcrField $field): string => $field->key(), $this->fields);
    }

    /**
     * @return array{
     *     key: string,
     *     kind: string,
     *     label: string,
     *     display_column: string,
     *     search_columns: list<string>,
     *     allow_create: bool,
     *     required: bool,
     *     nullable: bool,
     *     min_items: ?int,
     *     max_items: ?int,
     *     fields: list<array<string, mixed>>
     * }
     */
    public function toSchemaArray(?FieldTypeRegistryContract $registry = null): array
    {
        return [
            'key' => $this->key,
            'kind' => $this->kind,
            'label' => $this->label,
            'display_column' => $this->displayColumn,
            'search_columns' => $this->getSearchColumns(),
            'allow_create' => $this->allowCreate,
            'required' => $this->required,
            'nullable' => $this->nullable,
            'min_items' => $this->minItems,
            'max_items' => $this->maxItems,
            'fields' => array_map(
                static fn (OcrField $field): array => $field->toSchemaArray($registry),
                $this->fields,
            ),
        ];
    }
}
