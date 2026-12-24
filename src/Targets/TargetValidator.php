<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Exists;
use InvalidArgumentException;
use Phoenixpev\Anagnosis\Contracts\FieldTypeRegistry as FieldTypeRegistryContract;
use Phoenixpev\Anagnosis\Data\ParsedFieldValue;
use Phoenixpev\Anagnosis\Data\TargetValidationResult;
use Phoenixpev\Anagnosis\Events\OcrValidationFailed;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Targets\Relations\BelongsToManyResolver;
use Phoenixpev\Anagnosis\Targets\Relations\BelongsToResolver;
use Phoenixpev\Anagnosis\Targets\Relations\HasManyResolver;
use Phoenixpev\Anagnosis\Targets\Relations\HasOneResolver;

/**
 * Performs strict allowlist stripping and 2-phase parse -> validate verification for OcrTarget payloads.
 *
 * @api
 */
final class TargetValidator
{
    public function __construct(
        private readonly FieldTypeRegistryContract $fieldTypes = new FieldTypeRegistry,
        private readonly BelongsToResolver $belongsToResolver = new BelongsToResolver,
        private readonly HasOneResolver $hasOneResolver = new HasOneResolver,
        private readonly HasManyResolver $hasManyResolver = new HasManyResolver,
        private readonly BelongsToManyResolver $belongsToManyResolver = new BelongsToManyResolver,
    ) {}

