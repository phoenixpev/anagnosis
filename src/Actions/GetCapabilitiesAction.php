<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Phoenixpev\Anagnosis\Ai\OcrAiManager;
use Phoenixpev\Anagnosis\OcrManager;
use Phoenixpev\Anagnosis\Targets\OcrTargetRegistry;

/**
 * Builds the canonical GET /ocr/capabilities payload (§3.7A).
 */
final class GetCapabilitiesAction
{
    public function __construct(
        private readonly OcrManager $ocrManager,
        private readonly OcrAiManager $aiManager,
        private readonly OcrTargetRegistry $targetRegistry,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(?Authenticatable $user = null): array
    {
        $workspaceStore = config('ocr.workspace.store', 'cache');

        return [
            'default_driver' => $this->ocrManager->defaultDriver(),
            'default_profile' => $this->ocrManager->defaultProfile()->value,
            'workspace_store' => is_string($workspaceStore) && $workspaceStore === 'database' ? 'database' : 'cache',
            'limits' => [
                'max_file_size_kb' => $this->intConfig('ocr.limits.max_file_size_kb', 25600),
                'max_pdf_pages' => $this->intConfig('ocr.limits.max_pdf_pages', 50),
                'max_image_megapixels' => $this->intConfig('ocr.limits.max_image_megapixels', 50),
            ],
            'drivers' => $this->ocrManager->capabilities(),
            'installed_languages' => $this->ocrManager->installedLanguages(),
            'profiles' => $this->ocrManager->profiles()->names(),
            'ai' => $this->buildAiBlock(),
            'targets' => $this->targetRegistry->summaries($user),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAiBlock(): array
    {
        $activeProvider = $this->aiManager->defaultProviderKey();

        if ($activeProvider === null) {
            return [
                'enabled' => false,
                'active_provider' => null,
                'allow_freeform_prompts' => false,
                'allow_image_context' => false,
                'pseudonymize_pii_default' => false,
                'privacy_profile' => null,
                'consent_policy_hash' => null,
                'actions' => [],
                'providers' => [],
            ];
        }

        try {
            $profile = $this->aiManager->privacyProfile($activeProvider);
            $policyHash = $this->aiManager->consentPolicyHash($activeProvider);
        } catch (\Throwable) {
            return [
                'enabled' => false,
                'active_provider' => null,
                'allow_freeform_prompts' => false,
                'allow_image_context' => false,
                'pseudonymize_pii_default' => false,
                'privacy_profile' => null,
                'consent_policy_hash' => null,
                'actions' => [],
                'providers' => [],
            ];
        }

        return [
            'enabled' => true,
            'active_provider' => $activeProvider,
            'allow_freeform_prompts' => (bool) config('ocr.ai.allow_freeform_prompts', true),
            'allow_image_context' => (bool) config('ocr.ai.allow_image_context', false),
            'pseudonymize_pii_default' => (bool) config('ocr.ai.pseudonymize_pii_default', false),
            'privacy_profile' => $profile?->toArray(),
            'consent_policy_hash' => $policyHash,
            'actions' => $this->aiManager->actions()->toCapabilitiesArray(),
            'providers' => $this->aiManager->availableProviders(),
        ];
    }

    private function intConfig(string $key, int $default): int
    {
        $value = config($key, $default);

        return is_int($value) || is_numeric($value) ? max(1, (int) $value) : $default;
    }
}
