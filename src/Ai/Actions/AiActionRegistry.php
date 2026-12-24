<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai\Actions;

use Phoenixpev\Anagnosis\Ai\Actions\BuiltIn\CleanTyposAction;
use Phoenixpev\Anagnosis\Ai\Actions\BuiltIn\ExtractStructuredAction;
use Phoenixpev\Anagnosis\Ai\Actions\BuiltIn\SummarizeAction;
use Phoenixpev\Anagnosis\Ai\Actions\BuiltIn\TranslateAction;
use Phoenixpev\Anagnosis\Data\AiActionDefinition;

/**
 * Registry of built-in and application-defined AI actions.
 *
 * @api
 */
final class AiActionRegistry
{
    /** @var array<string, AiActionDefinition> */
    private array $actions = [];

    public function __construct(bool $registerBuiltIns = true)
    {
        if ($registerBuiltIns) {
            $this->registerBuiltIns();
        }
    }

    public function register(AiActionDefinition $definition): self
    {
        $this->actions[$definition->key] = $definition;

        return $this;
    }

    public function get(string $key): ?AiActionDefinition
    {
        return $this->actions[$key] ?? null;
    }

    public function has(string $key): bool
    {
        return isset($this->actions[$key]);
    }

    public function forget(string $key): self
    {
        unset($this->actions[$key]);

        return $this;
    }

    /**
     * @return array<string, AiActionDefinition>
     */
    public function all(): array
    {
        return $this->actions;
    }

    /**
     * @return list<array{key: string, label: string, default_scope: string, description: string}>
     */
    public function toCapabilitiesArray(): array
    {
        return array_values(array_map(
            static fn (AiActionDefinition $definition): array => $definition->toArray(),
            $this->actions,
        ));
    }

    private function registerBuiltIns(): void
    {
        $this->register((new CleanTyposAction)->definition());
        $this->register((new SummarizeAction)->definition());
        $this->register((new TranslateAction)->definition());
        $this->register((new ExtractStructuredAction)->definition());
    }
}
