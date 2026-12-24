<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Enums;

/**
 * @api
 */
enum OcrProfile: string
{
    case FastDraft = 'fast_draft';
    case Balanced = 'balanced';
    case MobilePhoto = 'mobile_photo';
    case ThermalReceipt = 'thermal_receipt';
    case BookPage = 'book_page';
    case Screenshot = 'screenshot';
    case ArchivalHighAccuracy = 'archival_high_accuracy';
}
