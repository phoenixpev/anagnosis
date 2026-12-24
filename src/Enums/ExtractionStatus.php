<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Enums;

/**
 * @api
 */
enum ExtractionStatus: string
{
    case Draft = 'draft';
    case NeedsReview = 'needs_review';
    case NeedsClarification = 'needs_clarification';
    case PendingApproval = 'pending_approval';
    case Committed = 'committed';
    case Rejected = 'rejected';
}
