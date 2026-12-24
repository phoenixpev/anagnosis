<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Enums;

/**
 * @api
 */
enum BatchStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case ReadyForReview = 'ready_for_review';
    case Completed = 'completed';
    case Failed = 'failed';
}
