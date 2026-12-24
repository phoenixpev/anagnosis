<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;
use Phoenixpev\Anagnosis\Exceptions\OcrException;

/**
 * Registry of configured and runtime-registered OcrTarget definitions.
 *
 * @api
 */
final class OcrTargetRegistry
{
    /** @var array<string, OcrTarget|class-string<OcrTarget>> */
    private array $targets = [];

    /**
     * @param  array<string, OcrTarget|class-string<OcrTarget>>  $targets
     */
    public function __construct(array $targets = [])
    {
        foreach ($targets as $key => $target) {
            if (is_string($key) && $key !== '') {
                $this->register($key, $target);
            }
        }
    }

    /**
     * @param  OcrTarget|class-string<OcrTarget>  $target
     */
    public function register(string $key, OcrTarget|string $target): void
    {
        if (is_string($target) && ! is_subclass_of($target, OcrTarget::class)) {
            throw new InvalidArgumentException("Target class '{$target}' must extend ".OcrTarget::class.'.');
        }

        $this->targets[$key] = $target;
    }

    public function registerTarget(OcrTarget $target): void
    {
        $this->targets[$target->key()] = $target;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->targets);
    }

    public function get(string $key): ?OcrTarget
    {
        if (! array_key_exists($key, $this->targets)) {
            return null;
        }

        $entry = $this->targets[$key];

        if ($entry instanceof OcrTarget) {
            return $entry;
        }

        $container = Container::getInstance();
        $resolved = $container->make($entry);

        if (! $resolved instanceof OcrTarget) {
            throw new InvalidArgumentException("Resolved target '{$key}' must be an instance of ".OcrTarget::class.'.');
        }

        $this->targets[$key] = $resolved;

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
        return array_keys($this->targets);
    }

    /**
     * @return array<string, OcrTarget>
     */
    public function all(): array
    {
        $resolved = [];

        foreach (array_keys($this->targets) as $key) {
            $target = $this->get($key);
            if ($target !== null) {
                $resolved[$key] = $target;
            }
        }

        return $resolved;
    }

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
