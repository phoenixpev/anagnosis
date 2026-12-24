<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Contracts;

use Phoenixpev\Anagnosis\Data\DriverCapabilities;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Data\OcrOptions;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\PrivacyProfile;

/**
 * Contract for pluggable OCR extraction drivers.
 *
 * @api
 */
interface OcrDriver
{
    public function name(): string;

    /**
     * Stream page results sequentially to keep peak memory bounded on large documents.
     *
     * @return \Generator<int, OcrPageResult>
     */
    public function scanPages(OcrDocumentInput $input, OcrOptions $options): \Generator;

    public function scan(OcrDocumentInput $input, OcrOptions $options): OcrResult;

    public function capabilities(): DriverCapabilities;

    public function privacyProfile(): PrivacyProfile;
}
