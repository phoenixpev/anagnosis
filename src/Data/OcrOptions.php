<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Enums\PdfTextLayerMode;

/**
 * Immutable per-scan execution options passed to OCR drivers and pipelines.
 *
 * @api
 */
final readonly class OcrOptions
{
    /**
     * @param  list<string>          $languages
     * @param  list<int>             $pageNumbers
     * @param  array<string, mixed>  $preprocessOverrides
     * @param  array<string, mixed>  $customOptions
     */
    public function __construct(
        public OcrProfile $profile = OcrProfile::Balanced,
        public array $languages = ['eng'],
        public PdfTextLayerMode $pdfTextLayerMode = PdfTextLayerMode::Skip,
        public ?string $fixtureKey = null,
        public ?int $maxPages = null,
        public ?int $maxMegapixels = null,
        public ?int $dpi = null,
        public ?int $oem = null,
        public ?int $psm = null,
        public bool $useCache = true,
        public bool $deferred = false,
        public ?string $targetKey = null,
        public ?string $templateId = null,
        public array $pageNumbers = [],
        public ?BoundingBox $region = null,
        public array $preprocessOverrides = [],
        public ?string $userWordsPath = null,
        public ?string $userPatternsPath = null,
        public array $customOptions = [],
    ) {}

    public function cacheKey(): string
    {
        $payload = [
            'profile' => $this->profile->value,
            'languages' => $this->languages,
            'pdf_text_layer_mode' => $this->pdfTextLayerMode->value,
            'dpi' => $this->dpi,
            'oem' => $this->oem,
            'psm' => $this->psm,
            'region' => $this->region?->toArray(),
            'preprocess_overrides' => $this->preprocessOverrides,
            'user_words_path' => $this->userWordsPath,
            'user_patterns_path' => $this->userPatternsPath,
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'profile' => $this->profile->value,
            'languages' => $this->languages,
            'pdf_text_layer_mode' => $this->pdfTextLayerMode->value,
            'fixture_key' => $this->fixtureKey,
            'max_pages' => $this->maxPages,
            'max_megapixels' => $this->maxMegapixels,
            'dpi' => $this->dpi,
            'oem' => $this->oem,
            'psm' => $this->psm,
            'use_cache' => $this->useCache,
            'deferred' => $this->deferred,
            'target_key' => $this->targetKey,
            'template_id' => $this->templateId,
            'page_numbers' => $this->pageNumbers,
            'region' => $this->region?->toArray(),
            'preprocess_overrides' => $this->preprocessOverrides,
            'user_words_path' => $this->userWordsPath,
            'user_patterns_path' => $this->userPatternsPath,
            'custom_options' => $this->customOptions,
        ];
    }
}