    /**
     * Strip unannounced keys, run Phase 1 typed parsing, Phase 2 Laravel/FormRequest validation,
     * computed callbacks, and validateAfter() cross-field checks.
     *
     * @param  array<string, mixed>  $inputValues
     * @param  array<string, mixed>  $context
     * @param  list<string>|null  $onlyFields
     */
    public function validate(
        OcrTarget $target,
        array $inputValues,
        array $context = [],
        ?array $onlyFields = null,
        ?Authenticatable $user = null,
        ?Model $existingModel = null,
        bool $dispatchEvents = false,
    ): TargetValidationResult {
        $ability = $existingModel !== null ? 'update' : 'create';

        if (! $target->isAuthorized($user, $existingModel, $ability)) {
            throw new OcrException(
                message: "You are not authorized to {$ability} records for target '{$target->key()}'.",
                errorCode: 'forbidden',
                httpStatus: 403,
                context: ['target_key' => $target->key(), 'ability' => $ability],
            );
        }

        // Strict allowlist: drop every unannounced key before Phase 1 parsing begins.
        $allowedValues = $this->stripUnannouncedKeys($target, $inputValues);

        /** @var array<string, ParsedFieldValue> $parsedValues */
        $parsedValues = [];
        /** @var array<string, mixed> $normalizedData */
        $normalizedData = [];
        /** @var array<string, list<string>> $errors */
        $errors = [];
        /** @var array<string, list<array{code: string, message: string}>> $warnings */
        $warnings = [];
        /** @var array<string, array<string, mixed>> $resolvedRelations */
        $resolvedRelations = [];
        /** @var array<string, list<mixed>> $relationExistsRules */
        $relationExistsRules = [];
        /** @var list<string> $phase1FailedKeys */
        $phase1FailedKeys = [];

        // Phase 1A: Top-level typed field parsing.
        foreach ($target->getFields() as $key => $field) {
            $raw = $this->resolveFieldInput($field, $allowedValues);
            $parsed = $this->parseField($field, $raw, $context);
            $parsedValues[$key] = $parsed;

            if (! $parsed->parsedOk) {
                $phase1FailedKeys[] = $key;
                $errors[$key][] = $parsed->error ?? "Could not parse field '{$key}'.";
                $normalizedData[$key] = null;
            } else {
                $normalizedData[$key] = $parsed->normalized;
            }

            if ($parsed->warnings !== []) {
                $warnings[$key] = [...($warnings[$key] ?? []), ...$parsed->warnings];
            }
        }

        // Phase 1B: Relations (including nested allowlist stripping & typed parsing).
        foreach ($target->getRelations() as $key => $relation) {
            $rawRelation = $allowedValues[$key] ?? null;

            if ($relation->kind() === OcrRelation::KIND_BELONGS_TO) {
                $resolved = $this->belongsToResolver->resolve($relation, $rawRelation, $user);

                if ($resolved['error'] !== null) {
                    $errors[$key][] = $resolved['error'];
                    $phase1FailedKeys[] = $key;
                }

                $normalizedCreatePayload = $resolved['create_payload'];
                if ($resolved['mode'] === 'create' && $resolved['create_payload'] !== null) {
                    $parsedCreate = $this->parseNestedFields(
                        $relation->getFields(),
                        $resolved['create_payload'],
                        $key.'.create',
                        $context,
                        $parsedValues,
                        $errors,
                        $warnings,
                        $phase1FailedKeys,
                    );
                    $normalizedCreatePayload = $relation->getFields() !== []
                        ? $parsedCreate
                        : $resolved['create_payload'];
                }

                if ($resolved['mode'] !== 'create' && $resolved['selected_id'] !== null && $resolved['exists_rule'] instanceof Exists) {
                    $relationExistsRules[$key] = [$resolved['exists_rule']];
                }

                $normalizedData[$key] = $resolved['selected_id'];
                $resolvedRelations[$key] = [
                    'selected_id' => $resolved['selected_id'],
                    'mode' => $resolved['mode'],
                    'candidates' => $resolved['candidates'],
                    'allow_create' => $resolved['allow_create'],
                    'create_payload' => $normalizedCreatePayload,
                ];
            } elseif ($relation->kind() === OcrRelation::KIND_BELONGS_TO_MANY) {
                $resolved = $this->belongsToManyResolver->resolve($relation, $rawRelation, $user);

                if ($resolved['error'] !== null) {
                    $errors[$key][] = $resolved['error'];
                    $phase1FailedKeys[] = $key;
                }

                $normalizedCreatePayloads = [];
                foreach ($resolved['create_payloads'] as $createIndex => $createPayload) {
                    if ($relation->getFields() !== []) {
                        $normalizedCreatePayloads[] = $this->parseNestedFields(
                            $relation->getFields(),
                            $createPayload,
                            "{$key}.create.{$createIndex}",
                            $context,
                            $parsedValues,
                            $errors,
                            $warnings,
                            $phase1FailedKeys,
                        );
                    } else {
                        $normalizedCreatePayloads[] = $createPayload;
                    }
                }

                if ($resolved['selected_ids'] !== [] && $resolved['exists_rule'] instanceof Exists) {
                    $relationExistsRules[$key.'.*'] = [$resolved['exists_rule']];
                }

                $normalizedData[$key] = $resolved['selected_ids'];
                $resolvedRelations[$key] = [
                    'selected_ids' => $resolved['selected_ids'],
                    'candidates' => $resolved['candidates'],
                    'allow_create' => $resolved['allow_create'],
                    'create_payloads' => $normalizedCreatePayloads,
                ];
            } elseif ($relation->kind() === OcrRelation::KIND_HAS_ONE) {
                $resolved = $this->hasOneResolver->resolve($relation, $rawRelation);

                if ($resolved['error'] !== null) {
                    $errors[$key][] = $resolved['error'];
                    $phase1FailedKeys[] = $key;
                }

                $nestedNormalized = null;
                if ($resolved['data'] !== null) {
                    $nestedNormalized = $this->parseNestedFields(
                        $relation->getFields(),
                        $resolved['data'],
                        $key,
                        $context,
                        $parsedValues,
                        $errors,
                        $warnings,
                        $phase1FailedKeys,
                    );
                }

                $normalizedData[$key] = $nestedNormalized;
                $resolvedRelations[$key] = [
                    'data' => $nestedNormalized,
                ];
            } elseif ($relation->kind() === OcrRelation::KIND_HAS_MANY) {
                $resolved = $this->hasManyResolver->resolve($relation, $rawRelation);

                if ($resolved['error'] !== null) {
                    $errors[$key][] = $resolved['error'];
                    $phase1FailedKeys[] = $key;
                }

                $itemsNormalized = [];
                foreach ($resolved['items'] as $index => $item) {
                    $itemsNormalized[] = $this->parseNestedFields(
                        $relation->getFields(),
                        $item,
                        "{$key}.{$index}",
                        $context,
                        $parsedValues,
                        $errors,
                        $warnings,
                        $phase1FailedKeys,
                    );
                }

                $normalizedData[$key] = $itemsNormalized;
                $resolvedRelations[$key] = [
                    'items' => $itemsNormalized,
                ];
            }
        }

        // Phase 2: Native Laravel Validator + optional FormRequest rules + scoped Rule::exists().
        [$rules, $messages] = $this->buildValidationRulesAndMessages(
            $target,
            $normalizedData,
            $relationExistsRules,
            $user,
        );

        if ($rules !== []) {
            $validator = Validator::make($normalizedData, $rules, $messages);

            if ($validator->fails()) {
                foreach ($validator->errors()->messages() as $errorKey => $errorMessages) {
                    if ($this->shouldSkipPhase2Error($errorKey, $phase1FailedKeys)) {
                        continue;
                    }

                    foreach ($errorMessages as $message) {
                        $errors[$errorKey][] = $message;
                    }
                }
            }
        }

        // Phase 2B: Compile and run Laravel rules for BelongsTo / BelongsToMany create payloads.
        $this->validateRelationCreatePayloads(
            $target,
            $resolvedRelations,
            $phase1FailedKeys,
            $errors,
        );

        // Seed omitted keys from existing model for computed callbacks and cross-field checks.
        $crossFieldData = $this->seedOmittedKeysFromModel($target, $normalizedData, $allowedValues, $existingModel);

        // Compute derived fields after parsing.
        $computedValues = [];
        foreach ($target->getComputed() as $computedKey => $callback) {
            $computedValues[$computedKey] = $callback($crossFieldData, $context);
        }

        // Cross-field validateAfter() separating Hard Errors vs Soft Warnings.
        $afterResult = $target->runValidateAfter($crossFieldData, [
            ...$context,
            'computed_values' => $computedValues,
            'parsed_values' => $parsedValues,
            'resolved_relations' => $resolvedRelations,
            'existing_model' => $existingModel,
        ]);

        foreach ($afterResult['errors'] as $fieldKey => $fieldErrors) {
            foreach ($fieldErrors as $message) {
                $errors[$fieldKey][] = $message;
            }
        }

        foreach ($afterResult['warnings'] as $fieldKey => $fieldWarnings) {
            foreach ($fieldWarnings as $warning) {
                $warnings[$fieldKey][] = $warning;
            }
        }

        // Precognition partial validation filtering.
        if ($onlyFields !== null && $onlyFields !== []) {
            $errors = $this->filterByFieldPaths($errors, $onlyFields);
            $warnings = $this->filterByFieldPaths($warnings, $onlyFields);
        }

        $result = new TargetValidationResult(
            valid: $errors === [],
            requiresWarningAcknowledgement: $warnings !== [],
            parsedValues: $parsedValues,
            computedValues: $computedValues,
            resolvedRelations: $resolvedRelations,
            errors: $errors,
            warnings: $warnings,
        );

        if ($dispatchEvents && $result->hasErrors()) {
            $scanId = is_string($context['scan_id'] ?? null) ? $context['scan_id'] : null;
            $userId = $user !== null ? (string) $user->getAuthIdentifier() : null;

            event(new OcrValidationFailed(
                targetKey: $target->key(),
                scanId: $scanId,
                errors: $result->errors,
                warnings: $result->warnings,
                userId: $userId,
            ));
        }

        return $result;
    }

