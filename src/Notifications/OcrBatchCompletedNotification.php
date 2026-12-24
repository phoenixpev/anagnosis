<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Phoenixpev\Anagnosis\Enums\BatchStatus;

/**
 * PII-safe notification dispatched when an OCR batch finishes processing.
 *
 * @api
 */
final class OcrBatchCompletedNotification extends Notification
{
    public readonly string $status;

    /**
     * @param  list<string>|null  $channels
     */
    public function __construct(
        public readonly string $batchId,
        BatchStatus|string $status,
        public readonly int $totalFiles,
        public readonly int $processedFiles,
        public readonly int $failedFiles,
        public readonly ?string $targetKey = null,
        private readonly ?array $channels = null,
    ) {
        $this->status = $status instanceof BatchStatus ? $status->value : $status;
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        if ($this->channels !== null) {
            return $this->channels;
        }

        return self::resolveChannels('ocr.notifications.batch_completed_channels');
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('OCR batch completed ('.$this->status.')')
            ->line("Batch {$this->batchId} finished with status: {$this->status}.")
            ->line("Processed {$this->processedFiles} of {$this->totalFiles} file(s); {$this->failedFiles} failed.");

        if ($this->targetKey !== null && $this->targetKey !== '') {
            $mail->line("Target: {$this->targetKey}");
        }

        return $mail;
    }

    /**
     * @return array{
     *     type: 'ocr_batch_completed',
     *     batch_id: string,
     *     status: string,
     *     total_files: int,
     *     processed_files: int,
     *     failed_files: int,
     *     target_key: ?string
     * }
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'ocr_batch_completed',
            'batch_id' => $this->batchId,
            'status' => $this->status,
            'total_files' => $this->totalFiles,
            'processed_files' => $this->processedFiles,
            'failed_files' => $this->failedFiles,
            'target_key' => $this->targetKey,
        ];
    }

    /**
     * @return list<string>
     */
    private static function resolveChannels(string $specificConfigKey): array
    {
        if (function_exists('app') && app()->bound('config')) {
            $configured = config($specificConfigKey) ?? config('ocr.notifications.channels');
            if (is_array($configured)) {
                $channels = [];
                foreach ($configured as $channel) {
                    if (is_string($channel) && trim($channel) !== '') {
                        $channels[] = trim($channel);
                    }
                }
                if ($channels !== []) {
                    return $channels;
                }
            }
        }

        return ['database'];
    }
}
