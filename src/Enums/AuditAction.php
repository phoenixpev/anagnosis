<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Enums;

/**
 * @api
 */
enum AuditAction: string
{
    case Scan = 'scan';
    case AiAssist = 'ai_assist';
    case TemplateDraft = 'template_draft';
    case Redaction = 'redaction';
    case Commit = 'commit';
    case Undo = 'undo';
    case GdprErase = 'gdpr_erase';
    case GdprExport = 'gdpr_export';
}
