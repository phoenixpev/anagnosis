<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis;

use Illuminate\Container\Container as ActiveContainer;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\UploadedFile;
use Phoenixpev\Anagnosis\Contracts\OcrDriver;
use Phoenixpev\Anagnosis\Data\DriverCapabilities;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Data\OcrOptions;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Drivers\AppleVisionDriver;
use Phoenixpev\Anagnosis\Drivers\BrowserWasmDriver;
use Phoenixpev\Anagnosis\Drivers\FixtureDriver;
use Phoenixpev\Anagnosis\Drivers\PdfNativeDriver;
use Phoenixpev\Anagnosis\Drivers\RemoteHttpDriver;
use Phoenixpev\Anagnosis\Drivers\TesseractDriver;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Pdf\PurePhpPdfInspector;
use Phoenixpev\Anagnosis\Pipeline\PostProcessPipeline;
use Phoenixpev\Anagnosis\Pipeline\PreProcessPipeline;
use Phoenixpev\Anagnosis\Pipeline\Profiles\ProfileRegistry;
use Phoenixpev\Anagnosis\Pipeline\QualityAdvisor;
use Phoenixpev\Anagnosis\Storage\BinaryLocator;
use Phoenixpev\Anagnosis\Storage\DatabaseWorkspaceStore;
use Phoenixpev\Anagnosis\Storage\FileSecurityValidator;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;

/**
 * Stateless, Octane-safe OCR driver manager.
 * driver() returns a new immutable PendingScan instance per call.
 *
 * @api
 */
class OcrManager
{
    /** @var list<string> */
    private const array BUILTIN_DRIVERS = [
        'tesseract',
        'pdf_native',
        'apple_vision',
        'browser_wasm',
        'remote_http',
        'fixture',
    ];

    /** @var array<string, OcrDriver> */
    private array $resolvedDrivers = [];

    /** @var array<string, \Closure(Container, array<string, mixed>): OcrDriver> */
    private array $customCreators = [];

    private ?OcrDriver $fakeDriver = null;

    private readonly BinaryLocator $binaryLocator;

    private readonly ScratchFileManager $scratchFiles;

    private readonly FileSecurityValidator $securityValidator;

    private readonly ProfileRegistry $profileRegistry;

    private readonly PreProcessPipeline $preProcessPipeline;

    private readonly PostProcessPipeline $postProcessPipeline;

    private readonly QualityAdvisor $qualityAdvisor;

    private readonly PurePhpPdfInspector $pdfInspector;

    public function __construct(
        Container $container,
        ?BinaryLocator $binaryLocator = null,
        ?ScratchFileManager $scratchFiles = null,
        ?FileSecurityValidator $securityValidator = null,
        ?ProfileRegistry $profileRegistry = null,
        ?PreProcessPipeline $preProcessPipeline = null,
        ?PostProcessPipeline $postProcessPipeline = null,
        ?QualityAdvisor $qualityAdvisor = null,
        ?PurePhpPdfInspector $pdfInspector = null,
    ) {
        $this->binaryLocator = $binaryLocator ?? new BinaryLocator;
        $this->scratchFiles = $scratchFiles ?? new ScratchFileManager;
        $this->pdfInspector = $pdfInspector ?? new PurePhpPdfInspector;
        $this->securityValidator = $securityValidator ?? new FileSecurityValidator($container, $this->pdfInspector);
        $this->profileRegistry = $profileRegistry ?? new ProfileRegistry;
        $this->preProcessPipeline = $preProcessPipeline ?? new PreProcessPipeline($container, $this->profileRegistry);
        $this->postProcessPipeline = $postProcessPipeline ?? new PostProcessPipeline($container);
        $this->qualityAdvisor = $qualityAdvisor ?? new QualityAdvisor;
    }

