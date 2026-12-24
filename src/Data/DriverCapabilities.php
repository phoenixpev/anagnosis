<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

use Phoenixpev\Anagnosis\Enums\DataLocality;

/**
 * @api
 */
final readonly class DriverCapabilities
{
    /**
     * @param  list<string>  $supportedMimeTypes
     * @param  list<string>  $installedLanguages
     */
    public function __construct(
        public bool $available,
        public DataLocality $locality,
        public bool $requiresConsent = false,
        public ?string $unavailableReason = null,
        public array $supportedMimeTypes = [],
        public array $installedLanguages = [],
        public bool $supportsStreaming = true,
        public bool $supportsRegions = false,
    ) {}

    /**
     * Compact shape returned under GET /ocr/capabilities -> drivers.{name}.
     *
     * @return array{available: bool, locality: string, requires_consent: bool, unavailable_reason: ?string}
     */
    public function toCapabilitySummary(): array
    {
        return [
            'available' => $this->available,
            'locality' => $this->locality->value,
            'requires_consent' => $this->requiresConsent,
            'unavailable_reason' => $this->unavailableReason,
        ];
    }

    /**
     * @return array{
     *     available: bool,
     *     locality: string,
     *     requires_consent: bool,
     *     unavailable_reason: ?string,
     *     supported_mime_types: list<string>,
     *     installed_languages: list<string>,
     *     supports_streaming: bool,
     *     supports_regions: bool
     * }
     */
    public function toArray(): array
    {
        return [
            'available' => $this->available,
            'locality' => $this->locality->value,
            'requires_consent' => $this->requiresConsent,
            'unavailable_reason' => $this->unavailableReason,
            'supported_mime_types' => $this->supportedMimeTypes,
            'installed_languages' => $this->installedLanguages,
            'supports_streaming' => $this->supportsStreaming,
            'supports_regions' => $this->supportsRegions,
        ];
    }
}
