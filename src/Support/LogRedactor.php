<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Support;

use Phoenixpev\Anagnosis\Data\PiiFinding;

/**
 * Strips raw OCR text, PDF passwords, API keys, base64 images, and PII before logging.
 *
 * @api
 */
final class LogRedactor
{
    public const string REDACTED = '[REDACTED]';

    /**
     * Lowercase normalized context keys whose values must always be replaced.
     *
     * @var list<string>
     */
    private const array SENSITIVE_KEYS = [
        'password',
        'pdf_password',
        'encrypted_pdf_password',
        'api_key',
        'apikey',
        'token',
        'undo_token',
        'consent_token',
        'secret',
        'signing_secret',
        'authorization',
        'authorization_header',
        'bearer',
        'cookie',
        'x_api_key',
        'x_goog_api_key',
        'session_id',
        'ocr_text',
        'raw_text',
        'extracted_text',
        'extracted_markdown',
        'extracted_fields',
        'browser_result',
        'result_payload',
        'document_text',
        'selected_text',
        'text',
        'content',
        'prompt',
        'system_prompt',
        'image',
        'image_base64',
        'base64',
        'sensitive',
        'sensitive_values',
        'pii',
        'mapped_payload',
    ];

    public function __construct(
        private readonly PiiDetector $piiDetector = new PiiDetector,
    ) {}

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $context
     * @return array<TKey, mixed>
     */
    public function redact(array $context): array
    {
        $sanitized = [];

        foreach ($context as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $sanitized[$key] = self::REDACTED;

                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->redact($value);

                continue;
            }

            if (is_string($value)) {
                $sanitized[$key] = $this->redactString($value);

                continue;
            }

            if (is_object($value)) {
                $sanitized[$key] = $this->redactObject($value);

                continue;
            }

            $sanitized[$key] = $value;
        }

        return $sanitized;
    }

    public function redactString(string $value): string
    {
        if ($value === '') {
            return '';
        }

        // Strip inline base64 data URIs.
        $value = (string) preg_replace(
            '/data:[a-z0-9.+\/-]+;base64,[A-Za-z0-9+\/=]+/i',
            '[REDACTED_BASE64]',
            $value,
        );

        // Strip common secret/API-key token formats.
        $value = (string) preg_replace(
            '/\bBearer\s+[A-Za-z0-9._\-~+\/]+=*/i',
            'Bearer '.self::REDACTED,
            $value,
        );

        $value = (string) preg_replace(
            '/\b(x-api-key|x-goog-api-key)(\s*[:=]\s*)(?:"[^"]*"|\'[^\']*\'|[^\s,;"\'}]+)/i',
            '$1$2'.self::REDACTED,
            $value,
        );

        $value = (string) preg_replace(
            '/([?&](?:key|api_key|apikey|token|access_token)=)[^&\s"\'<>]+/i',
            '$1'.self::REDACTED,
            $value,
        );

        $value = (string) preg_replace(
            '/\b(?:sk-ant-[A-Za-z0-9_\-]{12,}|sk-[A-Za-z0-9_\-]{16,}|AIza[A-Za-z0-9_\-]{20,})\b/',
            self::REDACTED,
            $value,
        );

        // Replace detected PII spans from right to left so offsets stay valid.
        $findings = $this->piiDetector->detect($value);

        if ($findings === []) {
            return $value;
        }

        usort(
            $findings,
            static fn (PiiFinding $a, PiiFinding $b): int => $b->startOffset <=> $a->startOffset,
        );

        foreach ($findings as $finding) {
            $prefix = mb_substr($value, 0, $finding->startOffset, 'UTF-8');
            $suffix = mb_substr($value, $finding->endOffset, null, 'UTF-8');
            $value = $prefix.'[REDACTED_'.strtoupper($finding->type).']'.$suffix;
        }

        return $value;
    }

    private function redactObject(object $value): string|int
    {
        if ($value instanceof \BackedEnum) {
            return is_string($value->value) ? $this->redactString($value->value) : $value->value;
        }

        if ($value instanceof \UnitEnum) {
            return $value->name;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }

        if ($value instanceof \Throwable) {
            return '[OBJECT:'.$value::class.']';
        }

        if ($value instanceof \Stringable) {
            return $this->redactString((string) $value);
        }

        return '[OBJECT:'.$value::class.']';
    }

    private function isSensitiveKey(string $key): bool
    {
        $snake = (string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $key);
        $snake = (string) preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1_$2', $snake);
        $normalized = strtolower((string) preg_replace('/[\-\s]+/', '_', $snake));

        return in_array($normalized, self::SENSITIVE_KEYS, true);
    }
}