    /**
     * Strip every input key not declared in the target's fields or relations.
     *
     * @param  array<string, mixed>  $inputValues
     * @return array<string, mixed>
     */
    public function stripUnannouncedKeys(OcrTarget $target, array $inputValues): array
    {
        $allowed = array_flip([...$target->allowedFieldKeys(), ...$target->allowedRelationKeys()]);
        $filtered = [];

        foreach ($inputValues as $key => $value) {
            if (array_key_exists($key, $allowed)) {
                $filtered[$key] = $value;
            }
        }

        return $filtered;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function parseField(OcrField $field, mixed $raw, array $context): ParsedFieldValue
    {
        $type = $this->fieldTypes->get($field->getType());

        if ($type === null) {
            throw new InvalidArgumentException("Unknown OCR field type '{$field->getType()}' on field '{$field->key()}'.");
        }

        return $type->parse($raw, $field->getOptions(), $context);
    }

    /**
     * @param  list<OcrField>  $fields
     * @param  array<string, mixed>  $rawAttributes
     * @param  array<string, mixed>  $context
     * @param  array<string, ParsedFieldValue>  $parsedValues
     * @param  array<string, list<string>>  $errors
     * @param  array<string, list<array{code: string, message: string}>>  $warnings
     * @param  list<string>  $phase1FailedKeys
     * @return array<string, mixed>
     */
    private function parseNestedFields(
        array $fields,
        array $rawAttributes,
        string $prefix,
        array $context,
        array &$parsedValues,
        array &$errors,
        array &$warnings,
        array &$phase1FailedKeys,
    ): array {
        $normalized = [];

        foreach ($fields as $field) {
            $path = $prefix.'.'.$field->key();
            $raw = $this->resolveFieldInput($field, $rawAttributes);

            $parsed = $this->parseField($field, $raw, $context);
            $parsedValues[$path] = $parsed;

            if (! $parsed->parsedOk) {
                $phase1FailedKeys[] = $path;
                $errors[$path][] = $parsed->error ?? "Could not parse field '{$path}'.";
                $normalized[$field->key()] = null;
            } else {
                $normalized[$field->key()] = $parsed->normalized;
            }

            if ($parsed->warnings !== []) {
                $warnings[$path] = [...($warnings[$path] ?? []), ...$parsed->warnings];
            }
        }

        return $normalized;
    }

    /**
     * Resolve raw input for a field, falling back to its default when omitted, null,
     * or whitespace-only (while preserving false, 0, and explicit null when no default exists).
     *
     * @param  array<string, mixed>  $rawAttributes
     */
    private function resolveFieldInput(OcrField $field, array $rawAttributes): mixed
    {
        $default = $field->getDefault();

        if (! array_key_exists($field->key(), $rawAttributes)) {
            return $default;
        }

        $value = $rawAttributes[$field->key()];

        if ($default !== null && ($value === null || (is_string($value) && trim($value) === ''))) {
            return $default;
        }

        return $value;
    }

    /**
     * Validate nested create payloads for BelongsTo and BelongsToMany relations without
     * mutating top-level normalized IDs used by FormRequest rules and Rule::exists().
     *
     * @param  array<string, array<string, mixed>>  $resolvedRelations
     * @param  list<string>  $phase1FailedKeys
     * @param  array<string, list<string>>  $errors
     */
    private function validateRelationCreatePayloads(
        OcrTarget $target,
        array $resolvedRelations,
        array $phase1FailedKeys,
        array &$errors,
    ): void {
        /** @var array<string, mixed> $createData */
        $createData = [];
        /** @var array<string, list<mixed>> $createRules */
        $createRules = [];
        /** @var array<string, string> $createMessages */
        $createMessages = [];

        foreach ($target->getRelations() as $key => $relation) {
            $resolved = $resolvedRelations[$key] ?? null;
            if (! is_array($resolved)) {
                continue;
            }

            if ($relation->kind() === OcrRelation::KIND_BELONGS_TO) {
                if (($resolved['mode'] ?? null) !== 'create' || ! is_array($resolved['create_payload'] ?? null)) {
                    continue;
                }

                $fields = $relation->getFields();
                if ($fields === []) {
                    continue;
                }

                $createData[$key] = ['create' => $resolved['create_payload']];
                foreach ($fields as $field) {
                    $rulePath = "{$key}.create.{$field->key()}";
                    $createRules[$rulePath] = $this->compileFieldRules($field);
                    foreach ($field->getMessages() as $ruleName => $message) {
                        $createMessages[$rulePath.'.'.$ruleName] = $message;
                    }
                }
            } elseif ($relation->kind() === OcrRelation::KIND_BELONGS_TO_MANY) {
                $payloads = $resolved['create_payloads'] ?? null;
                if (! is_array($payloads) || $payloads === []) {
                    continue;
                }

                $fields = $relation->getFields();
                if ($fields === []) {
                    continue;
                }

                $createData[$key] = ['create' => $payloads];
                foreach ($fields as $field) {
                    $rulePath = "{$key}.create.*.{$field->key()}";
                    $createRules[$rulePath] = $this->compileFieldRules($field);
                    foreach ($field->getMessages() as $ruleName => $message) {
                        $createMessages[$rulePath.'.'.$ruleName] = $message;
                    }
                }
            }
        }

        if ($createRules === []) {
            return;
        }

        $validator = Validator::make($createData, $createRules, $createMessages);

        if ($validator->fails()) {
            foreach ($validator->errors()->messages() as $errorKey => $errorMessages) {
                if ($this->shouldSkipPhase2Error($errorKey, $phase1FailedKeys)) {
                    continue;
                }

                foreach ($errorMessages as $message) {
                    $errors[$errorKey][] = $message;
                }
            }
        }
    }

    /**
     * Seed omitted top-level keys from `$existingModel` so partial updates preserve
     * accurate cross-field validation and computed values.
     *
     * @param  array<string, mixed>  $normalizedData
     * @param  array<string, mixed>  $allowedValues
     * @return array<string, mixed>
     */
    private function seedOmittedKeysFromModel(
        OcrTarget $target,
        array $normalizedData,
        array $allowedValues,
        ?Model $existingModel,
    ): array {
        if ($existingModel === null) {
            return $normalizedData;
        }

        $seeded = $normalizedData;

        foreach ($target->getFields() as $key => $field) {
            if (array_key_exists($key, $allowedValues)) {
                continue;
            }

            $value = $existingModel->getAttribute($key);

            if ($value instanceof DateTimeInterface) {
                $value = $field->getType() === 'date'
                    ? $value->format('Y-m-d')
                    : $value->format(DateTimeInterface::ATOM);
            } elseif ($value instanceof BackedEnum) {
                $value = $value->value;
            }

            $seeded[$key] = $value;
        }

        foreach ($target->getRelations() as $key => $relation) {
            if (array_key_exists($key, $allowedValues)) {
                continue;
            }

            if ($relation->kind() === OcrRelation::KIND_BELONGS_TO) {
                $fkName = $key.'_id';
                if (method_exists($existingModel, $key)) {
                    $eloquentRelation = $existingModel->{$key}();
                    if ($eloquentRelation instanceof BelongsTo) {
                        $fkName = $eloquentRelation->getForeignKeyName();
                    }
                }

                $seeded[$key] = $existingModel->getAttribute($fkName);
            } elseif ($existingModel->relationLoaded($key)) {
                $loaded = $existingModel->getRelation($key);
                if ($relation->kind() === OcrRelation::KIND_BELONGS_TO_MANY && $loaded instanceof \Illuminate\Database\Eloquent\Collection) {
                    $ids = [];
                    foreach ($loaded as $item) {
                        if ($item instanceof Model) {
                            $itemKey = $item->getKey();
                            if (is_int($itemKey) || is_string($itemKey)) {
                                $ids[] = $itemKey;
                            }
                        }
                    }
                    $seeded[$key] = $ids;
                } elseif ($loaded instanceof Model) {
                    $seeded[$key] = $loaded->toArray();
                } elseif ($loaded instanceof \Illuminate\Database\Eloquent\Collection) {
                    $seeded[$key] = $loaded->toArray();
                }
            }
        }

        return $seeded;
    }

    /**
     * @param  array<string, mixed>  $normalizedData
     * @param  array<string, list<mixed>>  $relationExistsRules
     * @return array{0: array<string, list<mixed>>, 1: array<string, string>}
     */
    private function buildValidationRulesAndMessages(
        OcrTarget $target,
        array $normalizedData,
        array $relationExistsRules,
        ?Authenticatable $user,
    ): array {
        /** @var array<string, list<mixed>> $rules */
        $rules = [];
        /** @var array<string, string> $messages */
        $messages = [];

        foreach ($target->getFields() as $key => $field) {
            $rules[$key] = $this->compileFieldRules($field);

            foreach ($field->getMessages() as $ruleName => $message) {
                $messages[$key.'.'.$ruleName] = $message;
            }
        }

        foreach ($target->getRelations() as $key => $relation) {
            if ($relation->kind() === OcrRelation::KIND_HAS_ONE) {
                foreach ($relation->getFields() as $field) {
                    $rules[$key.'.'.$field->key()] = $this->compileFieldRules($field);
                    foreach ($field->getMessages() as $ruleName => $message) {
                        $messages[$key.'.'.$field->key().'.'.$ruleName] = $message;
                    }
                }
            } elseif ($relation->kind() === OcrRelation::KIND_HAS_MANY) {
                foreach ($relation->getFields() as $field) {
                    $rules[$key.'.*.'.$field->key()] = $this->compileFieldRules($field);
                    foreach ($field->getMessages() as $ruleName => $message) {
                        $messages[$key.'.*.'.$field->key().'.'.$ruleName] = $message;
                    }
                }
            }
        }

        foreach ($relationExistsRules as $key => $existsList) {
            $rules[$key] = [...($rules[$key] ?? []), ...$existsList];
        }

        foreach ($target->getRules() as $key => $extraRules) {
            $ruleList = is_string($extraRules) ? explode('|', $extraRules) : $extraRules;
            $rules[$key] = [...($rules[$key] ?? []), ...$ruleList];
        }

        $formRequestClass = $target->getFormRequestClass();
        if ($formRequestClass !== null) {
            [$frRules, $frMessages] = $this->extractFormRequestRules(
                $formRequestClass,
                $target,
                $normalizedData,
                $user,
            );

            foreach ($frRules as $key => $frRuleList) {
                $rules[$key] = [...($rules[$key] ?? []), ...$frRuleList];
            }

            foreach ($frMessages as $msgKey => $msgValue) {
                $messages[$msgKey] = $msgValue;
            }
        }

        return [$rules, $messages];
    }

    /**
     * @return list<mixed>
     */
    private function compileFieldRules(OcrField $field): array
    {
        $type = $this->fieldTypes->get($field->getType());
        $compiled = [];

        if ($field->isRequired()) {
            $compiled[] = 'required';
        }

        if ($field->isNullable()) {
            $compiled[] = 'nullable';
        }

        if ($type !== null) {
            foreach ($type->defaultRules($field->getOptions()) as $rule) {
                $compiled[] = $rule;
            }
        }

        foreach ($field->getRules() as $customRule) {
            $compiled[] = $customRule;
        }

        return $compiled;
    }

    /**
     * Instantiate a FormRequest safely without triggering ValidatesWhenResolvedTrait auto-throws.
     *
     * @param  class-string<FormRequest>  $formRequestClass
     * @param  array<string, mixed>  $normalizedData
     * @return array{0: array<string, list<mixed>>, 1: array<string, string>}
     */
    private function extractFormRequestRules(
        string $formRequestClass,
        OcrTarget $target,
        array $normalizedData,
        ?Authenticatable $user,
    ): array {
        $request = new $formRequestClass;
        $request->setContainer(Container::getInstance());
        $request->replace($normalizedData);
        $request->setUserResolver(static fn (): ?Authenticatable => $user);

        $rawRules = method_exists($request, 'rules') ? $request->rules() : [];
        if (! is_array($rawRules)) {
            $rawRules = [];
        }
        $rawMessages = $request->messages();

        $allowedTopLevel = array_flip([...$target->allowedFieldKeys(), ...$target->allowedRelationKeys()]);
        $rules = [];

        foreach ($rawRules as $key => $ruleSet) {
            if (! is_string($key)) {
                continue;
            }

            $rootKey = explode('.', $key, 2)[0];
            if (! array_key_exists($rootKey, $allowedTopLevel)) {
                continue;
            }

            $rules[$key] = is_string($ruleSet)
                ? explode('|', $ruleSet)
                : (is_array($ruleSet) ? array_values($ruleSet) : [$ruleSet]);
        }

        return [$rules, $rawMessages];
    }

    /**
     * @param  list<string>  $phase1FailedKeys
     */
    private function shouldSkipPhase2Error(string $errorKey, array $phase1FailedKeys): bool
    {
        return in_array($errorKey, $phase1FailedKeys, true);
    }

    /**
     * @template TEntry
     *
     * @param  array<string, list<TEntry>>  $bag
     * @param  list<string>  $onlyFields
     * @return array<string, list<TEntry>>
     */
    private function filterByFieldPaths(array $bag, array $onlyFields): array
    {
        $filtered = [];

        foreach ($bag as $key => $entries) {
            foreach ($onlyFields as $allowedPath) {
                $normalized = trim($allowedPath);
                if ($normalized === '') {
                    continue;
                }

                if ($key === $normalized || str_starts_with($key, $normalized.'.')) {
                    $filtered[$key] = $entries;
                    break;
                }
            }
        }

        return $filtered;
    }
}
