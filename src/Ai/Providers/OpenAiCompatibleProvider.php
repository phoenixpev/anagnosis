<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai\Providers;

use Phoenixpev\Anagnosis\Enums\DataLocality;

/**
 * Configurable OpenAI-compatible HTTP gateway provider (vLLM, LiteLLM, Azure, private endpoints).
 *
 * @api
 */
final class OpenAiCompatibleProvider extends OpenAiProvider
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(#[\SensitiveParameter] array $config = [], string $providerKey = 'openai_compatible')
    {
        parent::__construct(
            config: $config,
            providerKey: $providerKey,
            defaultName: 'OpenAI-Compatible Gateway',
            defaultBaseUrl: '',
            defaultModel: 'default',
            defaultLocality: DataLocality::External,
            defaultRegion: null,
            defaultVision: false,
            defaultStructuredOutput: false,
            apiKeyRequired: false,
        );
    }
}
