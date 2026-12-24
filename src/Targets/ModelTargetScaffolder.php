<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets;

use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Phoenixpev\Anagnosis\Targets\Attributes\OcrFieldAttribute;
use Phoenixpev\Anagnosis\Targets\Attributes\OcrTargetAttribute;
use ReflectionClass;

/**
 * Scaffolds an allowlisted `OcrTarget` from an Eloquent model class.
 *
 * Inspects `$fillable`, `$casts`, `$hidden`, and PHP 8 `#[OcrTargetAttribute]` /
 * `#[OcrFieldAttribute]` reflection metadata. When `$only` is non-empty, it is
 * strictly enforced as an allowlist; when omitted, sensitive/admin/tenant/key
 * columns and `$hidden` attributes are excluded by default.
 *
 * @api
 */
final class ModelTargetScaffolder
{
    /** @var list<string> */
    private const array DENIED_DEFAULT_COLUMNS = [
        'id',
        'uuid',
        'ulid',
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'api_key',
        'api_token',
        'access_token',
        'refresh_token',
        'secret',
        'is_admin',
        'is_super_admin',
        'is_superuser',
        'is_staff',
        'admin',
        'role',
        'roles',
        'permissions',
        'privilege',
        'privileges',
        'tenant_id',
        'company_id',
        'customer_id',
        'organization_id',
        'org_id',
        'team_id',
        'owner_type',
        'owner_id',
        'workspace_id',
        'account_id',
        'user_id',
        'created_by',
        'created_by_user_id',
        'approved_by_user_id',
        'role_id',
        'is_owner',
        'super_admin',
        'signing_key',
        'encryption_key',
        'ssh_key',
        'email_verified_at',
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    private const string SENSITIVE_COLUMN_PATTERN = '/(^|_)(password|passwd|secret|token|api_key|private_key|signing_key|encryption_key|ssh_key|is_admin|is_owner|super_admin|tenant_id|company_id|customer_id|role_id|created_by|created_by_user_id|approved_by_user_id)(_|$)/i';

    /**
     * @param  class-string<Model>  $modelClass
     * @param  list<string>  $only
     */
    public function fromModel(
        string $modelClass,
        array $only = [],
        ?string $key = null,
        ?string $label = null,
    ): OcrTarget {
        if (! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
            throw new InvalidArgumentException("Class [{$modelClass}] must be an existing Eloquent Model subclass.");
        }

        $reflection = new ReflectionClass($modelClass);
        if ($reflection->isAbstract()) {
            throw new InvalidArgumentException("Model class [{$modelClass}] cannot be abstract.");
        }

        /** @var Model $model */
        $model = $reflection->newInstanceWithoutConstructor();
        $targetAttr = $this->resolveTargetAttribute($reflection);
        $fieldAttributes = $this->resolveFieldAttributes($reflection);

        $resolvedKey = $this->nonEmptyString($key)
            ?? $this->nonEmptyString($targetAttr?->key)
            ?? Str::snake(class_basename($modelClass));

        $target = OcrTarget::make($resolvedKey)->model($modelClass);

        $resolvedLabel = $this->nonEmptyString($label)
            ?? $this->nonEmptyString($targetAttr?->label);
        if ($resolvedLabel !== null) {
            $target->label($resolvedLabel);
        }

        if ($targetAttr !== null && $targetAttr->authorize !== null) {
            $target->authorize($targetAttr->authorize);
        }

        $fillable = $model->getFillable();
        $hidden = $this->normalizeKeys($model->getHidden());
        $casts = $model->getCasts();
        if ($reflection->hasMethod('casts')) {
            $castsMethod = $reflection->getMethod('casts');
            if ($castsMethod->getNumberOfRequiredParameters() === 0) {
                $methodCasts = $castsMethod->invoke($castsMethod->isStatic() ? null : $model);
                if (is_array($methodCasts)) {
                    foreach ($methodCasts as $castColumn => $castDefinition) {
                        if (is_string($castColumn)) {
                            $casts[$castColumn] = $castDefinition;
                        }
                    }
                }
            }
        }
        $allowlist = $this->normalizeKeys($only);
        $hasAllowlist = $allowlist !== [];

        /** @var array<string, true> $selectedKeys */
        $selectedKeys = [];
        $hiddenSet = array_fill_keys(array_map('strtolower', $hidden), true);
        $deniedSet = array_fill_keys(self::DENIED_DEFAULT_COLUMNS, true);

        if ($hasAllowlist) {
            foreach ($allowlist as $column) {
                $selectedKeys[$column] = true;
            }
        } else {
            foreach ($this->normalizeKeys($fillable) as $column) {
                if (isset($hiddenSet[strtolower($column)]) || $this->isDeniedByDefault($column, $deniedSet)) {
                    continue;
                }

                $selectedKeys[$column] = true;
            }

            foreach (array_keys($fieldAttributes) as $propertyName) {
                $selectedKeys[$propertyName] = true;
            }
        }

        $fields = [];
        foreach (array_keys($selectedKeys) as $column) {
            $attr = $fieldAttributes[$column] ?? null;
            $fields[] = $this->buildField($column, $casts[$column] ?? null, $attr);
        }

        return $target->fields($fields);
    }

    /**
     * @param  ReflectionClass<Model>  $reflection
     */
    private function resolveTargetAttribute(ReflectionClass $reflection): ?OcrTargetAttribute
    {
        $attributes = $reflection->getAttributes(OcrTargetAttribute::class);
        if ($attributes === []) {
            return null;
        }

        return $attributes[0]->newInstance();
    }

    /**
     * @param  ReflectionClass<Model>  $reflection
     * @return array<string, OcrFieldAttribute>
     */
    private function resolveFieldAttributes(ReflectionClass $reflection): array
    {
        $map = [];

        foreach ($reflection->getProperties() as $property) {
            $attributes = $property->getAttributes(OcrFieldAttribute::class);
            if ($attributes === []) {
                continue;
            }

            $map[$property->getName()] = $attributes[0]->newInstance();
        }

        return $map;
    }

    private function buildField(string $column, mixed $cast, ?OcrFieldAttribute $attribute): OcrField
    {
        $field = OcrField::make($column);
        [$castType, $castOptions] = $this->mapCastToFieldType($cast);

        if ($attribute !== null) {
            $field->type($attribute->type !== '' ? $attribute->type : $castType);

            if ($attribute->label !== null && trim($attribute->label) !== '') {
                $field->label(trim($attribute->label));
            }

            if ($attribute->required) {
                $field->required(true);
            }

            if ($attribute->nullable !== null) {
                $field->nullable($attribute->nullable);
            }

            if ($attribute->sensitive) {
                $field->sensitive(true);
            }

            if ($attribute->pii) {
                $field->pii(true);
            }

            if ($attribute->rules !== []) {
                $field->rules($attribute->rules);
            }

            if ($attribute->default !== null) {
                $field->default($attribute->default);
            }

            $options = $castOptions;
            if ($attribute->format !== null && trim($attribute->format) !== '') {
                $options['format'] = trim($attribute->format);
            }

            if ($options !== []) {
                $field->options($options);
            }

            return $field;
        }

        $field->type($castType);
        if ($castOptions !== []) {
            $field->options($castOptions);
        }

        return $field;
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function mapCastToFieldType(mixed $cast): array
    {
        if (! is_string($cast) || trim($cast) === '') {
            return ['string', []];
        }

        $trimmed = trim($cast);
        if (enum_exists($trimmed)) {
            $options = ['enum' => $trimmed];
            if (is_subclass_of($trimmed, BackedEnum::class)) {
                $options['values'] = array_map(
                    static fn (BackedEnum $case): int|string => $case->value,
                    $trimmed::cases(),
                );
            }

            return ['enum', $options];
        }

        $base = strtolower(explode(':', $trimmed, 2)[0]);

        return match ($base) {
            'int', 'integer' => ['integer', []],
            'float', 'double', 'real', 'decimal' => ['decimal', []],
            'bool', 'boolean' => ['boolean', []],
            'date', 'immutable_date' => ['date', []],
            'datetime', 'immutable_datetime', 'timestamp' => ['datetime', []],
            'array', 'json', 'collection', 'object' => ['text', []],
            default => ['string', []],
        };
    }

    /**
     * @param  array<string, true>  $deniedSet
     */
    private function isDeniedByDefault(string $column, array $deniedSet): bool
    {
        $lower = strtolower($column);

        return isset($deniedSet[$lower]) || preg_match(self::SENSITIVE_COLUMN_PATTERN, $lower) === 1;
    }

    /**
     * @param  array<array-key, string>  $keys
     * @return list<string>
     */
    private function normalizeKeys(array $keys): array
    {
        $normalized = [];
        $seen = [];

        foreach ($keys as $key) {
            $trimmed = trim($key);
            if ($trimmed === '' || isset($seen[$trimmed])) {
                continue;
            }

            $seen[$trimmed] = true;
            $normalized[] = $trimmed;
        }

        return $normalized;
    }

    private function nonEmptyString(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
