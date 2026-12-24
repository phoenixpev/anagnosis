<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Enums;

/**
 * @api
 */
enum DataLocality: string
{
    case Browser = 'browser';
    case LocalServer = 'local_server';
    case SelfHosted = 'self_hosted';
    case External = 'external';

    public function trustRank(): int
    {
        return match ($this) {
            self::Browser => 0,
            self::LocalServer => 1,
            self::SelfHosted => 2,
            self::External => 3,
        };
    }

    public function defaultRequiresConsent(): bool
    {
        return match ($this) {
            self::External => true,
            self::Browser, self::LocalServer, self::SelfHosted => false,
        };
    }
}
