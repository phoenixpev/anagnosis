<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Enums;

/**
 * @api
 */
enum ZoneType: string
{
    case Anchor = 'anchor';
    case NegativeAnchor = 'negative_anchor';
    case Field = 'field';
    case RepeatingGroup = 'repeating_group';
    case Redaction = 'redaction';
    case MarginMask = 'margin_mask';
    case Checkbox = 'checkbox';
    case Signature = 'signature';
    case CombField = 'comb_field';
    case ColorBadge = 'color_badge';
    case Barcode = 'barcode';
}
