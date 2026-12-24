<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

/**
 * Single Server-Sent Event chunk yielded by streaming AI providers.
 *
 * @api
 */
final readonly class AiStreamChunk
{
    /**
     * @param  'meta'|'delta'|'grounding'|'done'|'error'  $event
     * @param  array<string, mixed>                        $data
     */
    public function __construct(
        public string $event,
        public string $text = '',
        public array $data = [],
        public bool $isFinal = false,
    ) {}

    public function toSse(): string
    {
        $payload = $this->data !== [] ? $this->data : ['text' => $this->text];
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return "event: {$this->event}\ndata: {$encoded}\n\n";
    }
}
