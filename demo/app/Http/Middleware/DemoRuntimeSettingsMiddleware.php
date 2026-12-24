<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DemoRuntimeSettingsMiddleware
{
    public const string SESSION_OCR_DRIVER = 'demo.ocr_driver';

    public const string SESSION_AI_PROVIDER = 'demo.ai_provider';

    /**
     * @var list<string>
     */
    public const array ALLOWED_OCR_DRIVERS = [
        'fixture',
        'browser_wasm',
        'tesseract',
        'pdf_native',
    ];

    /**
     * @var list<string>
     */
    public const array ALLOWED_AI_PROVIDERS = [
        'fake',
        'ollama',
        'openai',
        'anthropic',
        'gemini',
    ];

    /**
     * @var list<string>
     */
    public const array SANDBOX_AI_PROVIDERS = [
        'fake',
    ];

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $originalDriver = config('ocr.default');
        $originalAiConfig = config('ocr.ai');
        $originalAiProvider = config('ocr.ai.default');
        $originalAiProviders = config('ocr.ai.providers');
        $hadAllowedAiProviders = is_array($originalAiConfig) && array_key_exists('allowed_providers', $originalAiConfig);
        $originalAllowedAiProviders = $hadAllowedAiProviders ? $originalAiConfig['allowed_providers'] : null;
        $sandboxMode = (bool) config('demo.sandbox_mode', true);

        $effectiveDriver = is_string($originalDriver) && in_array($originalDriver, self::ALLOWED_OCR_DRIVERS, true)
            ? $originalDriver
            : 'fixture';

        $effectiveAiProvider = $this->sanitizeAiProvider($originalAiProvider, $sandboxMode);

        if ($request->hasSession()) {
            $session = $request->session();

            if ($session->has(self::SESSION_OCR_DRIVER)) {
                $sessionDriver = $session->get(self::SESSION_OCR_DRIVER);

                if (is_string($sessionDriver) && in_array($sessionDriver, self::ALLOWED_OCR_DRIVERS, true)) {
                    $effectiveDriver = $sessionDriver;
                }
            }

            if ($session->exists(self::SESSION_AI_PROVIDER)) {
                $effectiveAiProvider = $this->sanitizeAiProvider(
                    $session->get(self::SESSION_AI_PROVIDER),
                    $sandboxMode
                );
            }
        }

        config()->set('ocr.default', $effectiveDriver);
        config()->set('ocr.ai.default', $effectiveAiProvider);

        if ($sandboxMode) {
            config()->set('ocr.ai.providers', $this->pruneAiProviders($originalAiProviders));
            config()->set('ocr.ai.allowed_providers', self::SANDBOX_AI_PROVIDERS);
        }

        try {
            return $next($request);
        } finally {
            config()->set('ocr.default', $originalDriver);
            config()->set('ocr.ai.default', $originalAiProvider);

            if ($sandboxMode) {
                config()->set('ocr.ai.providers', $originalAiProviders);

                if ($hadAllowedAiProviders) {
                    config()->set('ocr.ai.allowed_providers', $originalAllowedAiProviders);
                } else {
                    $currentAiConfig = config('ocr.ai');
                    if (is_array($currentAiConfig)) {
                        unset($currentAiConfig['allowed_providers']);
                        config()->set('ocr.ai', $currentAiConfig);
                    }
                }
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function pruneAiProviders(mixed $providers): array
    {
        if (! is_array($providers)) {
            return [];
        }

        $pruned = [];

        foreach (self::SANDBOX_AI_PROVIDERS as $allowedProvider) {
            if (array_key_exists($allowedProvider, $providers)) {
                $pruned[$allowedProvider] = $providers[$allowedProvider];
            }
        }

        return $pruned;
    }

    private function sanitizeAiProvider(mixed $value, bool $sandboxMode): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        if (! in_array($value, self::ALLOWED_AI_PROVIDERS, true)) {
            return null;
        }

        if ($sandboxMode && ! in_array($value, self::SANDBOX_AI_PROVIDERS, true)) {
            return null;
        }

        return $value;
    }
}
