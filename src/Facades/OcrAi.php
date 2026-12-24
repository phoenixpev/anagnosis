<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * Facade for the stateless 'ocr.ai' service binding.
 * Typed @method annotations are added when OcrAiManager is wired in Wave 1.
 */
class OcrAi extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'ocr.ai';
    }
}
