<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Contracts\FieldTypeRegistry as FieldTypeRegistryContract;
use ReflectionMethod;

/**
 * Declarative allowlist schema and persistence contract mapping OCR data to Eloquent models.
 *
 * Host apps may subclass OcrTarget (overriding configure()) or construct one inline via OcrTarget::make('key').
 *
 * @api
 */
abstract class OcrTarget
{
    private string $targetKey;

    private ?string $targetLabel = null;

    /** @var class-string<Model>|null */
    private ?string $modelClass = null;

    private ?string $summaryColumn = null;

    /** @var array<string, OcrField> */
    private array $fields = [];

    /** @var array<string, OcrRelation> */
    private array $relations = [];

    /** @var array<string, Closure(array<string, mixed>, array<string, mixed>): mixed> */
    private array $computedCallbacks = [];

    /** @var array<string, list<mixed>|string> */
    private array $validationRules = [];

    /** @var class-string<FormRequest>|null */
    private ?string $formRequestClass = null;

    /** @var (Closure(?Authenticatable, ?Model, string): bool)|string|bool|null */
    private Closure|string|bool|null $authorizeHandler = null;

    /** @var (Closure(array<string, mixed>, array<string, mixed>): array<string, mixed>)|null */
    private ?Closure $validateAfterCallback = null;

    /** @var (Closure(array<string, mixed>, array<string, mixed>): mixed)|null */
    private ?Closure $persistUsingCallback = null;

    /** @var (Closure(array<string, mixed>, ?Model, ?Authenticatable): (array{model_type: string, model_id: string, summary: ?string, matched_on: string}|null))|list<string>|null */
    private Closure|array|null $duplicateCheckHandler = null;

    private ?string $provenanceColumn = null;

    /** @var bool|(Closure(array<string, mixed>, ?Authenticatable): bool) */
    private bool|Closure $requiresApprovalHandler = false;

    public function __construct(?string $key = null)
    {
        $this->targetKey = $key !== null && $key !== ''
            ? $key
            : self::deriveKeyFromClass(static::class);

        $this->configure();
    }

    /**
     * Create an inline fluent OcrTarget definition without declaring a subclass.
     */
    public static function make(string $key): self
    {
        return new class($key) extends OcrTarget {};
    }

    /**
     * Subclasses override this method to register fields, relations, rules, and callbacks.
     */
    protected function configure(): void {}

    public function key(): string
    {
        return $this->targetKey;
    }

    public function label(string $label): static
    {
        $this->targetLabel = $label;

        return $this;
    }

