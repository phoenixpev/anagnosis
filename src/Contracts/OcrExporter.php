<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Contracts;

use Phoenixpev\Anagnosis\Data\ExportArtifact;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Enums\ExportFormat;

/**
 * Contract for serializing OcrResult instances into downloadable document formats.
 *
 * @api
 */
interface OcrExporter
{
    public function format(): ExportFormat;

    public function mimeType(): string;

    public function extension(): string;

    /**
     * @param  array<string, mixed>  $options
     */
    public function export(OcrResult $result, array $options = []): ExportArtifact;
}
