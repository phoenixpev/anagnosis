<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis;

use Illuminate\Support\Facades\Route;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class OcrServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('anagnosis')
            ->hasConfigFile('ocr')
            ->hasTranslations();
    }

    public function packageRegistered(): void
    {
        // Stateless, Octane-safe binding slots; Wave 1 replaces these with OcrManager and OcrAiManager.
        $this->app->singleton('ocr', static fn (): object => new class {});
        $this->app->singleton('ocr.ai', static fn (): object => new class {});
    }

    public function packageBooted(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                dirname(__DIR__).'/config/ocr.php' => config_path('ocr.php'),
            ], 'ocr-config');
        }

        // Tagged opt-in migrations (templates, documents, audit) are registered once created in Wave 1.
        $this->registerRoutes();
    }

    protected function registerRoutes(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        if ((bool) config('ocr.routes.enabled', true)) {
            $prefix = config('ocr.routes.prefix', 'ocr');

            Route::middleware($this->resolveMiddleware('ocr.routes.middleware', ['web', 'auth']))
                ->prefix(is_string($prefix) ? $prefix : 'ocr')
                ->group(dirname(__DIR__).'/routes/web.php');
        }

        if ((bool) config('ocr.routes.api_enabled', false)) {
            $apiPrefix = config('ocr.routes.api_prefix', 'api/ocr');

            Route::middleware($this->resolveMiddleware('ocr.routes.api_middleware', ['api', 'auth:sanctum']))
                ->prefix(is_string($apiPrefix) ? $apiPrefix : 'api/ocr')
                ->group(dirname(__DIR__).'/routes/api.php');
        }
    }

    /**
     * @param  list<string>  $default
     * @return list<string>
     */
    private function resolveMiddleware(string $configKey, array $default): array
    {
        $raw = config($configKey, $default);

        if (! is_array($raw)) {
            return $default;
        }

        return array_values(array_filter($raw, 'is_string'));
    }
}
