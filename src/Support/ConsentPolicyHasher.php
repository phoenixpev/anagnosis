<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Support;

use Phoenixpev\Anagnosis\Data\PrivacyProfile;

/**
 * Computes and verifies deterministic SHA-256 hashes of AI provider consent policies.
 *
 * @api
 */
final class ConsentPolicyHasher
{
    public const int SCHEMA_VERSION = 1;

    public const string DEFAULT_DISCLOSURE_VERSION = '2026-01';

    public static function forProvider(
        string $providerKey,
        PrivacyProfile $profile,
        ?string $defaultPrivacyPolicyUrl = null,
        ?string $disclosureVersion = null,
    ): string {
        $resolvedPolicyUrl = $profile->privacyPolicyUrl
            ?? $defaultPrivacyPolicyUrl
            ?? self::configString('ocr.ai.privacy_policy_url');

        $resolvedDisclosureVersion = $disclosureVersion
            ?? self::configString('ocr.ai.consent_disclosure_version')
            ?? self::DEFAULT_DISCLOSURE_VERSION;

        $payload = [
            'schema_version' => self::SCHEMA_VERSION,
            'provider' => $providerKey,
            'provider_name' => $profile->providerName,
            'locality' => $profile->locality->value,
            'requires_consent' => $profile->requiresConsent,
            'endpoint_region' => $profile->endpointRegion,
            'privacy_policy_url' => $resolvedPolicyUrl,
            'disclosure_version' => $resolvedDisclosureVersion,
        ];

        return hash(
            'sha256',
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }

    public static function verify(
        string $providerKey,
        PrivacyProfile $profile,
        string $providedHash,
        ?string $defaultPrivacyPolicyUrl = null,
        ?string $disclosureVersion = null,
    ): bool {
        if ($providedHash === '') {
            return false;
        }

        $expected = self::forProvider(
            $providerKey,
            $profile,
            $defaultPrivacyPolicyUrl,
            $disclosureVersion,
        );

        return hash_equals($expected, $providedHash);
    }

    private static function configString(string $key): ?string
    {
        if (! function_exists('config')) {
            return null;
        }

        try {
            $value = config($key);
        } catch (\Throwable) {
            return null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }
}
