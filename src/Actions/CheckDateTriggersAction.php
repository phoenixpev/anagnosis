<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Phoenixpev\Anagnosis\Events\OcrDateTriggerFired;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Models\OcrDateTrigger;
use Phoenixpev\Anagnosis\Notifications\OcrDateTriggerDueNotification;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Phoenixpev\Anagnosis\Support\OcrSchema;

/**
 * Evaluates due `OcrDateTrigger` rows idempotently using an atomic `fired_at IS NULL`
 * update guard, dispatching `OcrDateTriggerFired` and optional due notifications.
 */
final class CheckDateTriggersAction
{
    private const int MAX_RETURNED_TRIGGER_IDS = 1000;

    /**
     * @return array{
     *     as_of: string,
     *     dry_run: bool,
     *     due: int,
     *     fired: int,
     *     skipped: int,
     *     notification_failures: int,
     *     trigger_ids: list<string>
     * }
     */
    public function execute(?string $asOfDate = null, bool $dryRun = false): array
    {
        $cutoff = $this->parseCutoff($asOfDate);

        if (! Schema::connection(OcrSchema::connection())->hasTable('ocr_date_triggers')) {
            $this->logEvent('warning', 'anagnosis.date_triggers_table_missing', [
                'as_of' => $cutoff->toIso8601String(),
                'dry_run' => $dryRun,
            ]);

            return [
                'as_of' => $cutoff->toIso8601String(),
                'dry_run' => $dryRun,
                'due' => 0,
                'fired' => 0,
                'skipped' => 0,
                'notification_failures' => 0,
                'trigger_ids' => [],
            ];
        }

        $due = 0;
        $fired = 0;
        $skipped = 0;
        $notificationFailures = 0;
        /** @var list<string> $triggerIds */
        $triggerIds = [];

        $query = OcrDateTrigger::query()
            ->whereNull('fired_at')
            ->where('trigger_at', '<=', $cutoff)
            ->orderBy('id');

        if ($dryRun) {
            $query->select(['id']);
        } else {
            $query->with(['extraction:id,committed_model_type,committed_model_id', 'owner']);
        }

        $query->chunkById(100, function ($triggers) use ($dryRun, &$due, &$fired, &$skipped, &$notificationFailures, &$triggerIds): void {
            foreach ($triggers as $trigger) {
                $due++;

                if ($dryRun) {
                    if (count($triggerIds) < self::MAX_RETURNED_TRIGGER_IDS) {
                        $triggerIds[] = $trigger->id;
                    }

                    continue;
                }

                $now = CarbonImmutable::now();
                $affected = OcrDateTrigger::query()
                    ->whereKey($trigger->id)
                    ->whereNull('fired_at')
                    ->update([
                        'fired_at' => $now,
                        'updated_at' => $now,
                    ]);

                if ($affected === 0) {
                    $skipped++;

                    continue;
                }

                $fired++;
                if (count($triggerIds) < self::MAX_RETURNED_TRIGGER_IDS) {
                    $triggerIds[] = $trigger->id;
                }

                $metadata = is_array($trigger->payload) ? $trigger->payload : [];
                $extraction = $trigger->extraction;

                try {
                    OcrDateTriggerFired::dispatch(
                        $trigger->id,
                        $trigger->field_key,
                        $trigger->target_date,
                        $trigger->offset_days,
                        $trigger->document_id,
                        $trigger->extraction_id,
                        $extraction?->committed_model_type,
                        $extraction?->committed_model_id,
                        $metadata,
                    );
                } catch (\Throwable $e) {
                    $this->logEvent('error', 'anagnosis.date_trigger_dispatch_failed', [
                        'trigger_id' => $trigger->id,
                        'document_id' => $trigger->document_id,
                        'extraction_id' => $trigger->extraction_id,
                        'field_key' => $trigger->field_key,
                        'exception' => $e::class,
                        'error' => $e->getMessage(),
                    ]);
                }

                if (! $this->notifyOwnerIfSupported($trigger, $metadata)) {
                    $notificationFailures++;
                }
            }
        }, 'id');

        return [
            'as_of' => $cutoff->toIso8601String(),
            'dry_run' => $dryRun,
            'due' => $due,
            'fired' => $fired,
            'skipped' => $skipped,
            'notification_failures' => $notificationFailures,
            'trigger_ids' => $triggerIds,
        ];
    }

    private function parseCutoff(?string $asOfDate): CarbonImmutable
    {
        if ($asOfDate === null || trim($asOfDate) === '') {
            return CarbonImmutable::now();
        }

        $trimmed = trim($asOfDate);
        $tz = CarbonImmutable::now()->getTimezone();

        try {
            $parsed = CarbonImmutable::parse($trimmed, $tz)->setTimezone($tz);

            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1
                ? $parsed->endOfDay()
                : $parsed;
        } catch (\Throwable) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.invalid_date_filter'),
                errorCode: 'invalid_date_filter',
                httpStatus: 422,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function notifyOwnerIfSupported(OcrDateTrigger $trigger, array $metadata): bool
    {
        try {
            if ($trigger->owner_id === null) {
                return true;
            }

            $owner = $trigger->owner;
            if (! is_object($owner)) {
                $this->logEvent('warning', 'anagnosis.date_trigger_owner_missing', [
                    'trigger_id' => $trigger->id,
                    'document_id' => $trigger->document_id,
                    'extraction_id' => $trigger->extraction_id,
                    'field_key' => $trigger->field_key,
                    'owner_type' => $trigger->owner_type,
                ]);

                return true;
            }

            $notify = [$owner, 'notify'];
            if (! is_callable($notify)) {
                $this->logEvent('warning', 'anagnosis.date_trigger_owner_not_notifiable', [
                    'trigger_id' => $trigger->id,
                    'document_id' => $trigger->document_id,
                    'extraction_id' => $trigger->extraction_id,
                    'field_key' => $trigger->field_key,
                    'owner_type' => $trigger->owner_type,
                ]);

                return true;
            }

            $notify(new OcrDateTriggerDueNotification(
                triggerId: $trigger->id,
                fieldKey: $trigger->field_key,
                dueDate: $trigger->target_date,
                offsetDays: $trigger->offset_days,
                documentId: $trigger->document_id,
                extractionId: $trigger->extraction_id,
                metadata: $metadata,
            ));

            return true;
        } catch (\Throwable $e) {
            try {
                report($e);
            } catch (\Throwable) {
                // Never disrupt trigger processing if the exception reporter fails.
            }

            $this->logEvent('error', 'anagnosis.date_trigger_notification_failed', [
                'trigger_id' => $trigger->id,
                'document_id' => $trigger->document_id,
                'extraction_id' => $trigger->extraction_id,
                'field_key' => $trigger->field_key,
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * @param  'warning'|'error'  $level
     * @param  array<string, mixed>  $context
     */
    private function logEvent(string $level, string $event, array $context): void
    {
        try {
            $channel = config('ocr.security.log_channel');
            $redacted = (new LogRedactor)->redact($context);
            if (is_string($channel) && $channel !== '') {
                $level === 'error'
                    ? Log::channel($channel)->error($event, $redacted)
                    : Log::channel($channel)->warning($event, $redacted);
            } else {
                $level === 'error'
                    ? Log::error($event, $redacted)
                    : Log::warning($event, $redacted);
            }
        } catch (\Throwable) {
            // Never disrupt trigger processing due to logging failures.
        }
    }
}
