<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

use Phoenixpev\Anagnosis\Enums\DataLocality;

/**
 * @api
 */
final readonly class ExecutionTrace
{
    /**
     * @param  array<string, int|float>  $stageTimingsMs
     */
    public function __construct(
        public string $engine,
        public string $driver,
        public DataLocality $dataLocality,
        public array $stageTimingsMs = [],
        public bool $cacheHit = false,
        public int $retryCount = 0,
    ) {}

    /**
     * @return array{
     *     engine: string,
     *     driver: string,
     *     data_locality: string,
     *     stage_timings_ms: array<string, int|float>,
     *     cache_hit: bool,
     *     retry_count: int
     * }
     */
    public function toArray(): array
    {
        return [
            'engine' => $this->engine,
            'driver' => $this->driver,
            'data_locality' => $this->dataLocality->value,
            'stage_timings_ms' => $this->stageTimingsMs,
            'cache_hit' => $this->cacheHit,
            'retry_count' => $this->retryCount,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $localityValue = is_string($data['data_locality'] ?? null)
            ? $data['data_locality']
            : DataLocality::LocalServer->value;

        $timings = [];
        $rawTimings = $data['stage_timings_ms'] ?? null;
        if (is_array($rawTimings)) {
            foreach ($rawTimings as $stage => $ms) {
                if (is_string($stage) && (is_int($ms) || is_float($ms))) {
                    $timings[$stage] = $ms;
                }
            }
        }

        return new self(
            engine: is_string($data['engine'] ?? null) ? $data['engine'] : 'unknown',
            driver: is_string($data['driver'] ?? null) ? $data['driver'] : 'unknown',
            dataLocality: DataLocality::from($localityValue),
            stageTimingsMs: $timings,
            cacheHit: (bool) ($data['cache_hit'] ?? false),
            retryCount: is_int($data['retry_count'] ?? null) ? $data['retry_count'] : 0,
        );
    }
}
