<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Enums;

/**
 * @api
 */
enum TemplateMode: string
{
    case Standard = 'standard';
    case PerPage = 'per_page';
    case ClassificationOnly = 'classification_only';
}
