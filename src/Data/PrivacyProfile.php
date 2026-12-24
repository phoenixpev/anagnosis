<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

use Phoenixpev\Anagnosis\Enums\DataLocality;

/**
 * Declarative privacy classification for OCR drivers and AI providers.
 *
 * @api
 */
final readonly class PrivacyProfile
{
    public function __construct(
        public string $providerName,
        public DataLocality $locality,
        public bool $requiresConsent,
        public ?string $endpointRegion = null,
        public ?string $privacyPolicyUrl = null,
        public ?string $pricingHint = null,
    ) {}

    public static function browser(string $providerName = 'Browser On-Device'): self
    {
        return new self(
            providerName: $providerName,
            locality: DataLocality::Browser,
            requiresConsent: false,
            endpointRegion: 'Browser (On-Device)',
        );
    }

    public static function localServer(string $providerName = 'Local Server'): self
    {
        return new self(
            providerName: $providerName,
            locality: DataLocality::LocalServer,
            requiresConsent: false,
            endpointRegion: 'Local Server',
        );
    }

    /**
     * Ensure fallback never weakens locality trust or silently introduces a consent requirement.
     */
    public function canFallbackTo(self $fallback): bool
    {
        if ($fallback->locality->trustRank() > $this->locality->trustRank()) {
            return false;
        }

        if ($fallback->requiresConsent && ! $this->requiresConsent) {
            return false;
        }

        return true;
    }

    /**
     * @return array{provider_name: string, locality: string, requires_consent: bool, endpoint_region: ?string, privacy_policy_url: ?string, pricing_hint: ?string}
     */
    public function toArray(): array
    {
        return [
            'provider_name' => $this->providerName,
            'locality' => $this->locality->value,
            'requires_consent' => $this->requiresConsent,
            'endpoint_region' => $this->endpointRegion,
            'privacy_policy_url' => $this->privacyPolicyUrl,
            'pricing_hint' => $this->pricingHint,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $localityValue = is_string($data['locality'] ?? null)
            ? $data['locality']
            : DataLocality::LocalServer->value;
        $locality = DataLocality::from($localityValue);

        $requiresConsent = isset($data['requires_consent'])
            ? (bool) $data['requires_consent']
            : $locality->defaultRequiresConsent();

        return new self(
            providerName: is_string($data['provider_name'] ?? null) ? $data['provider_name'] : $locality->value,
            locality: $locality,
            requiresConsent: $requiresConsent,
            endpointRegion: is_string($data['endpoint_region'] ?? null) ? $data['endpoint_region'] : null,
            privacyPolicyUrl: is_string($data['privacy_policy_url'] ?? null) ? $data['privacy_policy_url'] : null,
            pricingHint: is_string($data['pricing_hint'] ?? null) ? $data['pricing_hint'] : null,
        );
    }
}
