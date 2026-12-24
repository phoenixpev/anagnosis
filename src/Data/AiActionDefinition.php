<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

use Phoenixpev\Anagnosis\Enums\ContextScope;

/**
 * @api
 */
final readonly class AiActionDefinition
{
    public function __construct(
        public string $key,
        public string $label,
        public ContextScope $defaultScope,
        public string $description,
        public ?string $systemPrompt = null,
        public bool $expectsStructuredOutput = false,
    ) {}

    /**
     * @return array{key: string, label: string, default_scope: string, description: string}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'default_scope' => $this->defaultScope->value,
            'description' => $this->description,
        ];
    }
}
