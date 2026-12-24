<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;
use Phoenixpev\Anagnosis\Exceptions\OcrException;

/**
 * Registry of configured and runtime-registered OcrTarget definitions.
 *
 * Keeps class-string and factory definitions separate from explicitly registered instances
 * so container-resolved targets are always resolved fresh and remain safe under Octane.
 *
 * @api
 */
final class OcrTargetRegistry
{
    /** @var array<string, class-string<OcrTarget>|(Closure(): OcrTarget)> */
    private array $definitions = [];

    /** @var array<string, OcrTarget> */
    private array $instances = [];

    /**
     * @param  array<string, OcrTarget|class-string<OcrTarget>|(Closure(): OcrTarget)>  $targets
     */
    public function __construct(array $targets = [])
    {
        foreach ($targets as $key => $target) {
            if ($key !== '') {
                $this->register($key, $target);
            }
        }
    }

    /**
     * @param  OcrTarget|class-string<OcrTarget>|(Closure(): OcrTarget)  $target
     */
    public function register(string $key, OcrTarget|string|Closure $target): void
    {
        if (is_string($target)) {
            if (! is_subclass_of($target, OcrTarget::class)) {
                throw new InvalidArgumentException("Target class '{$target}' must extend ".OcrTarget::class.'.');
            }

            $this->definitions[$key] = $target;
            unset($this->instances[$key]);

            return;
        }

        if ($target instanceof Closure) {
            $this->definitions[$key] = $target;
            unset($this->instances[$key]);

            return;
        }

        unset($this->definitions[$key]);
        $this->instances[$key] = $target;
    }

    public function registerTarget(OcrTarget $target): void
    {
        unset($this->definitions[$target->key()]);
        $this->instances[$target->key()] = $target;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->instances) || array_key_exists($key, $this->definitions);
    }

    public function get(string $key): ?OcrTarget
    {
        if (array_key_exists($key, $this->instances)) {
            return $this->instances[$key];
        }

        if (! array_key_exists($key, $this->definitions)) {
            return null;
        }

        $definition = $this->definitions[$key];
        $resolved = $definition instanceof Closure
            ? $definition()
            : Container::getInstance()->make($definition);

        if (! $resolved instanceof OcrTarget) {
            throw new InvalidArgumentException("Resolved target '{$key}' must be an instance of ".OcrTarget::class.'.');
        }

        return $resolved;
    }

    public function getOrFail(string $key): OcrTarget
    {
        $target = $this->get($key);

        if ($target === null) {
            throw new OcrException(
                message: "OCR target '{$key}' is not registered.",
                errorCode: 'target_not_found',
                httpStatus: 404,
                context: ['target_key' => $key],
            );
        }

        return $target;
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_values(array_unique([
            ...array_keys($this->definitions),
            ...array_keys($this->instances),
        ]));
    }

    /**
     * @return array<string, OcrTarget>
     */
    public function all(): array
    {
        $resolved = [];

        foreach ($this->keys() as $key) {
            $target = $this->get($key);
            if ($target !== null) {
                $resolved[$key] = $target;
            }
        }

        return $resolved;
    }

    /**
     * Retain registered target definitions and boot-time instances across Octane flush cycles.
     *
     * Class-string and factory definitions are never cached and are always resolved fresh per
     * lookup, while explicitly registered instances (such as inline OcrTarget::make() definitions)
     * persist for the lifetime of the registry.
     */
    public function flush(): void {}

    /**
     * Return allowlisted capability summaries for GET /ocr/capabilities.
     *
     * @return list<array{key: string, label: string, can_create: bool}>
     */
    public function summaries(?Authenticatable $user = null): array
    {
        $summaries = [];

        foreach ($this->all() as $key => $target) {
            $summaries[] = [
                'key' => $key,
                'label' => $target->getLabel(),
                'can_create' => $target->isAuthorized($user, null, 'create'),
            ];
        }

        return $summaries;
    }
}
