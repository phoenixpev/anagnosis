<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets;

use Phoenixpev\Anagnosis\Contracts\FieldTypeRegistry as FieldTypeRegistryContract;

/**
 * Fluent descriptor for a single allowlisted field on an OcrTarget.
 *
 * @api
 */
final class OcrField
{
    private string $label;

    private string $type = 'string';

    private bool $required = false;

    private bool $nullable = true;

    /** @var list<mixed> */
    private array $rules = [];

    /** @var array<string, string> */
    private array $messages = [];

    /** @var array<string, mixed> */
    private array $options = [];

    private bool $sensitive = false;

    private bool $pii = false;

    private mixed $default = null;

    private ?string $help = null;

    private function __construct(
        private readonly string $key,
    ) {
        $this->label = ucwords(str_replace(['_', '-'], ' ', $key));
    }

    public static function make(string $key): self
    {
        return new self($key);
    }

    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    public function type(string $type): self
    {
        $this->type = $type;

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

    /**
     * @param  list<mixed>  $rules
     */
    public function rules(array $rules): self
    {
        $this->rules = array_values($rules);

        return $this;
    }

    /**
     * @param  array<string, string>  $messages
     */
    public function messages(array $messages): self
    {
        $this->messages = $messages;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function options(array $options): self
    {
        $this->options = $options;

        return $this;
    }

    public function sensitive(bool $sensitive = true): self
    {
        $this->sensitive = $sensitive;

        return $this;
    }

    public function pii(bool $pii = true): self
    {
        $this->pii = $pii;

        return $this;
    }

    public function default(mixed $default): self
    {
        $this->default = $default;

        return $this;
    }

    public function help(?string $help): self
    {
        $this->help = $help;

        return $this;
    }

    public function key(): string
    {
        return $this->key;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getType(): string
    {
        return $this->type;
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
     * @return list<mixed>
     */
    public function getRules(): array
    {
        return $this->rules;
    }

    /**
     * @return array<string, string>
     */
    public function getMessages(): array
    {
        return $this->messages;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    public function isSensitive(): bool
    {
        return $this->sensitive;
    }

    public function isPii(): bool
    {
        return $this->pii;
    }

    public function getDefault(): mixed
    {
        return $this->default;
    }

    public function getHelp(): ?string
    {
        return $this->help;
    }

    /**
     * @return array{
     *     key: string,
     *     label: string,
     *     type: string,
     *     required: bool,
     *     nullable: bool,
     *     sensitive: bool,
     *     pii: bool,
     *     default: mixed,
     *     help: ?string,
     *     options: array<string, mixed>,
     *     frontend: array<string, mixed>
     * }
     */
    public function toSchemaArray(?FieldTypeRegistryContract $registry = null): array
    {
        $fieldType = $registry?->get($this->type);

        return [
            'key' => $this->key,
            'label' => $this->label,
            'type' => $this->type,
            'required' => $this->required,
            'nullable' => $this->nullable,
            'sensitive' => $this->sensitive,
            'pii' => $this->pii,
            'default' => $this->default,
            'help' => $this->help,
            'options' => $this->options,
            'frontend' => $fieldType !== null ? $fieldType->describeForFrontend($this->options) : ['type' => $this->type],
        ];
    }
}
