<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Phoenixpev\Anagnosis\Ai\OcrAiManager;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gates AI endpoints at runtime when `routes.ai_enabled` is true but no AI provider is active.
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
        if ($this->aiManager->defaultProviderKey() === null) {
            return response()->json([
                'code' => 'ai_disabled',
                'message' => (string) __('anagnosis::ocr.errors.ai_disabled'),
            ], 404);
        }

        $requested = $request->input('provider');
        $providerKey = is_string($requested) && trim($requested) !== '' ? trim($requested) : null;

        if (! $this->aiManager->isEnabled($providerKey)) {
            return response()->json([
                'code' => 'ai_disabled',
                'message' => (string) __('anagnosis::ocr.errors.ai_disabled'),
            ], 404);
        }

        return $next($request);
    }
}