    public function driver(?string $name = null): PendingScan
    {
        $resolvedDriver = $this->resolveDriver($name);
        $options = new OcrOptions(
            profile: $this->defaultProfile(),
            languages: $this->defaultLanguages(),
        );

        return new PendingScan(
            driver: $resolvedDriver,
            options: $options,
            securityValidator: $this->securityValidator,
        );
    }

    public function resolveDriver(?string $name = null): OcrDriver
    {
        if ($this->fakeDriver !== null) {
            return $this->fakeDriver;
        }

        $driverName = $name !== null && trim($name) !== '' ? trim($name) : $this->defaultDriver();

        return $this->resolveRealDriver($driverName);
    }

    /**
     * @param  \Closure(Container, array<string, mixed>): OcrDriver  $creator
     */
    public function extend(string $driver, \Closure $creator): self
    {
        $this->customCreators[$driver] = $creator;
        unset($this->resolvedDrivers[$driver]);

        return $this;
    }

    /**
     * Install a fake OCR driver for deterministic testing (hook used by Ocr::fake() in T1.7).
     */
    public function fake(?OcrDriver $driver = null): OcrDriver
    {
        $this->fakeDriver = $driver ?? new FixtureDriver;

        return $this->fakeDriver;
    }

    public function clearFake(): self
    {
        $this->fakeDriver = null;

        return $this;
    }

    public function isFaked(): bool
    {
        return $this->fakeDriver !== null;
    }

    /**
     * Reset cached runtime state between Octane/FrankenPHP/Swoole requests or tests.
     */
    public function flush(): void
    {
        foreach ($this->resolvedDrivers as $driver) {
            if ($driver instanceof TesseractDriver) {
                $driver->flush();
            }
        }

        $this->resolvedDrivers = [];
        $this->fakeDriver = null;
        $this->binaryLocator->flush();

        $container = $this->activeContainer();
        if ($container->resolved(DatabaseWorkspaceStore::class)) {
            $container->make(DatabaseWorkspaceStore::class)->flush();
        }
    }

    public function defaultDriver(): string
    {
        $configured = function_exists('config') ? config('ocr.default', 'tesseract') : 'tesseract';

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : 'tesseract';
    }

    public function defaultProfile(): OcrProfile
    {
        $configured = function_exists('config') ? config('ocr.default_profile', OcrProfile::Balanced->value) : OcrProfile::Balanced->value;

        return is_string($configured)
            ? (OcrProfile::tryFrom($configured) ?? OcrProfile::Balanced)
            : OcrProfile::Balanced;
    }

    public function profiles(): ProfileRegistry
    {
        return $this->profileRegistry;
    }

    /**
     * @return list<string>
     */
    public function availableDrivers(): array
    {
        $available = [];

        foreach ($this->driverCapabilities() as $name => $capabilities) {
            if ($capabilities->available) {
                $available[] = $name;
            }
        }

        return $available;
    }

    /**
     * Compact capability summaries matching GET /ocr/capabilities -> drivers.{name}.
     *
     * @return array<string, array{available: bool, locality: string, requires_consent: bool, unavailable_reason: ?string}>
     */
    public function capabilities(): array
    {
        $summaries = [];

        foreach ($this->driverCapabilities() as $name => $capabilities) {
            $summaries[$name] = $capabilities->toCapabilitySummary();
        }

        return $summaries;
    }

    /**
     * @return array<string, DriverCapabilities>
     */
    public function driverCapabilities(): array
    {
        $names = array_values(array_unique([...self::BUILTIN_DRIVERS, ...array_keys($this->customCreators)]));
        $capabilities = [];

        foreach ($names as $name) {
            $capabilities[$name] = $this->resolveRealDriver($name)->capabilities();
        }

        return $capabilities;
    }

    /**
     * @return list<string>
     */
    public function installedLanguages(): array
    {
        $tesseract = $this->resolveRealDriver('tesseract');
        $languages = $tesseract->capabilities()->installedLanguages;

        return $languages !== [] ? $languages : $this->defaultLanguages();
    }

