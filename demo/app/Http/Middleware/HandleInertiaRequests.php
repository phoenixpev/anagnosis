<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * @var string
     */
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $sandboxMode = (bool) config('demo.sandbox_mode', true);
        $rawDriver = config('ocr.default', 'fixture');
        $ocrDriver = is_string($rawDriver) && $rawDriver !== '' ? $rawDriver : 'fixture';

        $rawAiDefault = config('ocr.ai.default');
        $aiProvider = is_string($rawAiDefault) && $rawAiDefault !== '' ? $rawAiDefault : null;

        $samples = $this->resolveSamples();

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user instanceof User ? [
                    'id' => (int) $user->getKey(),
                    'name' => (string) $user->name,
                    'email' => (string) $user->email,
                ] : null,
            ],
            'demoState' => [
                'ocrDriver' => $ocrDriver,
                'availableOcrDrivers' => DemoRuntimeSettingsMiddleware::ALLOWED_OCR_DRIVERS,
                'aiProvider' => $aiProvider,
                'availableAiProviders' => $this->resolveAiProviders($sandboxMode),
                'sandboxMode' => $sandboxMode,
                'sampleCount' => count($samples),
                'samples' => $samples,
            ],
            'capabilities' => [
                'defaultDriver' => $ocrDriver,
                'defaultProfile' => (string) config('ocr.default_profile', 'balanced'),
                'aiEnabled' => $aiProvider !== null,
                'aiDefault' => $aiProvider,
            ],
            'flash' => [
                'success' => fn (): ?string => $this->readFlash($request, 'success'),
                'error' => fn (): ?string => $this->readFlash($request, 'error'),
            ],
        ];
    }

    /**
     * @return list<array{key: string, label: string, locality: 'browser'|'local_server'|'self_hosted'|'external', requiresConsent: bool, available: bool}>
     */
    private function resolveAiProviders(bool $sandboxMode): array
    {
        return [
            [
                'key' => 'fake',
                'label' => 'Mock External AI (Sandbox)',
                'locality' => 'external',
                'requiresConsent' => true,
                'available' => true,
            ],
            [
                'key' => 'ollama',
                'label' => 'Ollama (Self-Hosted)',
                'locality' => 'self_hosted',
                'requiresConsent' => false,
                'available' => ! $sandboxMode && filled(config('ocr.ai.providers.ollama.base_url')),
            ],
            [
                'key' => 'openai',
                'label' => 'OpenAI',
                'locality' => 'external',
                'requiresConsent' => true,
                'available' => ! $sandboxMode && filled(config('ocr.ai.providers.openai.api_key')),
            ],
            [
                'key' => 'anthropic',
                'label' => 'Anthropic',
                'locality' => 'external',
                'requiresConsent' => true,
                'available' => ! $sandboxMode && filled(config('ocr.ai.providers.anthropic.api_key')),
            ],
            [
                'key' => 'gemini',
                'label' => 'Google Gemini',
                'locality' => 'external',
                'requiresConsent' => true,
                'available' => ! $sandboxMode && filled(config('ocr.ai.providers.gemini.api_key')),
            ],
        ];
    }

    /**
     * @return list<array{id: string, filename: string, title: string, category: string, mimeType: string, description: string}>
     */
    private function resolveSamples(): array
    {
        $configured = config('demo.samples', []);

        if (! is_array($configured)) {
            return [];
        }

        $samples = [];

        foreach ($configured as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $samples[] = [
                'id' => (string) ($entry['id'] ?? ''),
                'filename' => (string) ($entry['filename'] ?? ''),
                'title' => (string) ($entry['title'] ?? ''),
                'category' => (string) ($entry['category'] ?? ''),
                'mimeType' => (string) ($entry['mimeType'] ?? 'application/octet-stream'),
                'description' => (string) ($entry['description'] ?? ''),
            ];
        }

        return $samples;
    }

    private function readFlash(Request $request, string $key): ?string
    {
        if (! $request->hasSession()) {
            return null;
        }

        $value = $request->session()->get($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
