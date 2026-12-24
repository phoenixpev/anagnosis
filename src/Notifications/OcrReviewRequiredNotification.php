<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * PII-safe notification dispatched when an OCR extraction requires human review.
 *
 * Only identifiers, target keys, confidence metrics, and error/warning counts are
 * emitted — never raw OCR text, filenames, or extracted field values.
 *
 * @api
 */
final class OcrReviewRequiredNotification extends Notification
{
    /**
     * @param  list<string>|null  $channels
     */
    public function __construct(
        public readonly string $extractionId,
        public readonly string $documentId,
        public readonly ?string $targetKey = null,
        public readonly ?string $batchId = null,
        public readonly ?float $averageConfidence = null,
        public readonly int $validationErrorCount = 0,
        public readonly int $warningCount = 0,
        private readonly ?array $channels = null,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        if ($this->channels !== null) {
            return $this->channels;
        }

        return self::resolveChannels('ocr.notifications.review_required_channels');
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('OCR extraction requires review')
            ->line("Extraction {$this->extractionId} (document {$this->documentId}) requires manual review.")
            ->line("Validation errors: {$this->validationErrorCount}; soft warnings: {$this->warningCount}.");

        if ($this->averageConfidence !== null && is_finite($this->averageConfidence)) {
            $pct = rtrim(rtrim(number_format(max(0.0, min(1.0, $this->averageConfidence)) * 100.0, 1, '.', ''), '0'), '.');
            $mail->line("Average confidence: {$pct}%");
        }

        if ($this->targetKey !== null && $this->targetKey !== '') {
            $mail->line("Target: {$this->targetKey}");
        }

        return $mail;
    }

    /**
     * @return array{
     *     type: 'ocr_review_required',
     *     extraction_id: string,
     *     document_id: string,
     *     target_key: ?string,
     *     batch_id: ?string,
     *     average_confidence: ?float,
     *     validation_error_count: int,
     *     warning_count: int
     * }
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'ocr_review_required',
            'extraction_id' => $this->extractionId,
            'document_id' => $this->documentId,
            'target_key' => $this->targetKey,
            'batch_id' => $this->batchId,
            'average_confidence' => $this->averageConfidence !== null && is_finite($this->averageConfidence)
                ? round($this->averageConfidence, 4)
                : null,
            'validation_error_count' => $this->validationErrorCount,
            'warning_count' => $this->warningCount,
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
