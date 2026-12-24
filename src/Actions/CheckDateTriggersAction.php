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
    /**
     * @return array{
     *     as_of: string,
     *     dry_run: bool,
     *     due: int,
     *     fired: int,
     *     skipped: int,
     *     trigger_ids: list<string>
     * }
     */
    public function execute(?string $asOfDate = null, bool $dryRun = false): array
    {
        $cutoff = $this->parseCutoff($asOfDate);

        if (! Schema::connection(OcrSchema::connection())->hasTable('ocr_date_triggers')) {
            return [
                'as_of' => $cutoff->toIso8601String(),
                'dry_run' => $dryRun,
                'due' => 0,
                'fired' => 0,
                'skipped' => 0,
                'trigger_ids' => [],
            ];
        }

        $due = 0;
        $fired = 0;
        $skipped = 0;
        /** @var list<string> $triggerIds */
        $triggerIds = [];

        $query = OcrDateTrigger::query()
            ->whereNull('fired_at')
            ->where('trigger_at', '<=', $cutoff)
            ->orderBy('id');

        if (! $dryRun) {
            $query->with(['extraction:id,committed_model_type,committed_model_id', 'owner']);
        }

        $query->chunkById(100, function ($triggers) use ($dryRun, &$due, &$fired, &$skipped, &$triggerIds): void {
            foreach ($triggers as $trigger) {
                $due++;

                if ($dryRun) {
                    $triggerIds[] = $trigger->id;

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
                $triggerIds[] = $trigger->id;

                $metadata = is_array($trigger->payload) ? $trigger->payload : [];
                $extraction = $trigger->extraction;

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

                $this->notifyOwnerIfSupported($trigger, $metadata);
            }
        }, 'id');

        return [
            'as_of' => $cutoff->toIso8601String(),
            'dry_run' => $dryRun,
            'due' => $due,
            'fired' => $fired,
            'skipped' => $skipped,
            'trigger_ids' => $triggerIds,
        ];
    }

    private function parseCutoff(?string $asOfDate): CarbonImmutable
    {
        if ($asOfDate === null || trim($asOfDate) === '') {
            return CarbonImmutable::now();
        }

        $trimmed = trim($asOfDate);

        try {
            $parsed = CarbonImmutable::parse($trimmed);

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
    private function notifyOwnerIfSupported(OcrDateTrigger $trigger, array $metadata): void
    {
        try {
            $owner = $trigger->owner;
            if (! is_object($owner)) {
                return;
            }

            $notify = [$owner, 'notify'];
            if (! is_callable($notify)) {
                return;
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
        } catch (\Throwable $e) {
            try {
                $channel = config('ocr.security.log_channel');
                $redactor = new LogRedactor;
                $context = $redactor->redact([
                    'trigger_id' => $trigger->id,
                    'exception' => $e::class,
                ]);
                if (is_string($channel) && $channel !== '') {
                    Log::channel($channel)->warning('anagnosis.date_trigger_notification_failed', $context);
                } else {
                    Log::warning('anagnosis.date_trigger_notification_failed', $context);
                }
            } catch (\Throwable) {
                // Never disrupt trigger processing due to notification/logging failures.
            }
        }
    }
}
