<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Phoenixpev\Anagnosis\Ai\Actions\AiActionRegistry;
use Phoenixpev\Anagnosis\Ai\OcrAiManager;
use Phoenixpev\Anagnosis\Ai\Privacy\AiConsentValidator;
use Phoenixpev\Anagnosis\Ai\Privacy\AuditLogger;
use Phoenixpev\Anagnosis\Ai\Privacy\SensitivePayloadStripper;
use Phoenixpev\Anagnosis\Console\Commands\DoctorCommand;
use Phoenixpev\Anagnosis\Console\Commands\ExportTemplatesCommand;
use Phoenixpev\Anagnosis\Console\Commands\ImportTemplatesCommand;
use Phoenixpev\Anagnosis\Console\Commands\InstallCommand;
use Phoenixpev\Anagnosis\Console\Commands\MakeOcrAiProviderCommand;
use Phoenixpev\Anagnosis\Console\Commands\MakeOcrDriverCommand;
use Phoenixpev\Anagnosis\Console\Commands\MakeOcrFieldTypeCommand;
use Phoenixpev\Anagnosis\Console\Commands\MakeOcrTargetCommand;
use Phoenixpev\Anagnosis\Console\Commands\PruneCommand;
use Phoenixpev\Anagnosis\Contracts\AuditLogger as AuditLoggerContract;
use Phoenixpev\Anagnosis\Contracts\FieldTypeRegistry as FieldTypeRegistryContract;
use Phoenixpev\Anagnosis\Contracts\TemplateStore;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Exporters\ExporterRegistry;
use Phoenixpev\Anagnosis\Http\Middleware\EnsureAiProviderActive;
use Phoenixpev\Anagnosis\Http\Middleware\VerifyScanOwnership;
use Phoenixpev\Anagnosis\Jobs\ProcessOcrBatch;
use Phoenixpev\Anagnosis\Jobs\ProcessOcrDocument;
use Phoenixpev\Anagnosis\Pdf\PurePhpPdfInspector;
use Phoenixpev\Anagnosis\Pdf\PurePhpSearchablePdfBuilder;
use Phoenixpev\Anagnosis\Pipeline\PostProcessPipeline;
use Phoenixpev\Anagnosis\Pipeline\PreProcessPipeline;
use Phoenixpev\Anagnosis\Pipeline\Profiles\ProfileRegistry;
use Phoenixpev\Anagnosis\Pipeline\QualityAdvisor;
use Phoenixpev\Anagnosis\Storage\BinaryLocator;
use Phoenixpev\Anagnosis\Storage\CacheWorkspaceStore;
use Phoenixpev\Anagnosis\Storage\DatabaseWorkspaceStore;
use Phoenixpev\Anagnosis\Storage\FileSecurityValidator;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Phoenixpev\Anagnosis\Support\PiiDetector;
use Phoenixpev\Anagnosis\Targets\FieldTypeRegistry;
use Phoenixpev\Anagnosis\Targets\OcrTarget;
use Phoenixpev\Anagnosis\Targets\OcrTargetRegistry;
use Phoenixpev\Anagnosis\Targets\TargetPersister;
use Phoenixpev\Anagnosis\Targets\TargetValidator;
use Phoenixpev\Anagnosis\Targets\UndoTokenStore;
use Phoenixpev\Anagnosis\Templates\DatabaseTemplateStore;
use Phoenixpev\Anagnosis\Templates\JsonFileTemplateStore;
use Phoenixpev\Anagnosis\Templates\PiiAnchorGuard;
use Phoenixpev\Anagnosis\Templates\ShiftAligner;
use Phoenixpev\Anagnosis\Templates\TemplateExtractor;
use Phoenixpev\Anagnosis\Templates\TemplateMatcher;
use Phoenixpev\Anagnosis\Templates\TemplatePackValidator;
use Phoenixpev\Anagnosis\Templates\TransformPipeline;
use Phoenixpev\Anagnosis\Templates\VisualHasher;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class OcrServiceProvider extends PackageServiceProvider
{
    public const string DEFAULT_AUDIT_GATE_BINDING = 'anagnosis.audit.default_gate';

    public function configurePackage(Package $package): void
    {
        $package
            ->name('anagnosis')
            ->hasConfigFile('ocr')
            ->hasTranslations();
    }

    public function packageRegistered(): void
    {
        $this->registerCoreSupport();
        $this->registerStores();
        $this->registerRegistries();
        $this->registerEngineManagers();
        $this->registerTemplateServices();
        $this->registerTargetServices();
    }

    public function packageBooted(): void
    {
        $this->registerPublishables();
        $this->registerCommands();
        $this->registerMiddlewareAliases();
        $this->registerRateLimiters();
        $this->registerDefaultGates();
        $this->registerOctaneFlushListeners();
        $this->registerRoutes();
    }

    private function registerCoreSupport(): void
    {
        $this->app->singleton(PiiDetector::class, static fn (): PiiDetector => new PiiDetector);
        $this->app->singleton(
            LogRedactor::class,
            static fn (Container $app): LogRedactor => new LogRedactor($app->make(PiiDetector::class)),
        );
        $this->app->singleton(BinaryLocator::class, static fn (): BinaryLocator => new BinaryLocator);
        $this->app->singleton(ScratchFileManager::class, static fn (): ScratchFileManager => new ScratchFileManager);
        $this->app->singleton(PurePhpPdfInspector::class, static fn (): PurePhpPdfInspector => new PurePhpPdfInspector);
        $this->app->singleton(PurePhpSearchablePdfBuilder::class, static fn (): PurePhpSearchablePdfBuilder => new PurePhpSearchablePdfBuilder);
        $this->app->singleton(
            FileSecurityValidator::class,
            static fn (Container $app): FileSecurityValidator => new FileSecurityValidator(
                $app,
                $app->make(PurePhpPdfInspector::class),
            ),
        );
        $this->app->singleton(ProfileRegistry::class, static fn (): ProfileRegistry => new ProfileRegistry);
        $this->app->singleton(
            PreProcessPipeline::class,
            static fn (Container $app): PreProcessPipeline => new PreProcessPipeline(
                $app,
                $app->make(ProfileRegistry::class),
            ),
        );
        $this->app->singleton(
            PostProcessPipeline::class,
            static fn (Container $app): PostProcessPipeline => new PostProcessPipeline($app),
        );
        $this->app->singleton(QualityAdvisor::class, static fn (): QualityAdvisor => new QualityAdvisor);
        $this->app->singleton(
            AuditLogger::class,
            static fn (Container $app): AuditLogger => new AuditLogger($app->make(LogRedactor::class)),
        );
        $this->app->alias(AuditLogger::class, AuditLoggerContract::class);
    }

    private function registerStores(): void
    {
        $this->app->singleton(
            CacheWorkspaceStore::class,
            static fn (Container $app): CacheWorkspaceStore => new CacheWorkspaceStore(
                $app->make(CacheFactory::class),
            ),
        );
        $this->app->singleton(
            DatabaseWorkspaceStore::class,
            static fn (Container $app): DatabaseWorkspaceStore => new DatabaseWorkspaceStore(
                $app->make(CacheWorkspaceStore::class),
            ),
        );
        $this->app->bind(WorkspaceStore::class, static function (Container $app): WorkspaceStore {
            $store = config('ocr.workspace.store', 'cache');

            return $store === 'database'
                ? $app->make(DatabaseWorkspaceStore::class)
                : $app->make(CacheWorkspaceStore::class);
        });

        $this->app->singleton(TemplatePackValidator::class, static fn (): TemplatePackValidator => new TemplatePackValidator);
        $this->app->singleton(DatabaseTemplateStore::class, static fn (): DatabaseTemplateStore => new DatabaseTemplateStore);
        $this->app->singleton(
            JsonFileTemplateStore::class,
            static fn (Container $app): JsonFileTemplateStore => new JsonFileTemplateStore(
                validator: $app->make(TemplatePackValidator::class),
            ),
        );
        $this->app->bind(TemplateStore::class, static function (Container $app): TemplateStore {
            $store = config('ocr.templates.store', 'database');

            return $store === 'json_files'
                ? $app->make(JsonFileTemplateStore::class)
                : $app->make(DatabaseTemplateStore::class);
        });
    }

    private function registerRegistries(): void
    {
        $this->app->singleton(FieldTypeRegistry::class, static fn (): FieldTypeRegistry => new FieldTypeRegistry);
        $this->app->alias(FieldTypeRegistry::class, FieldTypeRegistryContract::class);

        $this->app->singleton(ExporterRegistry::class, static fn (): ExporterRegistry => new ExporterRegistry);
        $this->app->singleton(AiActionRegistry::class, static fn (): AiActionRegistry => new AiActionRegistry);

        $this->app->singleton(OcrTargetRegistry::class, static function (): OcrTargetRegistry {
            $rawRegistry = config('ocr.targets.registry', []);
            /** @var array<string, OcrTarget|class-string<OcrTarget>> $targets */
            $targets = [];

            if (is_array($rawRegistry)) {
                foreach ($rawRegistry as $key => $target) {
                    if (is_string($key) && is_string($target) && $target !== '' && is_subclass_of($target, OcrTarget::class)) {
                        $targets[$key] = $target;
                    }
                }
            }

            return new OcrTargetRegistry($targets);
        });
    }

    private function registerEngineManagers(): void
    {
        $this->app->singleton(OcrManager::class, static fn (Container $app): OcrManager => new OcrManager(
            container: $app,
            binaryLocator: $app->make(BinaryLocator::class),
            scratchFiles: $app->make(ScratchFileManager::class),
            securityValidator: $app->make(FileSecurityValidator::class),
            profileRegistry: $app->make(ProfileRegistry::class),
            preProcessPipeline: $app->make(PreProcessPipeline::class),
            postProcessPipeline: $app->make(PostProcessPipeline::class),
            qualityAdvisor: $app->make(QualityAdvisor::class),
            pdfInspector: $app->make(PurePhpPdfInspector::class),
        ));
        $this->app->alias(OcrManager::class, 'ocr');

        $this->app->singleton(AiConsentValidator::class, static fn (): AiConsentValidator => new AiConsentValidator);
        $this->app->singleton(SensitivePayloadStripper::class, static fn (): SensitivePayloadStripper => new SensitivePayloadStripper);

        $this->app->singleton(OcrAiManager::class, static fn (Container $app): OcrAiManager => new OcrAiManager(
            actionRegistry: $app->make(AiActionRegistry::class),
            consentValidator: $app->make(AiConsentValidator::class),
            payloadStripper: $app->make(SensitivePayloadStripper::class),
            auditLogger: $app->make(AuditLoggerContract::class),
            logRedactor: $app->make(LogRedactor::class),
        ));
        $this->app->alias(OcrAiManager::class, 'ocr.ai');
    }

    private function registerTemplateServices(): void
    {
        $this->app->singleton(ShiftAligner::class, static fn (): ShiftAligner => new ShiftAligner);
        $this->app->singleton(TransformPipeline::class, static fn (): TransformPipeline => new TransformPipeline);
        $this->app->singleton(VisualHasher::class, static fn (): VisualHasher => new VisualHasher);
        $this->app->singleton(
            PiiAnchorGuard::class,
            static fn (Container $app): PiiAnchorGuard => new PiiAnchorGuard($app->make(PiiDetector::class)),
        );
        $this->app->singleton(
            TemplateMatcher::class,
            static fn (Container $app): TemplateMatcher => new TemplateMatcher(
                aligner: $app->make(ShiftAligner::class),
                visualHasher: $app->make(VisualHasher::class),
            ),
        );
        $this->app->singleton(
            TemplateExtractor::class,
            static fn (Container $app): TemplateExtractor => new TemplateExtractor(
                aligner: $app->make(ShiftAligner::class),
                transforms: $app->make(TransformPipeline::class),
                matcher: $app->make(TemplateMatcher::class),
            ),
        );
    }

    private function registerTargetServices(): void
    {
        $this->app->singleton(UndoTokenStore::class, static fn (): UndoTokenStore => new UndoTokenStore);
        $this->app->singleton(
            TargetValidator::class,
            static fn (Container $app): TargetValidator => new TargetValidator(
                fieldTypes: $app->make(FieldTypeRegistryContract::class),
            ),
        );
        $this->app->singleton(
            TargetPersister::class,
            static fn (Container $app): TargetPersister => new TargetPersister(
                validator: $app->make(TargetValidator::class),
                undoTokenStore: $app->make(UndoTokenStore::class),
            ),
        );
    }

    private function registerPublishables(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $root = dirname(__DIR__);
        $migrationsDir = $root.'/database/migrations';

        $this->publishes([
            $root.'/config/ocr.php' => config_path('ocr.php'),
        ], 'ocr-config');

        $this->publishes([
            $migrationsDir.'/2026_01_01_000001_create_ocr_templates_table.php' => database_path('migrations/2026_01_01_000001_create_ocr_templates_table.php'),
            $migrationsDir.'/2026_01_01_000002_create_ocr_template_variants_table.php' => database_path('migrations/2026_01_01_000002_create_ocr_template_variants_table.php'),
        ], 'ocr-migrations-templates');

        $this->publishes([
            $migrationsDir.'/2026_01_01_000003_create_ocr_dossiers_table.php' => database_path('migrations/2026_01_01_000003_create_ocr_dossiers_table.php'),
            $migrationsDir.'/2026_01_01_000004_create_ocr_documents_table.php' => database_path('migrations/2026_01_01_000004_create_ocr_documents_table.php'),
            $migrationsDir.'/2026_01_01_000005_create_ocr_batches_table.php' => database_path('migrations/2026_01_01_000005_create_ocr_batches_table.php'),
            $migrationsDir.'/2026_01_01_000006_create_ocr_extractions_table.php' => database_path('migrations/2026_01_01_000006_create_ocr_extractions_table.php'),
            $migrationsDir.'/2026_01_01_000007_create_ocr_drop_links_table.php' => database_path('migrations/2026_01_01_000007_create_ocr_drop_links_table.php'),
            $migrationsDir.'/2026_01_01_000008_create_ocr_date_triggers_table.php' => database_path('migrations/2026_01_01_000008_create_ocr_date_triggers_table.php'),
        ], 'ocr-migrations-documents');

        $this->publishes([
            $migrationsDir.'/2026_01_01_000009_create_ocr_audit_logs_table.php' => database_path('migrations/2026_01_01_000009_create_ocr_audit_logs_table.php'),
            $migrationsDir.'/2026_01_01_000010_create_ocr_saved_prompts_table.php' => database_path('migrations/2026_01_01_000010_create_ocr_saved_prompts_table.php'),
        ], 'ocr-migrations-audit');
    }

    private function registerCommands(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([
            InstallCommand::class,
            DoctorCommand::class,
            PruneCommand::class,
            ExportTemplatesCommand::class,
            ImportTemplatesCommand::class,
            MakeOcrTargetCommand::class,
            MakeOcrDriverCommand::class,
            MakeOcrAiProviderCommand::class,
            MakeOcrFieldTypeCommand::class,
        ]);
    }

    private function registerMiddlewareAliases(): void
    {
        if (! $this->app->bound('router')) {
            return;
        }

        $router = $this->app->make('router');
        $router->aliasMiddleware('ocr.ai.active', EnsureAiProviderActive::class);
        $router->aliasMiddleware('ocr.scan.owner', VerifyScanOwnership::class);
    }

    private function registerRateLimiters(): void
    {
        RateLimiter::for('ocr', static function (mixed $subject = null): Limit {
            $max = config('ocr.limits.rate_limit_per_minute', 30);
            $limit = is_int($max) || is_numeric($max) ? max(1, (int) $max) : 30;

            if ($subject instanceof Request) {
                $identifier = $subject->user()?->getAuthIdentifier();
                $key = is_int($identifier) || (is_string($identifier) && $identifier !== '')
                    ? 'user:'.$identifier
                    : 'ip:'.($subject->ip() ?? 'unknown');
            } elseif ($subject instanceof ProcessOcrDocument || $subject instanceof ProcessOcrBatch) {
                $userId = $subject->userId !== null ? trim($subject->userId) : '';
                $key = $userId !== ''
                    ? 'user:'.$userId
                    : 'job:driver:'.$subject->driver;
            } else {
                $key = 'global';
            }

            return Limit::perMinute($limit)->by($key);
        });
    }

    private function registerDefaultGates(): void
    {
        $this->app->booted(function (): void {
            if (! Gate::has('viewOcrAuditLogs')) {
                $defaultGate = function (?Authenticatable $user = null): bool {
                    if ($user === null || (bool) config('ocr.templates.multi_tenant', false)) {
                        return false;
                    }

                    // Fail closed outside local/testing unless the host defines an explicit gate.
                    return $this->app->environment('local', 'testing');
                };

                $this->app->instance(self::DEFAULT_AUDIT_GATE_BINDING, $defaultGate);
                Gate::define('viewOcrAuditLogs', $defaultGate);
            }
        });
    }

    private function registerOctaneFlushListeners(): void
    {
        if (! $this->app->bound('events')) {
            return;
        }

        $events = $this->app->make('events');

        $flushContainer = static function (Container $container): void {
            if ($container->resolved(OcrManager::class)) {
                $container->make(OcrManager::class)->flush();
            }
            if ($container->resolved(OcrAiManager::class)) {
                $container->make(OcrAiManager::class)->flush();
            }
            if ($container->resolved(BinaryLocator::class)) {
                $container->make(BinaryLocator::class)->flush();
            }
            if ($container->resolved(DatabaseWorkspaceStore::class)) {
                $container->make(DatabaseWorkspaceStore::class)->flush();
            }
        };

        $flush = function (mixed $event = null) use ($flushContainer): void {
            $flushContainer($this->app);

            if (is_object($event)) {
                $sandbox = get_object_vars($event)['sandbox'] ?? null;
                if ($sandbox instanceof Container && $sandbox !== $this->app) {
                    $flushContainer($sandbox);
                }
            }
        };

        foreach ([
            'Laravel\\Octane\\Events\\RequestTerminated',
            'Laravel\\Octane\\Events\\TaskTerminated',
        ] as $eventClass) {
            if (class_exists($eventClass)) {
                $events->listen($eventClass, $flush);
            }
        }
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