    public function getLabel(): string
    {
        return $this->targetLabel ?? ucwords(str_replace(['_', '-'], ' ', $this->targetKey));
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    public function model(string $modelClass): static
    {
        $this->modelClass = $modelClass;

        return $this;
    }

    /**
     * @return class-string<Model>|null
     */
    public function getModelClass(): ?string
    {
        return $this->modelClass;
    }

    public function summaryColumn(string $column): static
    {
        $this->summaryColumn = $column;

        return $this;
    }

    public function getSummaryColumn(): ?string
    {
        return $this->summaryColumn;
    }

    /**
     * @param  list<OcrField>  $fields
     */
    public function fields(array $fields): static
    {
        $this->fields = [];

        foreach ($fields as $field) {
            $this->fields[$field->key()] = $field;
        }

        return $this;
    }

    /**
     * @return array<string, OcrField>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    public function field(string $key): ?OcrField
    {
        return $this->fields[$key] ?? null;
    }

    /**
     * @param  list<OcrRelation>  $relations
     */
    public function relations(array $relations): static
    {
        $this->relations = [];

        foreach ($relations as $relation) {
            $this->relations[$relation->key()] = $relation;
        }

        return $this;
    }

    /**
     * @return array<string, OcrRelation>
     */
    public function getRelations(): array
    {
        return $this->relations;
    }

    public function relation(string $key): ?OcrRelation
    {
        return $this->relations[$key] ?? null;
    }

    /**
     * @param  Closure(array<string, mixed>, array<string, mixed>): mixed  $callback
     */
    public function computed(string $key, Closure $callback): static
    {
        $this->computedCallbacks[$key] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure(array<string, mixed>, array<string, mixed>): mixed>
     */
    public function getComputed(): array
    {
        return $this->computedCallbacks;
    }

    /**
     * @param  array<string, list<mixed>|string>  $rules
     */
    public function rules(array $rules): static
    {
        $this->validationRules = $rules;

        return $this;
    }

    /**
     * @return array<string, list<mixed>|string>
     */
    public function getRules(): array
    {
        return $this->validationRules;
    }

    /**
     * @param  class-string<FormRequest>  $formRequestClass
     */
    public function formRequest(string $formRequestClass): static
    {
        $this->formRequestClass = $formRequestClass;

        return $this;
    }

    /**
     * @return class-string<FormRequest>|null
     */
    public function getFormRequestClass(): ?string
    {
        return $this->formRequestClass;
    }

    /**
     * Configure authorization via closure, Gate ability name, or static boolean.
     *
     * @param  (Closure(?Authenticatable, ?Model, string): bool)|string|bool  $handler
     */
    public function authorize(Closure|string|bool $handler): static
    {
        $this->authorizeHandler = $handler;

        return $this;
    }

    public function hasCustomAuthorizeHandler(): bool
    {
        return $this->authorizeHandler !== null && $this->authorizeHandler !== '';
    }

    public function authorizeAbility(): ?string
    {
        return is_string($this->authorizeHandler) && $this->authorizeHandler !== ''
            ? $this->authorizeHandler
            : null;
    }

    public function isAuthorized(?Authenticatable $user, ?Model $existingModel = null, string $ability = 'create'): bool
    {
        if (is_bool($this->authorizeHandler)) {
            return $this->authorizeHandler;
        }

        if ($this->authorizeHandler instanceof Closure) {
            return (bool) ($this->authorizeHandler)($user, $existingModel, $ability);
        }

        $container = Container::getInstance();
        if (! $container->bound(GateContract::class)) {
            return true;
        }

        /** @var GateContract $gate */
        $gate = $container->make(GateContract::class);

        if (is_string($this->authorizeHandler) && $this->authorizeHandler !== '') {
            if ($existingModel === null && $this->modelClass !== null) {
                $policy = $gate->getPolicyFor($this->modelClass);

                if (is_object($policy) && self::policyMethodRequiresModel($policy, $this->authorizeHandler)) {
                    return false;
                }
            }

            $subject = $existingModel ?? $this->modelClass;

            return $subject !== null
                ? $gate->forUser($user)->allows($this->authorizeHandler, $subject)
                : $gate->forUser($user)->allows($this->authorizeHandler);
        }

        if ($this->modelClass === null) {
            return true;
        }

        $subject = $existingModel ?? $this->modelClass;
        $policy = $gate->getPolicyFor($subject);

        if (! is_object($policy)) {
            return true;
        }

        if ($existingModel === null && self::policyMethodRequiresModel($policy, $ability)) {
            return false;
        }

        return $gate->forUser($user)->allows($ability, $subject);
    }

    /**
     * Register cross-field validation returning hard errors and/or soft warnings.
     *
     * @param  Closure(array<string, mixed>, array<string, mixed>): array<string, mixed>  $callback
     */
    public function validateAfter(Closure $callback): static
    {
        $this->validateAfterCallback = $callback;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $parsedData
     * @param  array<string, mixed>  $context
     * @return array{
     *     errors: array<string, list<string>>,
     *     warnings: array<string, list<array{code: string, message: string}>>
     * }
     */
    public function runValidateAfter(array $parsedData, array $context = []): array
    {
        if ($this->validateAfterCallback === null) {
            return ['errors' => [], 'warnings' => []];
        }

        $raw = ($this->validateAfterCallback)($parsedData, $context);

        return [
            'errors' => self::normalizeErrors($raw['errors'] ?? []),
            'warnings' => self::normalizeWarnings($raw['warnings'] ?? []),
        ];
    }

    /**
     * @param  Closure(array<string, mixed>, array<string, mixed>): mixed  $callback
     */
    public function persistUsing(Closure $callback): static
    {
        $this->persistUsingCallback = $callback;

        return $this;
    }

    public function hasCustomPersister(): bool
    {
        return $this->persistUsingCallback !== null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     */
    public function runPersistUsing(array $payload, array $meta = []): mixed
    {
        if ($this->persistUsingCallback === null) {
            throw new \LogicException("No custom persister configured for OcrTarget '{$this->targetKey}'.");
        }

        return ($this->persistUsingCallback)($payload, $meta);
    }

    /**
     * Check for duplicate records before committing. Accepts a callback, column name, or list of columns.
     *
     * @param  (Closure(array<string, mixed>, ?Model, ?Authenticatable): (array{model_type: string, model_id: string, summary: ?string, matched_on: string}|null))|list<string>|string  $check
     */
    public function duplicateCheck(Closure|array|string $check): static
    {
        if (is_string($check)) {
            $this->duplicateCheckHandler = [$check];
        } elseif (is_array($check)) {
            $this->duplicateCheckHandler = array_values(array_filter($check, 'is_string'));
        } else {
            $this->duplicateCheckHandler = $check;
        }

        return $this;
    }

    /**
     * @param  array<string, mixed>  $parsedData
     * @return array{model_type: string, model_id: string, summary: ?string, matched_on: string}|null
     */
    public function checkDuplicate(array $parsedData, ?Model $existingModel = null, ?Authenticatable $user = null): ?array
    {
        if ($this->duplicateCheckHandler === null) {
            return null;
        }

        if ($this->duplicateCheckHandler instanceof Closure) {
            return ($this->duplicateCheckHandler)($parsedData, $existingModel, $user);
        }

        if ($this->modelClass === null || $this->duplicateCheckHandler === []) {
            return null;
        }

        $query = $this->modelClass::query();
        $matchedColumns = [];

        foreach ($this->duplicateCheckHandler as $column) {
            $value = $parsedData[$column] ?? null;

            if ($value === null || $value === '') {
                return null;
            }

            $query->where($column, '=', $value);
            $matchedColumns[] = $column;
        }

        if ($existingModel !== null && $existingModel->getKey() !== null) {
            $query->whereKeyNot($existingModel->getKey());
        }

        $duplicate = $query->first();

        if (! $duplicate instanceof Model) {
            return null;
        }

        $key = $duplicate->getKey();
        $summary = null;

        if ($this->summaryColumn !== null) {
            $rawSummary = $duplicate->getAttribute($this->summaryColumn);
            $summary = is_scalar($rawSummary) ? (string) $rawSummary : null;
        }

        return [
            'model_type' => $duplicate::class,
            'model_id' => is_scalar($key) ? (string) $key : '',
            'summary' => $summary,
            'matched_on' => implode(',', $matchedColumns),
        ];
    }

    public function provenanceColumn(?string $column): static
    {
        $this->provenanceColumn = $column;

        return $this;
    }

    public function getProvenanceColumn(): ?string
    {
        return $this->provenanceColumn;
    }

    /**
     * @param  bool|(Closure(array<string, mixed>, ?Authenticatable): bool)  $requires
     */
    public function requiresApproval(bool|Closure $requires = true): static
    {
        $this->requiresApprovalHandler = $requires;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $parsedData
     */
    public function shouldRequireApproval(array $parsedData, ?Authenticatable $user = null): bool
    {
        if (is_bool($this->requiresApprovalHandler)) {
            return $this->requiresApprovalHandler;
        }

        return (bool) ($this->requiresApprovalHandler)($parsedData, $user);
    }

    /**
     * Returns all allowlisted top-level field keys.
     *
     * @return list<string>
     */
    public function allowedFieldKeys(): array
    {
        return array_keys($this->fields);
    }

    /**
     * Returns all allowlisted top-level relation keys.
     *
     * @return list<string>
     */
    public function allowedRelationKeys(): array
    {
        return array_keys($this->relations);
    }

    /**
     * Returns all field keys marked sensitive (including dot-paths on nested relation fields).
     *
     * @return list<string>
     */
    public function sensitiveFieldKeys(): array
    {
        $keys = [];

        foreach ($this->fields as $field) {
            if ($field->isSensitive()) {
                $keys[] = $field->key();
            }
        }

        foreach ($this->relations as $relation) {
            foreach ($relation->getFields() as $field) {
                if ($field->isSensitive()) {
                    $keys[] = $relation->key().'.'.$field->key();
                }
            }
        }

        return $keys;
    }

    /**
     * Returns all field keys marked PII (including dot-paths on nested relation fields).
     *
     * @return list<string>
     */
    public function piiFieldKeys(): array
    {
        $keys = [];

        foreach ($this->fields as $field) {
            if ($field->isPii()) {
                $keys[] = $field->key();
            }
        }

        foreach ($this->relations as $relation) {
            foreach ($relation->getFields() as $field) {
                if ($field->isPii()) {
                    $keys[] = $relation->key().'.'.$field->key();
                }
            }
        }

        return $keys;
    }

    /**
     * Export an allowlisted JSON schema descriptor suitable for frontend mapping and templates.
     *
     * @return array{
     *     key: string,
     *     label: string,
     *     fields: list<array<string, mixed>>,
     *     relations: list<array<string, mixed>>,
     *     computed_keys: list<string>,
     *     sensitive_fields: list<string>,
     *     pii_fields: list<string>,
     *     provenance_enabled: bool,
     *     requires_approval: bool
     * }
     */
    public function toSchemaArray(?FieldTypeRegistryContract $registry = null): array
    {
        return [
            'key' => $this->targetKey,
            'label' => $this->getLabel(),
            'fields' => array_values(array_map(
                static fn (OcrField $field): array => $field->toSchemaArray($registry),
                $this->fields,
            )),
            'relations' => array_values(array_map(
                static fn (OcrRelation $relation): array => $relation->toSchemaArray($registry),
                $this->relations,
            )),
            'computed_keys' => array_keys($this->computedCallbacks),
            'sensitive_fields' => $this->sensitiveFieldKeys(),
            'pii_fields' => $this->piiFieldKeys(),
            'provenance_enabled' => $this->provenanceColumn !== null && $this->provenanceColumn !== '',
            'requires_approval' => $this->requiresApprovalHandler !== false,
        ];
    }

    private static function policyMethodRequiresModel(object $policy, string $ability): bool
    {
        $method = Str::camel($ability);

        if (! method_exists($policy, $method)) {
            return false;
        }

        $reflection = new ReflectionMethod($policy, $method);

        return $reflection->isPublic() && $reflection->getNumberOfRequiredParameters() >= 2;
    }

    private static function deriveKeyFromClass(string $class): string
    {
        $base = class_basename($class);
        $stripped = preg_replace('/Target$/', '', $base);

        return Str::snake($stripped !== null && $stripped !== '' ? $stripped : $base);
    }

    /**
     * @return array<string, list<string>>
     */
    private static function normalizeErrors(mixed $rawErrors): array
    {
        if (! is_array($rawErrors)) {
            return [];
        }

        $normalized = [];

        foreach ($rawErrors as $field => $messages) {
            if (! is_string($field)) {
                continue;
            }

            if (is_string($messages) && $messages !== '') {
                $normalized[$field] = [$messages];

                continue;
            }

            if (is_array($messages)) {
                $list = [];
                foreach ($messages as $message) {
                    if (is_string($message) && $message !== '') {
                        $list[] = $message;
                    }
                }

                if ($list !== []) {
                    $normalized[$field] = $list;
                }
            }
        }

        return $normalized;
    }

    /**
     * @return array<string, list<array{code: string, message: string}>>
     */
    private static function normalizeWarnings(mixed $rawWarnings): array
    {
        if (! is_array($rawWarnings)) {
            return [];
        }

        $normalized = [];

        foreach ($rawWarnings as $field => $entries) {
            if (! is_string($field)) {
                continue;
            }

            $list = [];

            if (is_string($entries) && $entries !== '') {
                $list[] = ['code' => 'validation_warning', 'message' => $entries];
            } elseif (is_array($entries)) {
                if (isset($entries['message']) && is_string($entries['message'])) {
                    $list[] = [
                        'code' => is_string($entries['code'] ?? null) && $entries['code'] !== '' ? $entries['code'] : 'validation_warning',
                        'message' => $entries['message'],
                    ];
                } else {
                    foreach ($entries as $entry) {
                        if (is_string($entry) && $entry !== '') {
                            $list[] = ['code' => 'validation_warning', 'message' => $entry];
                        } elseif (is_array($entry) && is_string($entry['message'] ?? null) && $entry['message'] !== '') {
                            $list[] = [
                                'code' => is_string($entry['code'] ?? null) && $entry['code'] !== '' ? $entry['code'] : 'validation_warning',
                                'message' => $entry['message'],
                            ];
                        }
                    }
                }
            }

            if ($list !== []) {
                $normalized[$field] = $list;
            }
        }

        return $normalized;
    }
}
