<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Contracts;

use Phoenixpev\Anagnosis\Data\AiProviderLimits;
use Phoenixpev\Anagnosis\Data\AiRequest;
use Phoenixpev\Anagnosis\Data\AiResponse;
use Phoenixpev\Anagnosis\Data\AiStreamChunk;
use Phoenixpev\Anagnosis\Data\PrivacyProfile;

/**
 * Contract for opt-in, policy-gated AI providers.
 *
 * @api
 */
interface AiProvider
{
    public function name(): string;

    public function complete(AiRequest $request): AiResponse;

    /**
     * @return \Generator<int, AiStreamChunk>
     */
    public function stream(AiRequest $request): \Generator;

    public function supportsVision(): bool;

    public function supportsStructuredOutput(): bool;

    public function limits(): AiProviderLimits;

    public function privacyProfile(): PrivacyProfile;
}
