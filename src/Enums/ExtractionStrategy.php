<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Enums;

/**
 * @api
 */
enum ExtractionStrategy: string
{
    case Zone = 'zone';
    case AnchorRelative = 'anchor_relative';
    case Regex = 'regex';
    case Table = 'table';
}
