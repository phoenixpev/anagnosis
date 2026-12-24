<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai\Privacy;

use Carbon\CarbonImmutable;
use Phoenixpev\Anagnosis\Data\PrivacyProfile;
use Phoenixpev\Anagnosis\Exceptions\AiConsentRequiredException;
use Phoenixpev\Anagnosis\Support\ConsentPolicyHasher;

/**
 * Enforces strict server-side consent verification for providers requiring explicit user approval.
 *
 * @api
 */
final class AiConsentValidator
{
    public function policyHash(string $providerKey, PrivacyProfile $profile): string
    {
        return ConsentPolicyHasher::forProvider($providerKey, $profile);
    }

    /**
     * Validate consent metadata for the resolved AI provider.
     *
     * Returns null when the provider does not require consent, or the verified consent
     * details when consent is required and passes strict checks.
     *
     * @param  array<string, mixed>  $consentMeta
     * @return array{provider: string, policy_hash: string, accepted_at: CarbonImmutable}|null
     *
     * @throws AiConsentRequiredException
     */
    public function validate(string $providerKey, PrivacyProfile $profile, array $consentMeta): ?array
    {
        if (! $profile->requiresConsent) {
            return null;
        }

        $expectedHash = $this->policyHash($providerKey, $profile);

        $confirmed = $consentMeta['ai_consent_confirmed'] ?? false;
        if ($confirmed !== true) {
            throw new AiConsentRequiredException(
                requiredProvider: $providerKey,
                consentPolicyHash: $expectedHash,
                message: 'Explicit user consent is required before sending data to this provider.',
            );
        }

        $providedProvider = $consentMeta['ai_consent_provider'] ?? null;
        if (! is_string($providedProvider) || ! hash_equals($providerKey, $providedProvider)) {
            throw new AiConsentRequiredException(
                requiredProvider: $providerKey,
                consentPolicyHash: $expectedHash,
                message: 'Consent confirmation does not match the active AI provider.',
            );
        }

        $providedHash = $consentMeta['ai_consent_policy_hash'] ?? null;
        if (! is_string($providedHash) || ! ConsentPolicyHasher::verify($providerKey, $profile, $providedHash)) {
            throw new AiConsentRequiredException(
                requiredProvider: $providerKey,
                consentPolicyHash: $expectedHash,
                message: 'Consent policy disclosure hash is missing or outdated.',
            );
        }

        return [
            'provider' => $providerKey,
            'policy_hash' => $expectedHash,
            'accepted_at' => CarbonImmutable::now(),
        ];
    }
}
