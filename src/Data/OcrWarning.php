<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

/**
 * @api
 */
final readonly class OcrWarning
{
    /**
     * @param  'info'|'warning'|'error'  $severity
     * @param  array<string, mixed>      $context
     */
    public function __construct(
        public string $code,
        public string $message,
        public string $severity = 'warning',
        public ?int $page = null,
        public array $context = [],
    ) {}

    /**
     * @return array{code: string, message: string, severity: 'info'|'warning'|'error', page: ?int, context: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'message' => $this->message,
            'severity' => $this->severity,
            'page' => $this->page,
            'context' => $this->context,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $severityRaw = $data['severity'] ?? 'warning';
        $severity = match ($severityRaw) {
            'info', 'error' => $severityRaw,
            default => 'warning',
        };

        /** @var array<string, mixed> $context */
        $context = [];
        $rawContext = $data['context'] ?? null;
        if (is_array($rawContext)) {
            foreach ($rawContext as $k => $v) {
                if (is_string($k)) {
                    $context[$k] = $v;
                }
            }
        }

        return new self(
            code: is_string($data['code'] ?? null) ? $data['code'] : 'warning',
            message: is_string($data['message'] ?? null) ? $data['message'] : '',
            severity: $severity,
            page: is_int($data['page'] ?? null) ? $data['page'] : null,
            context: $context,
        );
    }
}
