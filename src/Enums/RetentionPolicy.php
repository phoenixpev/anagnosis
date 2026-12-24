<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Enums;

/**
 * @api
 */
enum RetentionPolicy: string
{
    case Ephemeral = 'ephemeral';
    case RedactedOnly = 'redacted_only';
    case RetainDays = 'retain_days';
    case Permanent = 'permanent';
}
