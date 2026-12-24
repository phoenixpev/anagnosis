<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Contracts;

use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;

/**
 * Hook contract invoked before documents are passed to native PDF/image/OCR binaries.
 *
 * @api
 */
interface AntivirusScanner
{
    /**
     * @throws SecurityViolationException When the file fails malware or policy scanning.
     */
    public function scan(string $localFilePath, string $mimeType): void;
}
