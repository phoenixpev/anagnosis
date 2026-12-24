<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Exceptions;

/**
 * Thrown with HTTP 428 when a consent-requiring AI provider is invoked without
 * valid user confirmation and matching policy hash.
 *
 * @api
 */
class AiConsentRequiredException extends OcrException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly string $requiredProvider,
        public readonly string $consentPolicyHash,
        string $message = 'Explicit user consent is required for this provider.',
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            message: $message,
            errorCode: 'ai_consent_required',
            httpStatus: 428,
            context: [
                'required_provider' => $requiredProvider,
                'consent_policy_hash' => $consentPolicyHash,
                ...$context,
            ],
            previous: $previous,
        );
    }

    /**
     * @return array{code: string, message: string, required_provider: string, consent_policy_hash: string}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'required_provider' => $this->requiredProvider,
            'consent_policy_hash' => $this->consentPolicyHash,
        ];
    }
}
