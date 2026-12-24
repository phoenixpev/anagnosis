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
use Phoenixpev\Anagnosis\Ai\ContextBudgetGuard;
use Phoenixpev\Anagnosis\Ai\DiffHunkBuilder;
use Phoenixpev\Anagnosis\Ai\Grounding\HallucinationGrounder;
use Phoenixpev\Anagnosis\Ai\MultiProviderComparator;
use Phoenixpev\Anagnosis\Ai\OcrAiManager;
use Phoenixpev\Anagnosis\Ai\Privacy\AiConsentValidator;
use Phoenixpev\Anagnosis\Ai\Privacy\AiQuotaGuard;
use Phoenixpev\Anagnosis\Ai\Privacy\AuditLogger;
use Phoenixpev\Anagnosis\Ai\Privacy\GdprManager;
use Phoenixpev\Anagnosis\Ai\Privacy\PiiPseudonymizer;
use Phoenixpev\Anagnosis\Ai\Privacy\SensitivePayloadStripper;
use Phoenixpev\Anagnosis\Ai\StructuredOutputNegotiator;
use Phoenixpev\Anagnosis\Ai\TemplateDrafter;
use Phoenixpev\Anagnosis\Console\Commands\BenchmarkCommand;
use Phoenixpev\Anagnosis\Console\Commands\CheckDateTriggersCommand;
use Phoenixpev\Anagnosis\Console\Commands\DoctorCommand;
use Phoenixpev\Anagnosis\Console\Commands\ExportTemplatesCommand;
use Phoenixpev\Anagnosis\Console\Commands\ImportTemplatesCommand;
use Phoenixpev\Anagnosis\Console\Commands\IngestCommand;
use Phoenixpev\Anagnosis\Console\Commands\InstallCommand;
use Phoenixpev\Anagnosis\Console\Commands\LangInstallCommand;
use Phoenixpev\Anagnosis\Console\Commands\MakeOcrAiProviderCommand;
use Phoenixpev\Anagnosis\Console\Commands\MakeOcrDriverCommand;
use Phoenixpev\Anagnosis\Console\Commands\MakeOcrFieldTypeCommand;
use Phoenixpev\Anagnosis\Console\Commands\MakeOcrTargetCommand;
use Phoenixpev\Anagnosis\Console\Commands\PruneCommand;
use Phoenixpev\Anagnosis\Console\Commands\ScanCommand;
use Phoenixpev\Anagnosis\Console\Commands\StateExportCommand;
use Phoenixpev\Anagnosis\Console\Commands\StateImportCommand;
use Phoenixpev\Anagnosis\Console\Commands\WatchCommand;
use Phoenixpev\Anagnosis\Contracts\AuditLogger as AuditLoggerContract;
use Phoenixpev\Anagnosis\Contracts\FieldTypeRegistry as FieldTypeRegistryContract;
use Phoenixpev\Anagnosis\Contracts\TemplateStore;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Events\OcrTemplateDriftDetected;
use Phoenixpev\Anagnosis\Exporters\ExporterRegistry;
use Phoenixpev\Anagnosis\Http\Middleware\EnsureAiProviderActive;
use Phoenixpev\Anagnosis\Http\Middleware\VerifyScanOwnership;
use Phoenixpev\Anagnosis\Jobs\DispatchOcrWebhook;
use Phoenixpev\Anagnosis\Jobs\GenerateSearchablePdf;
use Phoenixpev\Anagnosis\Jobs\ProcessOcrBatch;
use Phoenixpev\Anagnosis\Jobs\ProcessOcrDocument;
use Phoenixpev\Anagnosis\Jobs\ProcessWatchedFolderFile;
use Phoenixpev\Anagnosis\Notifications\OcrTemplateDriftDetectedNotification;
use Phoenixpev\Anagnosis\Pdf\MetadataStripper;
use Phoenixpev\Anagnosis\Pdf\PdfRedactor;
use Phoenixpev\Anagnosis\Pdf\PdfUtility;
use Phoenixpev\Anagnosis\Pdf\PurePhpPdfInspector;
use Phoenixpev\Anagnosis\Pdf\PurePhpSearchablePdfBuilder;
use Phoenixpev\Anagnosis\Pipeline\Layout\FigureCropper;
use Phoenixpev\Anagnosis\Pipeline\Layout\HeaderFooterMask;
use Phoenixpev\Anagnosis\Pipeline\Layout\MarkdownFormatter;
use Phoenixpev\Anagnosis\Pipeline\Layout\SidebarFootnoteSplitter;
use Phoenixpev\Anagnosis\Pipeline\Layout\TableInferencer;
use Phoenixpev\Anagnosis\Pipeline\Layout\VerticalBlockRecovery;
use Phoenixpev\Anagnosis\Pipeline\Layout\XyCutColumnSegmenter;
use Phoenixpev\Anagnosis\Pipeline\PostProcessPipeline;
use Phoenixpev\Anagnosis\Pipeline\PreProcessPipeline;
use Phoenixpev\Anagnosis\Pipeline\Profiles\ProfileRegistry;
use Phoenixpev\Anagnosis\Pipeline\QualityAdvisor;
use Phoenixpev\Anagnosis\Pipeline\Specialized\BarcodeDecoder;
use Phoenixpev\Anagnosis\Pipeline\Specialized\ColorBadgeDetector;
use Phoenixpev\Anagnosis\Pipeline\Specialized\FormulaLatexHandoff;
use Phoenixpev\Anagnosis\Pipeline\Specialized\MicrLineParser;
use Phoenixpev\Anagnosis\Pipeline\Specialized\MonospaceDetector;
use Phoenixpev\Anagnosis\Pipeline\Specialized\OcrAMrzParser;
use Phoenixpev\Anagnosis\Pipeline\Specialized\SevenSegmentDetector;
use Phoenixpev\Anagnosis\Pipeline\Specialized\StrikethroughDetector;
use Phoenixpev\Anagnosis\Storage\BinaryLocator;
use Phoenixpev\Anagnosis\Storage\CacheWorkspaceStore;
use Phoenixpev\Anagnosis\Storage\ChunkedUploadManager;
use Phoenixpev\Anagnosis\Storage\ContainerExtractor;
use Phoenixpev\Anagnosis\Storage\DatabaseWorkspaceStore;
use Phoenixpev\Anagnosis\Storage\DuplicateDetector;
use Phoenixpev\Anagnosis\Storage\FileSecurityValidator;
use Phoenixpev\Anagnosis\Storage\RetentionPruner;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;
use Phoenixpev\Anagnosis\Support\LogRedactor;
use Phoenixpev\Anagnosis\Support\PiiDetector;
use Phoenixpev\Anagnosis\Support\WebhookSigner;
use Phoenixpev\Anagnosis\Targets\ChainOfCustodyHasher;
use Phoenixpev\Anagnosis\Targets\Enrichment\ChecksumEnrichmentResolver;
use Phoenixpev\Anagnosis\Targets\Enrichment\EanEnrichmentResolver;
use Phoenixpev\Anagnosis\Targets\Enrichment\IsbnEnrichmentResolver;
use Phoenixpev\Anagnosis\Targets\Enrichment\PostcodeEnrichmentResolver;
use Phoenixpev\Anagnosis\Targets\FieldTypeRegistry;
use Phoenixpev\Anagnosis\Targets\FourEyesApprovalService;
use Phoenixpev\Anagnosis\Targets\ModelTargetScaffolder;
use Phoenixpev\Anagnosis\Targets\OcrTarget;
use Phoenixpev\Anagnosis\Targets\OcrTargetRegistry;
use Phoenixpev\Anagnosis\Targets\QaSampler;
use Phoenixpev\Anagnosis\Targets\TargetPersister;
use Phoenixpev\Anagnosis\Targets\TargetValidator;
use Phoenixpev\Anagnosis\Targets\UndoTokenStore;
use Phoenixpev\Anagnosis\Templates\DatabaseTemplateStore;
use Phoenixpev\Anagnosis\Templates\DriftAnalyzer;
use Phoenixpev\Anagnosis\Templates\FallbackChainExtractor;
use Phoenixpev\Anagnosis\Templates\FilenamePatternFormatter;
use Phoenixpev\Anagnosis\Templates\ImpactSimulator;
use Phoenixpev\Anagnosis\Templates\JsonFileTemplateStore;
use Phoenixpev\Anagnosis\Templates\PatternLearner;
use Phoenixpev\Anagnosis\Templates\PerPageSplitter;
use Phoenixpev\Anagnosis\Templates\PiiAnchorGuard;
use Phoenixpev\Anagnosis\Templates\ShiftAligner;
use Phoenixpev\Anagnosis\Templates\TemplateExtractor;
use Phoenixpev\Anagnosis\Templates\TemplateInheritanceResolver;
use Phoenixpev\Anagnosis\Templates\TemplateMatcher;
use Phoenixpev\Anagnosis\Templates\TemplatePackValidator;
use Phoenixpev\Anagnosis\Templates\TransformPipeline;
use Phoenixpev\Anagnosis\Templates\VisualHasher;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class OcrServiceProvider extends PackageServiceProvider
{
    public const string DEFAULT_AUDIT_GATE_BINDING = 'anagnosis.audit.default_gate';

    public const string DEFAULT_REVIEW_GATE_BINDING = 'anagnosis.review.default_gate';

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
        $this->registerDriftNotificationListener();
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
            MetadataStripper::class,
            static fn (Container $app): MetadataStripper => new MetadataStripper(
                inspector: $app->make(PurePhpPdfInspector::class),
                binaryLocator: $app->make(BinaryLocator::class),
                scratchFiles: $app->make(ScratchFileManager::class),
            ),
        );
        $this->app->singleton(
            PdfUtility::class,
            static fn (Container $app): PdfUtility => new PdfUtility(
                binaryLocator: $app->make(BinaryLocator::class),
                inspector: $app->make(PurePhpPdfInspector::class),
                metadataStripper: $app->make(MetadataStripper::class),
                scratchFiles: $app->make(ScratchFileManager::class),
            ),
        );
        $this->app->singleton(
            PdfRedactor::class,
            static fn (Container $app): PdfRedactor => new PdfRedactor(
                inspector: $app->make(PurePhpPdfInspector::class),
                metadataStripper: $app->make(MetadataStripper::class),
                binaryLocator: $app->make(BinaryLocator::class),
                scratchFiles: $app->make(ScratchFileManager::class),
            ),
        );
        $this->app->singleton(
            RetentionPruner::class,
            static fn (Container $app): RetentionPruner => new RetentionPruner(
                logRedactor: $app->make(LogRedactor::class),
            ),
        );
        $this->app->singleton(DuplicateDetector::class, static fn (): DuplicateDetector => new DuplicateDetector);
        $this->app->singleton(
            FileSecurityValidator::class,
            static fn (Container $app): FileSecurityValidator => new FileSecurityValidator(
                $app,
                $app->make(PurePhpPdfInspector::class),
            ),
        );
        $this->app->singleton(
            ChunkedUploadManager::class,
            static fn (Container $app): ChunkedUploadManager => new ChunkedUploadManager(
                securityValidator: $app->make(FileSecurityValidator::class),
            ),
        );
        $this->app->singleton(
            ContainerExtractor::class,
            static fn (Container $app): ContainerExtractor => new ContainerExtractor(
                scratchFiles: $app->make(ScratchFileManager::class),
                securityValidator: $app->make(FileSecurityValidator::class),
            ),
        );
        $this->app->singleton(WebhookSigner::class, static fn (): WebhookSigner => new WebhookSigner);
        $this->app->singleton(HeaderFooterMask::class, static fn (): HeaderFooterMask => new HeaderFooterMask);
        $this->app->singleton(XyCutColumnSegmenter::class, static fn (): XyCutColumnSegmenter => new XyCutColumnSegmenter);
        $this->app->singleton(TableInferencer::class, static fn (): TableInferencer => new TableInferencer);
        $this->app->singleton(SidebarFootnoteSplitter::class, static fn (): SidebarFootnoteSplitter => new SidebarFootnoteSplitter);
        $this->app->singleton(VerticalBlockRecovery::class, static fn (): VerticalBlockRecovery => new VerticalBlockRecovery);
        $this->app->singleton(FigureCropper::class, static fn (): FigureCropper => new FigureCropper);
        $this->app->singleton(
            MarkdownFormatter::class,
            static fn (Container $app): MarkdownFormatter => new MarkdownFormatter(
                headerFooterMask: $app->make(HeaderFooterMask::class),
                columnSegmenter: $app->make(XyCutColumnSegmenter::class),
                tableInferencer: $app->make(TableInferencer::class),
            ),
        );
        $this->app->singleton(
            BarcodeDecoder::class,
            static fn (Container $app): BarcodeDecoder => new BarcodeDecoder(
                binaryLocator: $app->make(BinaryLocator::class),
            ),
        );
        $this->app->singleton(StrikethroughDetector::class, static fn (): StrikethroughDetector => new StrikethroughDetector);
        $this->app->singleton(ColorBadgeDetector::class, static fn (): ColorBadgeDetector => new ColorBadgeDetector);
        $this->app->singleton(OcrAMrzParser::class, static fn (): OcrAMrzParser => new OcrAMrzParser);
        $this->app->singleton(MicrLineParser::class, static fn (): MicrLineParser => new MicrLineParser);
        $this->app->singleton(SevenSegmentDetector::class, static fn (): SevenSegmentDetector => new SevenSegmentDetector);
        $this->app->singleton(MonospaceDetector::class, static fn (): MonospaceDetector => new MonospaceDetector);
        $this->app->singleton(FormulaLatexHandoff::class, static fn (): FormulaLatexHandoff => new FormulaLatexHandoff);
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
        $this->app->singleton(
            SensitivePayloadStripper::class,
            static fn (Container $app): SensitivePayloadStripper => new SensitivePayloadStripper(
                piiDetector: $app->make(PiiDetector::class),
            ),
        );
        $this->app->singleton(
            PiiPseudonymizer::class,
            static fn (Container $app): PiiPseudonymizer => new PiiPseudonymizer(
                piiDetector: $app->make(PiiDetector::class),
            ),
        );
        $this->app->singleton(GdprManager::class, static fn (): GdprManager => new GdprManager);
        $this->app->singleton(AiQuotaGuard::class, static fn (): AiQuotaGuard => new AiQuotaGuard);
        $this->app->singleton(HallucinationGrounder::class, static fn (): HallucinationGrounder => new HallucinationGrounder);
        $this->app->singleton(StructuredOutputNegotiator::class, static fn (): StructuredOutputNegotiator => new StructuredOutputNegotiator);
        $this->app->singleton(ContextBudgetGuard::class, static fn (): ContextBudgetGuard => new ContextBudgetGuard);
        $this->app->singleton(DiffHunkBuilder::class, static fn (): DiffHunkBuilder => new DiffHunkBuilder);
        $this->app->singleton(
            TemplateDrafter::class,
            static fn (Container $app): TemplateDrafter => new TemplateDrafter(
                negotiator: $app->make(StructuredOutputNegotiator::class),
                validator: $app->make(TemplatePackValidator::class),
            ),
        );

        $this->app->singleton(OcrAiManager::class, static fn (Container $app): OcrAiManager => new OcrAiManager(
            actionRegistry: $app->make(AiActionRegistry::class),
            consentValidator: $app->make(AiConsentValidator::class),
            payloadStripper: $app->make(SensitivePayloadStripper::class),
            auditLogger: $app->make(AuditLoggerContract::class),
            logRedactor: $app->make(LogRedactor::class),
        ));
        $this->app->alias(OcrAiManager::class, 'ocr.ai');

        $this->app->singleton(
            MultiProviderComparator::class,
            static fn (Container $app): MultiProviderComparator => new MultiProviderComparator(
                aiManager: $app->make(OcrAiManager::class),
                consentValidator: $app->make(AiConsentValidator::class),
                payloadStripper: $app->make(SensitivePayloadStripper::class),
                logRedactor: $app->make(LogRedactor::class),
            ),
        );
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
        $this->app->singleton(
            FallbackChainExtractor::class,
            static fn (Container $app): FallbackChainExtractor => new FallbackChainExtractor(
                extractor: $app->make(TemplateExtractor::class),
                aligner: $app->make(ShiftAligner::class),
                transforms: $app->make(TransformPipeline::class),
                matcher: $app->make(TemplateMatcher::class),
            ),
        );
        $this->app->singleton(
            PerPageSplitter::class,
            static fn (Container $app): PerPageSplitter => new PerPageSplitter(
                matcher: $app->make(TemplateMatcher::class),
            ),
        );
        $this->app->singleton(TemplateInheritanceResolver::class, static fn (): TemplateInheritanceResolver => new TemplateInheritanceResolver);
        $this->app->singleton(DriftAnalyzer::class, static fn (): DriftAnalyzer => new DriftAnalyzer);
        $this->app->singleton(
            ImpactSimulator::class,
            static fn (Container $app): ImpactSimulator => new ImpactSimulator(
                extractor: $app->make(FallbackChainExtractor::class),
            ),
        );
        $this->app->singleton(FilenamePatternFormatter::class, static fn (): FilenamePatternFormatter => new FilenamePatternFormatter);
        $this->app->singleton(
            PatternLearner::class,
            static fn (Container $app): PatternLearner => new PatternLearner(
                piiAnchorGuard: $app->make(PiiAnchorGuard::class),
            ),
        );
    }

    private function registerTargetServices(): void
    {
        $this->app->singleton(UndoTokenStore::class, static fn (): UndoTokenStore => new UndoTokenStore);
        $this->app->singleton(ModelTargetScaffolder::class, static fn (): ModelTargetScaffolder => new ModelTargetScaffolder);
        $this->app->singleton(ChainOfCustodyHasher::class, static fn (): ChainOfCustodyHasher => new ChainOfCustodyHasher);
        $this->app->singleton(FourEyesApprovalService::class, static fn (): FourEyesApprovalService => new FourEyesApprovalService);
        $this->app->singleton(QaSampler::class, static fn (): QaSampler => new QaSampler);
        $this->app->singleton(
            ChecksumEnrichmentResolver::class,
            static fn (Container $app): ChecksumEnrichmentResolver => new ChecksumEnrichmentResolver(
                piiDetector: $app->make(PiiDetector::class),
            ),
        );
        $this->app->singleton(EanEnrichmentResolver::class, static fn (): EanEnrichmentResolver => new EanEnrichmentResolver);
        $this->app->singleton(IsbnEnrichmentResolver::class, static fn (): IsbnEnrichmentResolver => new IsbnEnrichmentResolver);
        $this->app->singleton(PostcodeEnrichmentResolver::class, static fn (): PostcodeEnrichmentResolver => new PostcodeEnrichmentResolver);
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
            ScanCommand::class,
            LangInstallCommand::class,
            WatchCommand::class,
            IngestCommand::class,
            BenchmarkCommand::class,
            StateExportCommand::class,
            StateImportCommand::class,
            CheckDateTriggersCommand::class,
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
            if ($subject instanceof DispatchOcrWebhook) {
                $webhookMax = config('ocr.webhooks.rate_limit_per_minute', 60);
                $webhookLimit = is_int($webhookMax) || is_numeric($webhookMax) ? max(1, (int) $webhookMax) : 60;
                $host = parse_url($subject->url, PHP_URL_HOST);
                $target = is_string($host) && $host !== ''
                    ? strtolower($host)
                    : ($subject->deliveryId !== '' ? $subject->deliveryId : $subject->event);

                return Limit::perMinute($webhookLimit)->by('webhook:'.hash('sha256', $target));
            }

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
            } elseif ($subject instanceof GenerateSearchablePdf) {
                $userId = $subject->userId !== null ? trim($subject->userId) : '';
                $key = $userId !== ''
                    ? 'user:'.$userId
                    : 'job:searchable-pdf:'.$subject->scanId;
            } elseif ($subject instanceof ProcessWatchedFolderFile) {
                $userId = $subject->userId !== null ? trim($subject->userId) : '';
                $key = $userId !== ''
                    ? 'user:'.$userId
                    : 'job:watch:'.$subject->driver;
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

            if (! Gate::has('reviewOcrExtractions')) {
                $defaultReviewGate = function (?Authenticatable $user = null): bool {
                    if ($user === null || (bool) config('ocr.templates.multi_tenant', false)) {
                        return false;
                    }

                    // Fail closed outside local/testing unless the host defines an explicit gate.
                    return $this->app->environment('local', 'testing');
                };

                $this->app->instance(self::DEFAULT_REVIEW_GATE_BINDING, $defaultReviewGate);
                Gate::define('reviewOcrExtractions', $defaultReviewGate);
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

    private function registerDriftNotificationListener(): void
    {
        if (! $this->app->bound('events')) {
            return;
        }

        $events = $this->app->make('events');
        $events->listen(OcrTemplateDriftDetected::class, static function (OcrTemplateDriftDetected $event): void {
            $resolver = config('ocr.notifications.notifiable_resolver');
            if (! is_callable($resolver)) {
                return;
            }

            if (! class_exists(OcrTemplateDriftDetectedNotification::class)) {
                return;
            }

            $resolved = $resolver($event);
            if ($resolved === null) {
                return;
            }

            $notifiables = is_iterable($resolved) ? $resolved : [$resolved];
            $notification = OcrTemplateDriftDetectedNotification::fromEvent($event);

            foreach ($notifiables as $notifiable) {
                if (! is_object($notifiable)) {
                    continue;
                }

                $notify = [$notifiable, 'notify'];
                if (is_callable($notify)) {
                    $notify($notification);
                }
            }
        });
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
