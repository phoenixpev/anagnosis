<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Enums;

/**
 * @api
 */
enum PdfTextLayerMode: string
{
    case Skip = 'skip';
    case Redo = 'redo';
    case Force = 'force';
}
