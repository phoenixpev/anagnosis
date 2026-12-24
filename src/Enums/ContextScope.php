<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Enums;

/**
 * @api
 */
enum ContextScope: string
{
    case TextOnly = 'text_only';
    case SelectedExcerpt = 'selected_excerpt';
    case ImageAndText = 'image_and_text';
}
