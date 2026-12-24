<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Facades;

use Illuminate\Support\Facades\Facade;
use Phoenixpev\Anagnosis\Contracts\OcrDriver;
use Phoenixpev\Anagnosis\Data\DriverCapabilities;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\OcrManager;
use Phoenixpev\Anagnosis\PendingScan;
use Phoenixpev\Anagnosis\Pipeline\Profiles\ProfileRegistry;

/**
 * Facade for the stateless 'ocr' service binding.
 *
 * @method static PendingScan driver(?string $name = null)
 * @method static OcrDriver resolveDriver(?string $name = null)
 * @method static OcrManager extend(string $driver, \Closure $creator)
 * @method static OcrDriver fake(?OcrDriver $driver = null)
 * @method static OcrManager clearFake()
 * @method static bool isFaked()
 * @method static void flush()
 * @method static string defaultDriver()
 * @method static OcrProfile defaultProfile()
 * @method static ProfileRegistry profiles()
 * @method static list<string> availableDrivers()
 * @method static array<string, array{available: bool, locality: string, requires_consent: bool, unavailable_reason: ?string}> capabilities()
 * @method static array<string, DriverCapabilities> driverCapabilities()
 * @method static list<string> installedLanguages()
 * @method static OcrResult scan(OcrDocumentInput|\Illuminate\Http\UploadedFile|string $input)
 * @method static \Generator<int, \Phoenixpev\Anagnosis\Data\OcrPageResult> scanPages(OcrDocumentInput|\Illuminate\Http\UploadedFile|string $input)
 *
 * @see OcrManager
 *
 * @api
 */
class Ocr extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'ocr';
    }
}
