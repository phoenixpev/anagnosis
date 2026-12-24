<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Enums;

/**
 * @api
 */
enum PageSourceType: string
{
    case NativePdfText = 'native_pdf_text';
    case OcrImage = 'ocr_image';
    case Acroform = 'acroform';
    case EmbeddedXml = 'embedded_xml';
}
