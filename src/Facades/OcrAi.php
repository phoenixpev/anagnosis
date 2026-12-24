<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Facades;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;
use Phoenixpev\Anagnosis\Ai\Actions\AiActionRegistry;
use Phoenixpev\Anagnosis\Ai\OcrAiManager;
use Phoenixpev\Anagnosis\Contracts\AiProvider;
use Phoenixpev\Anagnosis\Data\AiRequest;
use Phoenixpev\Anagnosis\Data\AiResponse;
use Phoenixpev\Anagnosis\Data\AiStreamChunk;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\PrivacyProfile;

/**
 * Facade for the stateless 'ocr.ai' service binding.
 *
 * @method static bool isEnabled(?string $providerKey = null)
 * @method static string|null defaultProviderKey()
 * @method static string|null fallbackProviderKey()
 * @method static AiActionRegistry actions()
 * @method static OcrAiManager extend(string $driver, \Closure(array<string, mixed>, string): AiProvider $creator)
 * @method static AiProvider|null provider(?string $providerKey = null)
 * @method static list<string> availableProviders()
 * @method static PrivacyProfile|null privacyProfile(?string $providerKey = null)
 * @method static string|null consentPolicyHash(?string $providerKey = null)
 * @method static bool canFallback(?string $primaryKey = null, ?string $fallbackKey = null)
 * @method static void assertFallbackAllowed(string $primaryKey, string $fallbackKey)
 * @method static AiResponse run(AiRequest $request, ?string $providerKey = null, array<string, mixed> $consentMeta = [], array<string, mixed> $sensitiveValues = [], ?Authenticatable $user = null, array<int, mixed> $redactionZones = [], ?OcrResult $ocrResult = null, ?string $scanId = null, ?string $fileHash = null, ?Model $owner = null, ?string $ipAddress = null)
 * @method static \Generator<int, AiStreamChunk> stream(AiRequest $request, ?string $providerKey = null, array<string, mixed> $consentMeta = [], array<string, mixed> $sensitiveValues = [], ?Authenticatable $user = null, array<int, mixed> $redactionZones = [], ?OcrResult $ocrResult = null, ?string $scanId = null, ?string $fileHash = null, ?Model $owner = null, ?string $ipAddress = null)
 * @method static void flush()
 *
 * @see OcrAiManager
 */
class OcrAi extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'ocr.ai';
    }
}
