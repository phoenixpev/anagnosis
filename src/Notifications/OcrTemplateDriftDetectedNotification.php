<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Phoenixpev\Anagnosis\Events\OcrTemplateDriftDetected;

/**
 * PII-safe notification dispatched when a template's manual override rate crosses
 * the configured drift detection threshold.
 *
 * @api
 */
final class OcrTemplateDriftDetectedNotification extends Notification
{
    /**
     * @param  list<string>  $driftedFields
     * @param  list<string>|null  $channels
     */
    public function __construct(
        public readonly string $templateId,
        public readonly string $templateSlug,
        public readonly float $manualOverrideRate,
        public readonly float $threshold,
        public readonly array $driftedFields = [],
        private readonly ?array $channels = null,
    ) {}

    /**
     * @param  list<string>|null  $channels
     */
    public static function fromEvent(OcrTemplateDriftDetected $event, ?array $channels = null): self
    {
        return new self(
            templateId: $event->templateId,
            templateSlug: $event->templateSlug,
            manualOverrideRate: $event->manualOverrideRate,
            threshold: $event->threshold,
            driftedFields: $event->driftedFields,
            channels: $channels,
        );
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        if ($this->channels !== null) {
            return $this->channels;
        }

        return self::resolveChannels('ocr.notifications.template_drift_channels');
    }

    public function toMail(object $notifiable): MailMessage
    {
        $ratePct = rtrim(rtrim(number_format(max(0.0, min(1.0, $this->manualOverrideRate)) * 100.0, 1, '.', ''), '0'), '.');
        $thresholdPct = rtrim(rtrim(number_format(max(0.0, min(1.0, $this->threshold)) * 100.0, 1, '.', ''), '0'), '.');

        $mail = (new MailMessage)
            ->subject("OCR template drift detected: {$this->templateSlug}")
            ->line("Template '{$this->templateSlug}' reached a {$ratePct}% manual override rate (threshold: {$thresholdPct}%).");

        if ($this->driftedFields !== []) {
            $mail->line('Drifted fields: '.implode(', ', $this->driftedFields));
        }

        return $mail;
    }

    /**
     * @return array{
     *     type: 'ocr_template_drift_detected',
     *     template_id: string,
     *     template_slug: string,
     *     manual_override_rate: float,
     *     threshold: float,
     *     drifted_fields: list<string>
     * }
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'ocr_template_drift_detected',
            'template_id' => $this->templateId,
            'template_slug' => $this->templateSlug,
            'manual_override_rate' => round($this->manualOverrideRate, 4),
            'threshold' => round($this->threshold, 4),
            'drifted_fields' => array_values($this->driftedFields),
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
