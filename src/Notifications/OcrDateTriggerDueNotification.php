<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Notifications;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Phoenixpev\Anagnosis\Support\LogRedactor;

/**
 * PII-safe notification dispatched when an OCR date trigger reaches its due date.
 *
 * @api
 */
final class OcrDateTriggerDueNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public readonly string $dueDate;

    /** @var array<string, mixed> */
    public readonly array $metadata;

    /**
     * @param  list<string>|null  $channels
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public readonly string $triggerId,
        public readonly string $fieldKey,
        DateTimeInterface|string $dueDate,
        public readonly int $offsetDays,
        public readonly ?string $documentId = null,
        public readonly ?string $extractionId = null,
        array $metadata = [],
        private readonly ?array $channels = null,
    ) {
        $this->dueDate = $dueDate instanceof DateTimeInterface
            ? $dueDate->format('Y-m-d')
            : trim($dueDate);
        $this->metadata = (new LogRedactor)->redact($metadata);
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        if ($this->channels !== null) {
            return $this->channels;
        }

        return self::resolveChannels('ocr.notifications.date_trigger_channels');
    }

    public function toMail(object $notifiable): MailMessage
    {
        $offsetLabel = $this->offsetDays === 0
            ? 'on due date'
            : sprintf('%d day(s) %s due date', abs($this->offsetDays), $this->offsetDays < 0 ? 'before' : 'after');

        $mail = (new MailMessage)
            ->subject("OCR date trigger due ({$this->fieldKey})")
            ->line("Date trigger {$this->triggerId} fired for field '{$this->fieldKey}'.")
            ->line("Due date: {$this->dueDate} ({$offsetLabel}).");

        if ($this->documentId !== null && $this->documentId !== '') {
            $mail->line("Document ID: {$this->documentId}");
        }

        if ($this->extractionId !== null && $this->extractionId !== '') {
            $mail->line("Extraction ID: {$this->extractionId}");
        }

        return $mail;
    }

    /**
     * @return array{
     *     type: 'ocr_date_trigger_due',
     *     trigger_id: string,
     *     field_key: string,
     *     due_date: string,
     *     offset_days: int,
     *     document_id: ?string,
     *     extraction_id: ?string,
     *     metadata: array<string, mixed>
     * }
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'ocr_date_trigger_due',
            'trigger_id' => $this->triggerId,
            'field_key' => $this->fieldKey,
            'due_date' => $this->dueDate,
            'offset_days' => $this->offsetDays,
            'document_id' => $this->documentId,
            'extraction_id' => $this->extractionId,
            'metadata' => $this->metadata,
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
