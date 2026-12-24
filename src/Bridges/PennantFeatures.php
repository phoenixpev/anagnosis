<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Bridges;

/**
 * Optional feature-flag bridge for `laravel/pennant` with zero hard dependencies.
 *
 * Delegates to `Laravel\Pennant\Feature` when installed and booted; otherwise
 * falls back deterministically to `config('ocr.*')` values.
 *
 * @api
 */
final class PennantFeatures
{
    public const string FEATURE_CLASS = 'Laravel\\Pennant\\Feature';

    public const string MANAGER_CLASS = 'Laravel\\Pennant\\FeatureManager';

    public const string TEMPLATES = 'anagnosis.templates';

    public const string TEMPLATE_INHERITANCE = 'anagnosis.template_inheritance';

    public const string TEMPLATE_DRIFT_DETECTION = 'anagnosis.template_drift_detection';

    public const string IMPACT_SIMULATOR = 'anagnosis.impact_simulator';

    public const string AI_ASSIST = 'anagnosis.ai_assist';

    public const string WEBHOOKS = 'anagnosis.webhooks';

    public const string API_ROUTES = 'anagnosis.api_routes';

    public const string BROADCASTING = 'anagnosis.broadcasting';

    public const string CONTAINER_UPLOADS = 'anagnosis.container_uploads';

    public const string BROWSER_WASM = 'anagnosis.browser_wasm';

    public static function isAvailable(): bool
    {
        return class_exists(self::FEATURE_CLASS);
    }

    /**
     * @return list<string>
     */
    public static function allKeys(): array
    {
        return [
            self::TEMPLATES,
            self::TEMPLATE_INHERITANCE,
            self::TEMPLATE_DRIFT_DETECTION,
            self::IMPACT_SIMULATOR,
            self::AI_ASSIST,
            self::WEBHOOKS,
            self::API_ROUTES,
            self::BROADCASTING,
            self::CONTAINER_UPLOADS,
            self::BROWSER_WASM,
        ];
    }

    public static function enabled(string $feature, mixed $scope = null): bool
    {
        if (self::isAvailable() && function_exists('app') && app()->bound(self::MANAGER_CLASS) && self::isFeatureDefined($feature)) {
            if ($scope !== null) {
                $forCallable = [self::FEATURE_CLASS, 'for'];
                if (is_callable($forCallable)) {
                    $interaction = $forCallable($scope);
                    if (is_object($interaction)) {
                        $activeCallable = [$interaction, 'active'];
                        if (is_callable($activeCallable)) {
                            return (bool) $activeCallable($feature);
                        }
                    }
                }
            } else {
                $activeCallable = [self::FEATURE_CLASS, 'active'];
                if (is_callable($activeCallable)) {
                    return (bool) $activeCallable($feature);
                }
            }
        }

        return self::configFallback($feature);
    }

    private static function isFeatureDefined(string $feature): bool
    {
        $definedCallable = [self::FEATURE_CLASS, 'defined'];
        if (! is_callable($definedCallable)) {
            return false;
        }

        try {
            $defined = $definedCallable();
        } catch (\BadMethodCallException) {
            return false;
        }

        return is_array($defined) && in_array($feature, $defined, true);
    }

    public static function disabled(string $feature, mixed $scope = null): bool
    {
        return ! self::enabled($feature, $scope);
    }

    public static function configFallback(string $feature): bool
    {
        if (! function_exists('app') || ! app()->bound('config')) {
            return self::defaultWhenConfigUnavailable($feature);
        }

        return match ($feature) {
            self::AI_ASSIST => self::isNonEmptyString(config('ocr.ai.default')),
            self::WEBHOOKS => (bool) config('ocr.webhooks.enabled', false),
            self::API_ROUTES => (bool) config('ocr.routes.api_enabled', false),
            self::BROADCASTING => (bool) config('ocr.queues.broadcast_events', false),
            self::CONTAINER_UPLOADS => (bool) config('ocr.security.allow_container_uploads', false),
            self::BROWSER_WASM => (bool) config('ocr.drivers.browser_wasm.enabled', true),
            self::TEMPLATES => (bool) config('ocr.features.templates', true),
            self::TEMPLATE_INHERITANCE => (bool) config('ocr.features.template_inheritance', true),
            self::TEMPLATE_DRIFT_DETECTION => (bool) config('ocr.features.template_drift_detection', true),
            self::IMPACT_SIMULATOR => (bool) config('ocr.features.impact_simulator', true),
            default => self::resolveCustomConfigFlag($feature),
        };
    }

    private static function defaultWhenConfigUnavailable(string $feature): bool
    {
        return match ($feature) {
            self::TEMPLATES,
            self::TEMPLATE_INHERITANCE,
            self::TEMPLATE_DRIFT_DETECTION,
            self::IMPACT_SIMULATOR,
            self::BROWSER_WASM => true,
            default => false,
        };
    }

    private static function resolveCustomConfigFlag(string $feature): bool
    {
        $shortKey = str_starts_with($feature, 'anagnosis.')
            ? substr($feature, strlen('anagnosis.'))
            : $feature;

        $featureConfig = config('ocr.features.'.$shortKey);
        if (is_bool($featureConfig)) {
            return $featureConfig;
        }

        $ocrConfig = config('ocr.'.$shortKey);

        return is_bool($ocrConfig) ? $ocrConfig : false;
    }

    private static function isNonEmptyString(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}
