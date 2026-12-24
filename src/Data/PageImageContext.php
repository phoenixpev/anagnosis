<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Data;

use Phoenixpev\Anagnosis\Enums\OcrProfile;

/**
 * Immutable context passed through each PreProcessStage in the pipeline.
 *
 * @api
 */
final readonly class PageImageContext
{
    /**
     * @param  array<string, mixed>  $overrides
     * @param  list<string>          $appliedStages
     * @param  list<OcrWarning>      $warnings
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public int $pageNumber,
        public string $imagePath,
        public string $mimeType,
        public int $widthPx,
        public int $heightPx,
        public OcrProfile $profile = OcrProfile::Balanced,
        public int $dpi = 300,
        public int $rotationDegrees = 0,
        public array $overrides = [],
        public array $appliedStages = [],
        public array $warnings = [],
        public array $metadata = [],
    ) {}

    public function withImagePath(
        string $imagePath,
        ?int $widthPx = null,
        ?int $heightPx = null,
        ?string $mimeType = null,
    ): self {
        return new self(
            pageNumber: $this->pageNumber,
            imagePath: $imagePath,
            mimeType: $mimeType ?? $this->mimeType,
            widthPx: $widthPx ?? $this->widthPx,
            heightPx: $heightPx ?? $this->heightPx,
            profile: $this->profile,
            dpi: $this->dpi,
            rotationDegrees: $this->rotationDegrees,
            overrides: $this->overrides,
            appliedStages: $this->appliedStages,
            warnings: $this->warnings,
            metadata: $this->metadata,
        );
    }

    /**
     * @param  array<string, mixed>  $metadataPatch
     */
    public function withStage(string $stageName, array $metadataPatch = [], ?int $rotationDegrees = null): self
    {
        return new self(
            pageNumber: $this->pageNumber,
            imagePath: $this->imagePath,
            mimeType: $this->mimeType,
            widthPx: $this->widthPx,
            heightPx: $this->heightPx,
            profile: $this->profile,
            dpi: $this->dpi,
            rotationDegrees: $rotationDegrees ?? $this->rotationDegrees,
            overrides: $this->overrides,
            appliedStages: [...$this->appliedStages, $stageName],
            warnings: $this->warnings,
            metadata: [...$this->metadata, ...$metadataPatch],
        );
    }

    public function withWarning(OcrWarning $warning): self
    {
        return new self(
            pageNumber: $this->pageNumber,
            imagePath: $this->imagePath,
            mimeType: $this->mimeType,
            widthPx: $this->widthPx,
            heightPx: $this->heightPx,
            profile: $this->profile,
            dpi: $this->dpi,
            rotationDegrees: $this->rotationDegrees,
            overrides: $this->overrides,
            appliedStages: $this->appliedStages,
            warnings: [...$this->warnings, $warning],
            metadata: $this->metadata,
        );
    }
}
