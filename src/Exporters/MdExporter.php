<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exporters;

use Phoenixpev\Anagnosis\Contracts\OcrExporter;
use Phoenixpev\Anagnosis\Data\ExportArtifact;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Enums\ExportFormat;

/**
 * Markdown exporter with safe YAML frontmatter carrying confidence, driver, and file hash metadata.
 *
 * @api
 */
final class MdExporter implements OcrExporter
{
    public function format(): ExportFormat
    {
        return ExportFormat::Md;
    }

    public function mimeType(): string
    {
        return 'text/markdown; charset=UTF-8';
    }

    public function extension(): string
    {
        return 'md';
    }

    public function export(OcrResult $result, array $options = []): ExportArtifact
    {
        $includeFrontmatter = ($options['frontmatter'] ?? true) !== false;

        $body = $result->markdown !== null && trim($result->markdown) !== ''
            ? $result->markdown
            : ($result->text !== ''
                ? $result->text
                : implode("\n\n", array_map(static fn (OcrPageResult $p): string => $p->text(), $result->pages)));

        $contents = $body;

        if ($includeFrontmatter) {
            $frontmatter = [
                'id' => $result->id,
                'driver' => $result->trace->driver,
                'engine' => $result->trace->engine,
                'data_locality' => $result->trace->dataLocality->value,
                'average_confidence' => round($result->averageConfidence, 4),
                'file_hash' => $result->fileHash,
                'page_count' => count($result->pages),
            ];

            if ($result->templateMatch?->appliedTemplateId !== null) {
                $frontmatter['template_id'] = $result->templateMatch->appliedTemplateId;
            }

            if ($result->templateMatch?->appliedTemplateName !== null) {
                $frontmatter['template_name'] = $result->templateMatch->appliedTemplateName;
            }

            $yamlLines = ['---'];
            foreach ($frontmatter as $key => $value) {
                $yamlLines[] = self::escapeYamlKey($key).': '.self::encodeYamlValue($value);
            }

            if ($result->extractedFields !== []) {
                $yamlLines[] = 'extracted_fields:';
                foreach ($result->extractedFields as $fieldKey => $fieldValue) {
                    $yamlLines[] = '  '.self::escapeYamlKey((string) $fieldKey).': '.self::encodeYamlValue($fieldValue);
                }
            }

            $yamlLines[] = '---';

            $contents = implode("\n", $yamlLines)."\n\n".$body;
        }

        $filename = TxtExporter::buildFilename($result, $this->extension(), $options['filename'] ?? null);

        return new ExportArtifact(
            format: $this->format(),
            filename: $filename,
            mimeType: $this->mimeType(),
            contents: $contents,
            headers: [
                'Content-Type' => $this->mimeType(),
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            ],
        );
    }

    /**
     * Safely quote/escape a scalar or nested value for YAML frontmatter without allowing injection.
     */
    public static function encodeYamlValue(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                return self::quoteYamlString((string) $value);
            }

            return rtrim(rtrim(sprintf('%.6F', $value), '0'), '.') ?: '0';
        }

        if (is_array($value)) {
            return json_encode(
                $value,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        }

        if (is_scalar($value) || (is_object($value) && method_exists($value, '__toString'))) {
            return self::quoteYamlString((string) $value);
        }

        return 'null';
    }

    /**
     * Double-quote and escape YAML strings when unsafe as plain scalars (or always for special/reserved values).
     */
    public static function quoteYamlString(string $value): string
    {
        if ($value === '') {
            return '""';
        }

        $needsQuotes = false;

        // Reserved YAML keywords (booleans, null, merge indicators).
        if (preg_match('/^(?:true|false|null|yes|no|on|off|y|n|~|\.inf|-\.inf|\.nan)$/i', $value) === 1) {
            $needsQuotes = true;
        } elseif (is_numeric($value)) {
            $needsQuotes = true;
        } elseif (trim($value) !== $value) {
            $needsQuotes = true;
        } elseif (str_contains($value, '---') || str_contains($value, '...') || str_contains($value, ': ') || str_ends_with($value, ':') || str_contains($value, ' #')) {
            $needsQuotes = true;
        } elseif (preg_match('/[\r\n\t\x00-\x1F\x7F"\'\\\\\[\]{},&*!|>%@`#?-]/', $value) === 1) {
            $needsQuotes = true;
        }

        if (! $needsQuotes) {
            return $value;
        }

        $escaped = str_replace(
            ['\\', '"', "\n", "\r", "\t", "\0", "\x08", "\x0C"],
            ['\\\\', '\\"', '\\n', '\\r', '\\t', '\\0', '\\b', '\\f'],
            $value,
        );

        // Escape any remaining ASCII control characters as \xHH.
        $escaped = (string) preg_replace_callback(
            '/[\x00-\x1F\x7F]/',
            static fn (array $match): string => sprintf('\\x%02x', ord($match[0])),
            $escaped,
        );

        return '"'.$escaped.'"';
    }

    private static function escapeYamlKey(string $key): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_-]*$/', $key) === 1) {
            return $key;
        }

        return self::quoteYamlString($key);
    }
}
