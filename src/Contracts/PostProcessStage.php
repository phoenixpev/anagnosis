<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Contracts;

use Phoenixpev\Anagnosis\Data\OcrPageResult;

/**
 * Contract for text/layout post-processing pipeline stages executed after OCR.
 *
 * @api
 */
interface PostProcessStage
{
    /**
     * @param  \Closure(OcrPageResult): OcrPageResult  $next
     */
    public function handle(OcrPageResult $page, \Closure $next): OcrPageResult;
}