    private function resolveRealDriver(string $driverName): OcrDriver
    {
        if (isset($this->resolvedDrivers[$driverName])) {
            return $this->resolvedDrivers[$driverName];
        }

        if (isset($this->customCreators[$driverName])) {
            $driverConfig = $this->driverConfig($driverName);
            $driver = ($this->customCreators[$driverName])($this->activeContainer(), $driverConfig);
        } else {
            $driver = $this->createBuiltinDriver($driverName);
        }

        $this->resolvedDrivers[$driverName] = $driver;

        return $driver;
    }

    public function scan(OcrDocumentInput|UploadedFile|string $input): OcrResult
    {
        return $this->driver()->scan($input);
    }

    /**
     * @return \Generator<int, OcrPageResult>
     */
    public function scanPages(OcrDocumentInput|UploadedFile|string $input): \Generator
    {
        foreach ($this->driver()->scanPages($input) as $index => $page) {
            yield $index => $page;
        }
    }

    private function createBuiltinDriver(string $name): OcrDriver
    {
        return match ($name) {
            'tesseract' => new TesseractDriver(
                binaryLocator: $this->binaryLocator,
                scratchFiles: $this->scratchFiles,
                profiles: $this->profileRegistry,
                preProcessPipeline: $this->preProcessPipeline,
                postProcessPipeline: $this->postProcessPipeline,
                qualityAdvisor: $this->qualityAdvisor,
                pdfInspector: $this->pdfInspector,
                cacheFactory: $this->resolveCacheFactory(),
            ),
            'pdf_native' => new PdfNativeDriver(
                binaryLocator: $this->binaryLocator,
                inspector: $this->pdfInspector,
                scratchFiles: $this->scratchFiles,
                fallbackDriver: $this->resolvePdfFallbackDriver(),
            ),
            'apple_vision' => new AppleVisionDriver(
                binaryLocator: $this->binaryLocator,
                scratchFiles: $this->scratchFiles,
            ),
            'browser_wasm' => new BrowserWasmDriver,
            'remote_http' => new RemoteHttpDriver(
                config: $this->driverConfig('remote_http'),
                cacheFactory: $this->resolveCacheFactory(),
            ),
            'fixture' => new FixtureDriver,
            default => throw new \InvalidArgumentException("OCR driver [{$name}] is not supported."),
        };
    }

    private function resolvePdfFallbackDriver(): ?OcrDriver
    {
        $configured = function_exists('config') ? config('ocr.drivers.pdf_native.fallback_driver', 'tesseract') : 'tesseract';
        if (! is_string($configured) || $configured === '' || $configured === 'pdf_native') {
            return null;
        }

        try {
            return $this->resolveRealDriver($configured);
        } catch (\Throwable) {
            return null;
        }
    }

    private function activeContainer(): ActiveContainer
    {
        return ActiveContainer::getInstance();
    }

    private function resolveCacheFactory(): ?CacheFactory
    {
        $container = $this->activeContainer();
        if (! $container->bound(CacheFactory::class)) {
            return null;
        }

        return $container->make(CacheFactory::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function driverConfig(string $driver): array
    {
        if (! function_exists('config')) {
            return [];
        }

        $config = config("ocr.drivers.{$driver}", []);
        if (! is_array($config)) {
            return [];
        }

        $stringKeyed = [];
        foreach ($config as $k => $v) {
            if (is_string($k)) {
                $stringKeyed[$k] = $v;
            }
        }

        return $stringKeyed;
    }

    /**
     * @return list<string>
     */
    private function defaultLanguages(): array
    {
        if (! function_exists('config')) {
            return ['eng'];
        }

        $configured = config('ocr.drivers.tesseract.languages', ['eng']);
        if (! is_array($configured)) {
            return ['eng'];
        }

        $languages = [];
        foreach ($configured as $lang) {
            if (is_string($lang) && trim($lang) !== '') {
                $languages[] = trim($lang);
            }
        }

        return $languages !== [] ? array_values(array_unique($languages)) : ['eng'];
    }
}
