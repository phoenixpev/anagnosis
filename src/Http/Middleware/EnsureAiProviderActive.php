<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Phoenixpev\Anagnosis\Ai\OcrAiManager;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gates AI endpoints at runtime when `routes.ai_enabled` is true but no AI provider is active,
 * and locks HTTP `provider` overrides to `ocr.ai.default` unless explicitly allowlisted.
 */
final class EnsureAiProviderActive
{
    public function __construct(
        private readonly OcrAiManager $aiManager,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $defaultProvider = $this->aiManager->defaultProviderKey();
        if ($defaultProvider === null) {
            return response()->json([
                'code' => 'ai_disabled',
                'message' => (string) __('anagnosis::ocr.errors.ai_disabled'),
            ], 404);
        }

        $requested = $request->input('provider');
        if ($requested !== null && ! is_string($requested)) {
            $this->logDisallowedProvider($defaultProvider, 'non_string');

            return response()->json([
                'code' => 'ai_provider_not_allowed',
                'message' => (string) __('anagnosis::ocr.errors.forbidden'),
            ], 403);
        }

        $providerKey = is_string($requested) && trim($requested) !== '' ? trim($requested) : null;

        if ($providerKey !== null && $providerKey !== $defaultProvider && ! $this->isProviderAllowlisted($providerKey)) {
            $this->logDisallowedProvider($defaultProvider, $providerKey);

            return response()->json([
                'code' => 'ai_provider_not_allowed',
                'message' => (string) __('anagnosis::ocr.errors.forbidden'),
            ], 403);
        }

        if (! $this->aiManager->isEnabled($providerKey)) {
            return response()->json([
                'code' => 'ai_disabled',
                'message' => (string) __('anagnosis::ocr.errors.ai_disabled'),
            ], 404);
        }

        return $next($request);
    }

    private function isProviderAllowlisted(string $providerKey): bool
    {
        $allowed = config('ocr.ai.allowed_providers');
        if (! is_array($allowed)) {
            return false;
        }

        foreach ($allowed as $entry) {
            if (is_string($entry) && trim($entry) === $providerKey) {
                return true;
            }
        }

        return false;
    }

    private function logDisallowedProvider(string $defaultProvider, string $requestedProvider): void
    {
        try {
            $channel = config('ocr.security.log_channel');
            $redactor = new LogRedactor;
            $context = $redactor->redact([
                'default_provider' => $defaultProvider,
                'requested_provider' => $requestedProvider,
                'error_code' => 'ai_provider_not_allowed',
            ]);

            if (is_string($channel) && $channel !== '') {
                Log::channel($channel)->warning('anagnosis.ai_provider_override_denied', $context);
            } else {
                Log::warning('anagnosis.ai_provider_override_denied', $context);
            }
        } catch (\Throwable) {
            // Never let logging failures mask the 403 response.
        }
    }
}
