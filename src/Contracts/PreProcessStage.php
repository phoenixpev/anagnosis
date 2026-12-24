<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Contracts;

use Phoenixpev\Anagnosis\Data\PageImageContext;

/**
 * Contract for image pre-processing pipeline stages executed before OCR.
 *
 * @api
 */
interface PreProcessStage
{
    /**
     * @param  \Closure(PageImageContext): PageImageContext  $next
     */
    public function handle(PageImageContext $context, \Closure $next): PageImageContext;
}
