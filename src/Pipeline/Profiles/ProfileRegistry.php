<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline\Profiles;

use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Pipeline\PreProcessors\AutoFlattenStage;
use Phoenixpev\Anagnosis\Pipeline\PreProcessors\BookSpineCurvatureStage;
use Phoenixpev\Anagnosis\Pipeline\PreProcessors\ContrastStage;
use Phoenixpev\Anagnosis\Pipeline\PreProcessors\DeskewStage;
use Phoenixpev\Anagnosis\Pipeline\PreProcessors\DpiNormalizeStage;
use Phoenixpev\Anagnosis\Pipeline\PreProcessors\ExifOrientStage;
use Phoenixpev\Anagnosis\Pipeline\PreProcessors\GrayscaleStage;
use Phoenixpev\Anagnosis\Pipeline\PreProcessors\MegapixelLimitStage;
use Phoenixpev\Anagnosis\Pipeline\PreProcessors\PerspectiveDewarpStage;

/**
 * Registers all 7 canonical OcrProfile presets and instantiates their pre-processing stage chains.
 *
 * @api
 *
 * @phpstan-type ProfileConfig array{
 *     profile: OcrProfile,
 *     label: string,
 *     dpi: int,
 *     psm: int,
 *     oem: int,
 *     stages: list<string>,
 *     contrast_level: float,
 *     sharpen: bool,
 *     max_upscale_factor: float
 * }
 */
final class ProfileRegistry
{
    /** @var array<string, ProfileConfig> */
    private array $profiles = [];

    public function __construct()
    {
        $this->registerDefaults();
    }

    /**
     * @return array<string, ProfileConfig>
     */
    public function all(): array
    {
        return $this->profiles;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->profiles);
    }

    /**
     * @return ProfileConfig
     */
    public function get(OcrProfile|string $profile): array
    {
        $key = $profile instanceof OcrProfile ? $profile->value : $profile;

        return $this->profiles[$key] ?? $this->profiles[OcrProfile::Balanced->value];
    }

    /**
     * @param  ProfileConfig  $config
     */
    public function register(OcrProfile $profile, array $config): self
    {
        $this->profiles[$profile->value] = $config;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return list<PreProcessStage>
     */
    public function resolveStages(OcrProfile|string $profile, array $overrides = []): array
    {
        $config = $this->get($profile);
        $stages = [];

        $overrideDpi = $overrides['dpi'] ?? null;
        $targetDpi = is_int($overrideDpi) || is_numeric($overrideDpi) ? max(72, min(600, (int) $overrideDpi)) : $config['dpi'];

        foreach ($config['stages'] as $stageKey) {
            $stage = match ($stageKey) {
                'exif_orient' => new ExifOrientStage,
                'megapixel_limit' => new MegapixelLimitStage,
                'perspective_dewarp' => new PerspectiveDewarpStage,
                'auto_flatten' => new AutoFlattenStage,
                'book_spine_curvature' => new BookSpineCurvatureStage,
                'deskew' => new DeskewStage,
                'grayscale' => new GrayscaleStage,
                'contrast' => new ContrastStage(
                    contrastLevel: $config['contrast_level'],
                    sharpen: $config['sharpen'],
                ),
                'dpi_normalize' => new DpiNormalizeStage(
                    defaultTargetDpi: $targetDpi,
                    maxUpscaleFactor: $config['max_upscale_factor'],
                ),
                default => null,
            };

            if ($stage !== null) {
                $stages[] = $stage;
            }
        }

        return $stages;
    }

    private function registerDefaults(): void
    {
        $this->profiles = [
            OcrProfile::FastDraft->value => [
                'profile' => OcrProfile::FastDraft,
                'label' => 'Fast Draft',
                'dpi' => 200,
                'psm' => 3,
                'oem' => 3,
                'stages' => ['megapixel_limit', 'exif_orient'],
                'contrast_level' => 0.0,
                'sharpen' => false,
                'max_upscale_factor' => 1.5,
            ],
            OcrProfile::Balanced->value => [
                'profile' => OcrProfile::Balanced,
                'label' => 'Balanced',
                'dpi' => 300,
                'psm' => 3,
                'oem' => 3,
                'stages' => ['megapixel_limit', 'exif_orient', 'dpi_normalize', 'grayscale', 'contrast', 'deskew'],
                'contrast_level' => 1.0,
                'sharpen' => false,
                'max_upscale_factor' => 2.5,
            ],
            OcrProfile::MobilePhoto->value => [
                'profile' => OcrProfile::MobilePhoto,
                'label' => 'Mobile Photo',
                'dpi' => 300,
                'psm' => 3,
                'oem' => 3,
                'stages' => ['megapixel_limit', 'exif_orient', 'perspective_dewarp', 'auto_flatten', 'deskew', 'grayscale', 'contrast', 'dpi_normalize'],
                'contrast_level' => 1.4,
                'sharpen' => true,
                'max_upscale_factor' => 2.5,
            ],
            OcrProfile::ThermalReceipt->value => [
                'profile' => OcrProfile::ThermalReceipt,
                'label' => 'Thermal Print',
                'dpi' => 350,
                'psm' => 6,
                'oem' => 3,
                'stages' => ['megapixel_limit', 'exif_orient', 'dpi_normalize', 'grayscale', 'contrast', 'deskew'],
                'contrast_level' => 2.0,
                'sharpen' => true,
                'max_upscale_factor' => 3.0,
            ],
            OcrProfile::BookPage->value => [
                'profile' => OcrProfile::BookPage,
                'label' => 'Book Page',
                'dpi' => 300,
                'psm' => 3,
                'oem' => 3,
                'stages' => ['megapixel_limit', 'exif_orient', 'perspective_dewarp', 'auto_flatten', 'book_spine_curvature', 'deskew', 'grayscale', 'contrast', 'dpi_normalize'],
                'contrast_level' => 1.1,
                'sharpen' => false,
                'max_upscale_factor' => 2.5,
            ],
            OcrProfile::Screenshot->value => [
                'profile' => OcrProfile::Screenshot,
                'label' => 'Screenshot',
                'dpi' => 300,
                'psm' => 6,
                'oem' => 3,
                'stages' => ['megapixel_limit', 'grayscale', 'contrast'],
                'contrast_level' => 0.5,
                'sharpen' => false,
                'max_upscale_factor' => 2.0,
            ],
            OcrProfile::ArchivalHighAccuracy->value => [
                'profile' => OcrProfile::ArchivalHighAccuracy,
                'label' => 'Archival High Accuracy',
                'dpi' => 400,
                'psm' => 3,
                'oem' => 1,
                'stages' => ['megapixel_limit', 'exif_orient', 'perspective_dewarp', 'auto_flatten', 'deskew', 'dpi_normalize', 'grayscale', 'contrast'],
                'contrast_level' => 1.2,
                'sharpen' => true,
                'max_upscale_factor' => 3.0,
            ],
        ];
    }
}
