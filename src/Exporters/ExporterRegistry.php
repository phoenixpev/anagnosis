<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exporters;

use Phoenixpev\Anagnosis\Contracts\OcrExporter;
use Phoenixpev\Anagnosis\Enums\ExportFormat;
use Phoenixpev\Anagnosis\Exceptions\UnsupportedFormatException;

/**
 * Registry mapping ExportFormat enum values to OcrExporter implementations.
 *
 * @api
 */
final class ExporterRegistry
{
    /** @var array<string, OcrExporter> */
    private array $exporters = [];

    public function __construct(bool $registerBuiltIns = true)
    {
        if ($registerBuiltIns) {
            $this->registerBuiltIns();
        }
    }

    public function register(OcrExporter $exporter): void
    {
        $this->exporters[$exporter->format()->value] = $exporter;
    }

    public function has(ExportFormat|string $format): bool
    {
        $key = $format instanceof ExportFormat ? $format->value : $format;

        return array_key_exists($key, $this->exporters);
    }

    public function get(ExportFormat|string $format): ?OcrExporter
    {
        $key = $format instanceof ExportFormat ? $format->value : $format;

        return $this->exporters[$key] ?? null;
    }

    public function getOrFail(ExportFormat|string $format): OcrExporter
    {
        $exporter = $this->get($format);

        if ($exporter === null) {
            $key = $format instanceof ExportFormat ? $format->value : $format;

            throw new UnsupportedFormatException(
                message: "Export format '{$key}' is not registered.",
                context: ['format' => $key],
            );
        }

        return $exporter;
    }

    /**
     * @return array<string, OcrExporter>
     */
    public function all(): array
    {
        return $this->exporters;
    }

    /**
     * @return list<ExportFormat>
     */
    public function formats(): array
    {
        return array_values(array_map(
            static fn (OcrExporter $exporter): ExportFormat => $exporter->format(),
            $this->exporters,
        ));
    }

    private function registerBuiltIns(): void
    {
        $builtIns = [
            new TxtExporter,
            new MdExporter,
            new JsonExporter,
            new CsvExporter,
            new TsvExporter,
            new XlsxExporter,
            new PdfExporter,
            new PdfaExporter,
            new HocrExporter,
            new AltoExporter,
            new PageXmlExporter,
            new VcfExporter,
            new IcsExporter,
            new AuditPdfExporter,
        ];

        foreach ($builtIns as $exporter) {
            $this->register($exporter);
        }
    }
}
