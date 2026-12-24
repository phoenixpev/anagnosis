<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Console\Commands;

use Illuminate\Console\Command;
use Phoenixpev\Anagnosis\Actions\CheckDateTriggersAction;
use Phoenixpev\Anagnosis\Exceptions\OcrException;

/**
 * Evaluates due OCR date triggers idempotently and dispatches trigger events/notifications.
 */
final class CheckDateTriggersCommand extends Command
{
    protected $signature = 'ocr:triggers:check
        {--date= : Evaluate triggers due on or before this date (YYYY-MM-DD or ISO 8601)}
        {--dry-run : Report due triggers without updating fired_at or dispatching events}';

    protected $description = 'Evaluate due OCR date triggers and dispatch trigger events and optional notifications.';

    public function handle(CheckDateTriggersAction $action): int
    {
        $rawDate = $this->option('date');
        $dateOption = is_string($rawDate) && trim($rawDate) !== '' ? trim($rawDate) : null;
        $dryRun = (bool) $this->option('dry-run');

        try {
            $summary = $action->execute(asOfDate: $dateOption, dryRun: $dryRun);
        } catch (OcrException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $prefix = $dryRun ? '[DRY RUN] ' : '';
        $this->components->info(
            "{$prefix}Checked date triggers as of {$summary['as_of']}: {$summary['due']} due, {$summary['fired']} fired, {$summary['skipped']} skipped, {$summary['notification_failures']} notification failure(s).",
        );

        return self::SUCCESS;
    }
}
