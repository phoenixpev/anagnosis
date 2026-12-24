<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Actions\ChunkedUploadAction;
use Phoenixpev\Anagnosis\Actions\ExtractionCrudActions;
use Phoenixpev\Anagnosis\Actions\SimulateTemplateAction;
use Phoenixpev\Anagnosis\Actions\TemplateVariantCrudActions;
use Phoenixpev\Anagnosis\Ai\ContextBudgetGuard;
use Phoenixpev\Anagnosis\Ai\DiffHunkBuilder;
use Phoenixpev\Anagnosis\Ai\Grounding\HallucinationGrounder;
use Phoenixpev\Anagnosis\Ai\Privacy\AiQuotaGuard;
use Phoenixpev\Anagnosis\Ai\Privacy\GdprManager;
use Phoenixpev\Anagnosis\Ai\Privacy\PiiPseudonymizer;
use Phoenixpev\Anagnosis\Ai\StructuredOutputNegotiator;
use Phoenixpev\Anagnosis\Bridges\PennantFeatures;
use Phoenixpev\Anagnosis\Bridges\SpatieHealthCheck;
use Phoenixpev\Anagnosis\Bridges\SpatieMediaBridge;
use Phoenixpev\Anagnosis\Contracts\AiProvider;
use Phoenixpev\Anagnosis\Data\AiProviderLimits;
use Phoenixpev\Anagnosis\Data\AiRequest;
use Phoenixpev\Anagnosis\Data\AiResponse;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Data\OcrLine;
use Phoenixpev\Anagnosis\Data\OcrOptions;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Data\OcrWord;
use Phoenixpev\Anagnosis\Data\PrivacyProfile;
use Phoenixpev\Anagnosis\Drivers\RemoteHttpDriver;
use Phoenixpev\Anagnosis\Enums\AuditAction;
use Phoenixpev\Anagnosis\Enums\BatchStatus;
use Phoenixpev\Anagnosis\Enums\ContextScope;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Enums\ExtractionStatus;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Enums\PageSourceType;
use Phoenixpev\Anagnosis\Enums\RetentionPolicy;
use Phoenixpev\Anagnosis\Enums\TemplateMode;
use Phoenixpev\Anagnosis\Events\OcrTemplateDriftDetected;
use Phoenixpev\Anagnosis\Exceptions\AiContextBudgetExceededException;
use Phoenixpev\Anagnosis\Exceptions\AiQuotaExceededException;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\OptimisticLockConflictException;
use Phoenixpev\Anagnosis\Exceptions\RedactionVerificationFailedException;
use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;
use Phoenixpev\Anagnosis\Models\Concerns\HasOcrDocuments;
use Phoenixpev\Anagnosis\Models\OcrAuditLog;
use Phoenixpev\Anagnosis\Models\OcrBatch;
use Phoenixpev\Anagnosis\Models\OcrDateTrigger;
use Phoenixpev\Anagnosis\Models\OcrDocument;
use Phoenixpev\Anagnosis\Models\OcrDossier;
use Phoenixpev\Anagnosis\Models\OcrDropLink;
use Phoenixpev\Anagnosis\Models\OcrExtraction;
use Phoenixpev\Anagnosis\Models\OcrSavedPrompt;
use Phoenixpev\Anagnosis\Models\OcrTemplate;
use Phoenixpev\Anagnosis\Notifications\OcrBatchCompletedNotification;
use Phoenixpev\Anagnosis\Notifications\OcrReviewRequiredNotification;
use Phoenixpev\Anagnosis\Notifications\OcrTemplateDriftDetectedNotification;
use Phoenixpev\Anagnosis\Pdf\MetadataStripper;
use Phoenixpev\Anagnosis\Pdf\PdfRedactor;
use Phoenixpev\Anagnosis\Pdf\PdfUtility;
use Phoenixpev\Anagnosis\Pdf\PurePhpPdfInspector;
use Phoenixpev\Anagnosis\Storage\ChunkedUploadManager;
use Phoenixpev\Anagnosis\Storage\DuplicateDetector;
use Phoenixpev\Anagnosis\Storage\EncryptedDiskWrapper;
use Phoenixpev\Anagnosis\Support\CircuitBreaker;
use Phoenixpev\Anagnosis\Targets\FieldSplitCombine;
use Phoenixpev\Anagnosis\Targets\OutlierDetector;
use Phoenixpev\Anagnosis\Targets\Parsers\LocaleNumberParser;
use Phoenixpev\Anagnosis\Targets\Parsers\SynonymMapper;
use Phoenixpev\Anagnosis\Targets\Parsers\UnitConverter;
use Phoenixpev\Anagnosis\Targets\ValidationRules\OcrMinConfidence;
use Phoenixpev\Anagnosis\Targets\ValidationRules\OcrValidChecksum;
use Phoenixpev\Anagnosis\Templates\DatabaseTemplateStore;
use Phoenixpev\Anagnosis\Templates\DriftAnalyzer;
use Phoenixpev\Anagnosis\Templates\FallbackChainExtractor;
use Phoenixpev\Anagnosis\Templates\FilenamePatternFormatter;
use Phoenixpev\Anagnosis\Templates\PerPageSplitter;
use Phoenixpev\Anagnosis\Templates\TemplateInheritanceResolver;

beforeEach(function (): void {
    Http::preventStrayRequests();
});

final class TestHostDocumentOwner extends Model
{
    use HasOcrDocuments;

    protected $table = 'test_host_owners';

    protected $fillable = ['name'];
}

final class TestNonStructuredAiProvider implements AiProvider
{
    public function __construct(private readonly bool $nativeStructured = false) {}

    public function name(): string
    {
        return $this->nativeStructured ? 'test_native' : 'test_fenced';
    }

    public function complete(AiRequest $request): AiResponse
    {
        return new AiResponse(content: '{}', provider: $this->name(), model: 'stub');
    }

    public function stream(AiRequest $request): Generator
    {
        if (false) {
            yield;
        }
    }

    public function supportsVision(): bool
    {
        return false;
    }

    public function supportsStructuredOutput(): bool
    {
        return $this->nativeStructured;
    }

    public function limits(): AiProviderLimits
    {
        return new AiProviderLimits(maxContextTokens: 4096, maxOutputTokens: 1024);
    }

    public function privacyProfile(): PrivacyProfile
    {
        return new PrivacyProfile(
            providerName: 'Test Stub',
            locality: DataLocality::SelfHosted,
            requiresConsent: false,
        );
    }
}

function makeV11User(int $id = 1): User
{
    $user = new User;
    $user->forceFill([
        'id' => $id,
        'name' => 'Reviewer '.$id,
        'email' => "reviewer-{$id}@example.test",
    ]);
    $user->exists = true;

    return $user;
}

function migrateV11Tables(): void
{
    $migrationDir = dirname(__DIR__, 2).'/database/migrations';
    $files = glob($migrationDir.'/*.php') ?: [];
    sort($files, SORT_STRING);

    foreach ($files as $file) {
        $migration = require $file;
        $migration->up();
    }
}

function makeV11TempDir(string $prefix = 'anagnosis-v11-'): string
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);

    return $dir;
}

/**
 * Build a minimal classic PDF 1.4 with optional /Info metadata and per-page content streams.
 *
 * @param  list<string>  $pageStreams
 */
function buildV11ClassicPdf(array $pageStreams, ?string $author = null): string
{
    $objects = [];
    $pageIds = [];
    $nextId = 4;

    foreach ($pageStreams as $stream) {
        $pageId = $nextId++;
        $contentId = $nextId++;
        $pageIds[] = $pageId;

        $objects[$pageId] = [
            'dict' => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 800] /Resources << /Font << /F1 3 0 R >> >> /Contents {$contentId} 0 R >>",
            'stream' => null,
        ];
        $objects[$contentId] = [
            'dict' => '<< /Length '.strlen($stream).' >>',
            'stream' => $stream,
        ];
    }

    $infoId = null;
    if ($author !== null) {
        $infoId = $nextId++;
        $objects[$infoId] = [
            'dict' => "<< /Author ({$author}) /Producer (SyntheticTest) >>",
            'stream' => null,
        ];
    }

    $kids = implode(' ', array_map(static fn (int $id): string => "{$id} 0 R", $pageIds));
    $allObjects = [
        1 => ['dict' => '<< /Type /Catalog /Pages 2 0 R >>', 'stream' => null],
        2 => ['dict' => sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', $kids, count($pageIds)), 'stream' => null],
        3 => ['dict' => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>', 'stream' => null],
        ...$objects,
    ];
    ksort($allObjects);

    $buffer = "%PDF-1.4\n";
    $offsets = [0 => 0];
    $maxId = max(array_keys($allObjects));

    foreach ($allObjects as $id => $obj) {
        $offsets[$id] = strlen($buffer);
        if ($obj['stream'] !== null) {
            $buffer .= "{$id} 0 obj\n{$obj['dict']}\nstream\n{$obj['stream']}\nendstream\nendobj\n";
        } else {
            $buffer .= "{$id} 0 obj\n{$obj['dict']}\nendobj\n";
        }
    }

    $xrefOffset = strlen($buffer);
    $size = $maxId + 1;
    $buffer .= "xref\n0 {$size}\n0000000000 65535 f \n";
    for ($i = 1; $i <= $maxId; $i++) {
        $buffer .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
    }

    $infoEntry = $infoId !== null ? " /Info {$infoId} 0 R" : '';
    $buffer .= "trailer\n<< /Size {$size} /Root 1 0 R{$infoEntry} >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

    return $buffer;
}

function makeV11SamplePngBytes(): string
{
    $decoded = base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8/5+hHgAHggJ/PchI7wAAAABJRU5ErkJggg==',
        true,
    );

    return is_string($decoded) ? $decoded : '';
}

function seedOwnedExtractionFixture(User $owner, ExtractionStatus $status = ExtractionStatus::NeedsReview, int $versionLock = 1, ?string $batchId = null): OcrExtraction
{
    $document = OcrDocument::query()->create([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getAuthIdentifier(),
        'original_filename' => 'sample-doc.png',
        'mime_type' => 'image/png',
        'disk' => 'local',
        'retention_policy' => RetentionPolicy::Ephemeral,
        'file_hash' => hash('sha256', (string) Str::uuid()),
        'page_count' => 1,
        'average_confidence' => 0.94,
    ]);

    return OcrExtraction::query()->create([
        'batch_id' => $batchId,
        'document_id' => $document->id,
        'target_key' => 'sample_record',
        'status' => $status,
        'mapped_payload' => ['reference_code' => 'DOC-1001'],
        'reviewer_notes' => [],
        'version_lock' => $versionLock,
    ]);
}

// ---------------------------------------------------------------------------
// 1. PdfRedactor (burned-in text removal, metadata scrub, failure guard)
// ---------------------------------------------------------------------------

it('redacts text operators and /Info metadata from classic PDFs and throws on unredactable inputs', function (): void {
    $dir = makeV11TempDir('anagnosis-redactor-');
    $inputPath = $dir.'/source.pdf';
    $outputPath = $dir.'/redacted.pdf';
    $xrefPath = $dir.'/xref-stream.pdf';
    $malformedPath = $dir.'/malformed.pdf';

    try {
        // MediaBox [0 0 600 800]: top-left normalized box y=[0.05..0.15] => PDF y=[680..760].
        $pageStream = "BT\n/F1 12 Tf\n1 0 0 1 72 720 Tm (CONFIDENTIAL-ALPHA-99) Tj\nET\n"
            ."BT\n/F1 12 Tf\n1 0 0 1 72 200 Tm (PUBLIC-KEEP-VALUE) Tj\nET\n";

        file_put_contents($inputPath, buildV11ClassicPdf([$pageStream], 'SecretAuthorName'));

        $redactor = new PdfRedactor;
        $report = $redactor->redact($inputPath, $outputPath, [
            [
                'page' => 1,
                'bbox' => new BoundingBox(0.05, 0.05, 0.80, 0.10),
                'fill_color' => '#000000',
            ],
        ]);

        expect($report['verified'])->toBeTrue();
        expect($report['redacted_box_count'])->toBe(1);
        expect($report['stripped_operator_count'])->toBeGreaterThan(0);
        expect($report['remaining_glyph_count'])->toBe(0);
        expect($outputPath)->toBeFile();

        $outputBytes = (string) file_get_contents($outputPath);
        expect($outputBytes)->not->toContain('CONFIDENTIAL-ALPHA-99');
        expect($outputBytes)->not->toContain('SecretAuthorName');

        $inspected = (new PurePhpPdfInspector)->extractPages($outputPath);
        expect($inspected[0]['text'] ?? '')->not->toContain('CONFIDENTIAL-ALPHA-99');
        expect($inspected[0]['text'] ?? '')->toContain('PUBLIC-KEEP-VALUE');

        // Compressed cross-reference stream PDF must fail closed.
        file_put_contents($xrefPath, "%PDF-1.5\n1 0 obj\n<< /Type /XRef /Size 2 >>\nstream\n\x00\nendstream\nendobj\n%%EOF\n");
        expect(static fn (): array => $redactor->redact($xrefPath, $dir.'/out-xref.pdf', [
            ['page' => 1, 'bbox' => new BoundingBox(0.1, 0.1, 0.2, 0.1)],
        ]))->toThrow(RedactionVerificationFailedException::class);

        // Malformed non-PDF bytes must also throw RedactionVerificationFailedException.
        file_put_contents($malformedPath, 'not a valid pdf document');
        expect(static fn (): array => $redactor->redact($malformedPath, $dir.'/out-bad.pdf', [
            ['page' => 1, 'bbox' => new BoundingBox(0.1, 0.1, 0.2, 0.1)],
        ]))->toThrow(RedactionVerificationFailedException::class);
    } finally {
        File::deleteDirectory($dir);
    }
});

// ---------------------------------------------------------------------------
// 2. MetadataStripper & PdfUtility (pure-PHP fallbacks + GD image strip)
// ---------------------------------------------------------------------------

it('strips image metadata via GD and performs PDF rotate, crop, stripMetadata, merge, and extractPages without binaries', function (): void {
    $dir = makeV11TempDir('anagnosis-pdf-util-');
    $stripper = new MetadataStripper;
    $utility = new PdfUtility(metadataStripper: $stripper);
    $inspector = new PurePhpPdfInspector;

    try {
        if (extension_loaded('gd')) {
            $imgIn = $dir.'/raw.png';
            $imgOut = $dir.'/clean.png';
            $canvas = imagecreatetruecolor(32, 32);
            expect($canvas)->toBeInstanceOf(GdImage::class);
            imagepng($canvas, $imgIn, 6);
            unset($canvas);

            $resultPath = $stripper->strip($imgIn, $imgOut, 'image/png');
            expect($resultPath)->toBe($imgOut);
            expect($imgOut)->toBeFile();
            expect(filesize($imgOut))->toBeGreaterThan(0);
        }

        $pdfA = $dir.'/a.pdf';
        $pdfB = $dir.'/b.pdf';
        file_put_contents($pdfA, buildV11ClassicPdf([
            "BT /F1 12 Tf 1 0 0 1 72 700 Tm (PAGE-ONE-ALPHA) Tj ET\n",
        ], 'AuthorToRemove'));
        file_put_contents($pdfB, buildV11ClassicPdf([
            "BT /F1 12 Tf 1 0 0 1 72 700 Tm (PAGE-TWO-BETA) Tj ET\n",
        ]));

        $rotated = $utility->rotate($pdfA, $dir.'/rotated.pdf', 90);
        expect((string) file_get_contents($rotated))->toContain('/Rotate 90');

        $cropped = $utility->crop($pdfA, $dir.'/cropped.pdf', new BoundingBox(0.1, 0.1, 0.5, 0.5));
        expect((string) file_get_contents($cropped))->toContain('/CropBox');

        $stripped = $utility->stripMetadata($pdfA, $dir.'/stripped.pdf');
        expect((string) file_get_contents($stripped))->not->toContain('AuthorToRemove');

        $merged = $utility->merge([$pdfA, $pdfB], $dir.'/merged.pdf');
        expect($inspector->inspect($merged)['page_count'])->toBe(2);

        $extracted = $utility->extractPages($merged, $dir.'/page2.pdf', [2]);
        expect($inspector->inspect($extracted)['page_count'])->toBe(1);
        $extractedPages = $inspector->extractPages($extracted);
        expect($extractedPages[0]['text'] ?? '')->toContain('PAGE-TWO-BETA');
    } finally {
        File::deleteDirectory($dir);
    }
});

// ---------------------------------------------------------------------------
// 3. PiiPseudonymizer
// ---------------------------------------------------------------------------

it('pseudonymizes email and IBAN deterministically across document and prompt, restores cleanly, and hides map in __debugInfo', function (): void {
    $pseudonymizer = new PiiPseudonymizer;
    $email = 'contact.person@example.test';
    $iban = 'DE89370400440532013000';

    $masked = $pseudonymizer->pseudonymize(
        documentText: "Contact {$email} or remit to {$iban}. Copy: {$email}.",
        prompt: "Verify {$email} matches {$iban}",
    );

    expect($masked['count'])->toBe(5);
    expect($masked['maskedText'])->toContain('[EMAIL_1]');
    expect($masked['maskedText'])->toContain('[IBAN_1]');
    expect($masked['maskedText'])->not->toContain($email);
    expect($masked['maskedText'])->not->toContain($iban);
    expect($masked['maskedPrompt'])->toContain('[EMAIL_1]');
    expect($masked['maskedPrompt'])->toContain('[IBAN_1]');
    expect($masked['map'])->toBe([
        '[EMAIL_1]' => $email,
        '[IBAN_1]' => $iban,
    ]);

    $restored = $pseudonymizer->restore('Reply to [EMAIL_1] regarding [IBAN_1].', $masked['map']);
    expect($restored)->toBe("Reply to {$email} regarding {$iban}.");

    $debugDump = print_r($pseudonymizer, true);
    expect($debugDump)->not->toContain($email);
    expect($debugDump)->not->toContain($iban);
    expect($pseudonymizer->__debugInfo())->not->toHaveKey('map');
});

// ---------------------------------------------------------------------------
// 4. GdprManager & GdprController
// ---------------------------------------------------------------------------

it('gracefully skips missing optional tables in GdprManager on Tier 1/2 installs', function (): void {
    $manager = new GdprManager;
    $user = makeV11User(109);

    $exported = $manager->exportUserData($user);
    expect($exported['documents'])->toBe([]);
    expect($exported['skipped_tables'])->toContain('ocr_documents', 'ocr_audit_logs', 'ocr_saved_prompts');

    $erased = $manager->eraseUserData($user);
    expect($erased['audit_logs_anonymized'])->toBe(0);
    expect($erased['skipped_tables'])->toContain('ocr_documents', 'ocr_audit_logs', 'ocr_saved_prompts');
});

it('exports and erases user data across Tier 1-4 tables while anonymizing append-only audit logs', function (): void {
    Storage::fake('local');
    migrateV11Tables();

    $subject = makeV11User(101);
    $other = makeV11User(202);

    $ownerType = $subject->getMorphClass();
    Storage::disk('local')->put('ocr/subject/doc.png', 'synthetic-bytes');

    $dossier = OcrDossier::query()->create([
        'owner_type' => $ownerType,
        'owner_id' => $subject->id,
        'title' => 'Subject Dossier',
    ]);

    $batch = OcrBatch::query()->create([
        'owner_type' => $ownerType,
        'owner_id' => $subject->id,
        'status' => BatchStatus::ReadyForReview,
        'total_files' => 1,
        'processed_files' => 1,
        'failed_files' => 0,
    ]);

    $doc = OcrDocument::query()->create([
        'owner_type' => $ownerType,
        'owner_id' => $subject->id,
        'dossier_id' => $dossier->id,
        'original_filename' => 'subject-doc.png',
        'mime_type' => 'image/png',
        'disk' => 'local',
        'original_path' => 'ocr/subject/doc.png',
        'retention_policy' => RetentionPolicy::RetainDays,
        'file_hash' => hash('sha256', 'subject-doc'),
        'page_count' => 1,
    ]);

    $ownedExtraction = OcrExtraction::query()->create([
        'batch_id' => $batch->id,
        'document_id' => $doc->id,
        'status' => ExtractionStatus::NeedsReview,
        'version_lock' => 1,
    ]);

    $otherDoc = OcrDocument::query()->create([
        'owner_type' => $other->getMorphClass(),
        'owner_id' => $other->id,
        'original_filename' => 'other-doc.png',
        'mime_type' => 'image/png',
        'disk' => 'local',
        'retention_policy' => RetentionPolicy::Ephemeral,
        'file_hash' => hash('sha256', 'other-doc'),
        'page_count' => 1,
    ]);

    $sharedExtraction = OcrExtraction::query()->create([
        'document_id' => $otherDoc->id,
        'status' => ExtractionStatus::Committed,
        'approved_by_user_id' => $subject->id,
        'version_lock' => 2,
    ]);

    $softDeletedTemplate = OcrTemplate::query()->create([
        'owner_type' => $ownerType,
        'owner_id' => $subject->id,
        'slug' => 'subject-tpl',
        'name' => 'Subject Template',
        'definition' => ['zones' => []],
    ]);
    $softDeletedTemplate->delete();

    OcrSavedPrompt::query()->create([
        'user_id' => $subject->id,
        'label' => 'My prompt',
        'prompt' => 'Summarize text',
        'default_scope' => ContextScope::TextOnly,
    ]);

    OcrDropLink::query()->create([
        'token_hash' => hash('sha256', 'drop-token'),
        'owner_type' => $ownerType,
        'owner_id' => $subject->id,
        'created_by_user_id' => $subject->id,
        'batch_id' => $batch->id,
        'max_uploads' => 5,
        'upload_count' => 0,
        'expires_at' => now()->addDay(),
    ]);

    OcrDateTrigger::query()->create([
        'owner_type' => $ownerType,
        'owner_id' => $subject->id,
        'document_id' => $doc->id,
        'extraction_id' => $ownedExtraction->id,
        'field_key' => 'due_date',
        'target_date' => '2026-12-31',
        'offset_days' => -7,
        'trigger_at' => now()->addDays(7),
    ]);

    $audit = OcrAuditLog::query()->create([
        'id' => (string) Str::uuid(),
        'user_id' => (string) $subject->id,
        'owner_type' => $ownerType,
        'owner_id' => $subject->id,
        'action' => AuditAction::Scan,
        'driver' => 'fixture',
        'data_locality' => DataLocality::LocalServer,
        'consent_policy_hash' => hash('sha256', 'policy'),
        'ip_hash' => hash('sha256', '198.51.100.5'),
        'metadata' => ['source' => 'unit_test'],
        'created_at' => now(),
    ]);

    $manager = new GdprManager;
    $exported = $manager->exportUserData($subject);

    expect($exported['documents'])->toHaveCount(1);
    expect($exported['templates'])->toHaveCount(1);
    expect($exported['saved_prompts'])->toHaveCount(1);
    expect($exported['batches'])->toHaveCount(1);
    expect($exported['dossiers'])->toHaveCount(1);
    expect($exported['drop_links'])->toHaveCount(1);
    expect($exported['date_triggers'])->toHaveCount(1);
    expect($exported['audit_logs'])->toHaveCount(1);
    expect($exported['extractions'])->toHaveCount(2);

    $erased = $manager->eraseUserData($subject, anonymizeAuditLogs: true);

    expect($erased['deleted'])->toBe([
        'documents' => 1,
        'templates' => 1,
        'saved_prompts' => 1,
        'batches' => 1,
        'extractions' => 1,
        'dossiers' => 1,
        'drop_links' => 1,
        'date_triggers' => 1,
    ]);
    expect($erased['extractions_unlinked'])->toBe(1);
    expect($erased['audit_logs_anonymized'])->toBe(1);
    expect($erased['audit_logs_deleted'])->toBe(0);
    expect($erased['files_deleted'])->toBe(1);

    expect(Storage::disk('local')->exists('ocr/subject/doc.png'))->toBeFalse();
    expect(OcrTemplate::withTrashed()->find($softDeletedTemplate->id))->toBeNull();
    expect($sharedExtraction->fresh()?->approved_by_user_id)->toBeNull();

    // Append-only audit row survives with identifiers anonymized.
    $freshAudit = OcrAuditLog::query()->find($audit->id);
    expect($freshAudit)->not->toBeNull();
    expect($freshAudit?->user_id)->toBeNull();
    expect($freshAudit?->owner_id)->toBeNull();
    expect($freshAudit?->ip_hash)->toBeNull();
    expect($freshAudit?->metadata['gdpr_anonymized'] ?? null)->toBeTrue();
});

it('rejects missing or false confirm on POST /ocr/gdpr/erase with 422 and streams GDPR export attachment', function (): void {
    migrateV11Tables();
    $user = makeV11User(303);

    $this->actingAs($user)
        ->postJson('/ocr/gdpr/erase', [])
        ->assertUnprocessable();

    $this->actingAs($user)
        ->postJson('/ocr/gdpr/erase', ['confirm' => false])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'confirmation_required');

    $this->actingAs($user)
        ->getJson('/ocr/gdpr/export')
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertJsonPath('user_id', '303');
});

// ---------------------------------------------------------------------------
// 5. AI Guards, Grounding, Diff Hunks, and Structured Output Negotiation
// ---------------------------------------------------------------------------

it('enforces AiQuotaGuard 429, ContextBudgetGuard 422, HallucinationGrounder, DiffHunkBuilder, and StructuredOutputNegotiator', function (): void {
    // AiQuotaGuard -> 429
    $cache = new CacheRepository(new ArrayStore);
    $quotaGuard = new AiQuotaGuard(cache: $cache, dailyTokenLimit: 100, dailyRequestLimit: 2);
    $user = makeV11User(12);

    $quotaGuard->recordUsage($user, tokens: 60, requests: 1);
    expect(static fn () => $quotaGuard->check($user, estimatedTokens: 50, requests: 1))
        ->toThrow(AiQuotaExceededException::class);

    try {
        $quotaGuard->check($user, estimatedTokens: 50, requests: 1);
        test()->fail('Expected AiQuotaExceededException.');
    } catch (AiQuotaExceededException $e) {
        expect($e->httpStatus)->toBe(429);
        expect($e->errorCode)->toBe('ai_quota_exceeded');
    }

    $quotaGuard->recordUsage($user, tokens: 10, requests: 1);
    expect(static fn () => $quotaGuard->check($user, estimatedTokens: 1, requests: 1))
        ->toThrow(AiQuotaExceededException::class);

    // ContextBudgetGuard -> 422
    $budgetGuard = new ContextBudgetGuard;
    $oversizedRequest = new AiRequest(prompt: str_repeat('word ', 200));
    $smallLimits = new AiProviderLimits(maxContextTokens: 50, maxOutputTokens: 20, maxImagesPerRequest: 1);

    try {
        $budgetGuard->assertWithinBudget($oversizedRequest, $smallLimits, 'fake');
        test()->fail('Expected AiContextBudgetExceededException.');
    } catch (AiContextBudgetExceededException $e) {
        expect($e->httpStatus)->toBe(422);
        expect($e->errorCode)->toBe('ai_context_budget_exceeded');
    }

    // HallucinationGrounder
    $ocrResult = OcrResult::mock(text: 'Reference REF-2026 Total 1,234.56 EUR');
    $grounder = new HallucinationGrounder;
    $report = $grounder->verify([
        'reference' => 'REF-2026',
        'amount' => '1234.56',
        'hallucinated' => 'REF-9999',
    ], $ocrResult);

    expect($report['reference']['grounded'])->toBeTrue();
    expect($report['amount']['grounded'])->toBeTrue();
    expect($report['hallucinated']['grounded'])->toBeFalse();
    expect($report['hallucinated']['badge'])->toBe(HallucinationGrounder::UNVERIFIED_BADGE);
    expect($report['hallucinated']['badge'])->toBe('unverified_not_found_on_page');

    // DiffHunkBuilder
    $builder = new DiffHunkBuilder;
    $original = "line one\nold two\nline three\nold four";
    $proposed = "line one\nnew two\nline three\nnew four";
    $hunks = $builder->build($original, $proposed);
    $changedHunks = array_values(array_filter($hunks, static fn (array $h): bool => $h['type'] !== 'equal'));
    expect($changedHunks)->toHaveCount(2);

    $partial = $builder->applyAcceptedHunks($original, $hunks, [$changedHunks[0]['id']]);
    expect($partial)->toBe("line one\nnew two\nline three\nold four");

    // StructuredOutputNegotiator
    $negotiator = new StructuredOutputNegotiator;
    $schema = [
        'type' => 'object',
        'properties' => [
            'code' => ['type' => 'string'],
            'count' => ['type' => 'integer'],
        ],
        'required' => ['code', 'count'],
    ];

    $nativeReq = $negotiator->negotiateRequest(new AiRequest(prompt: 'Extract'), new TestNonStructuredAiProvider(true), $schema);
    expect($nativeReq->metadata['structured_output_mode'])->toBe('json_schema');
    expect($nativeReq->responseSchema['additionalProperties'] ?? null)->toBeFalse();

    $fencedReq = $negotiator->negotiateRequest(new AiRequest(prompt: 'Extract'), new TestNonStructuredAiProvider(false), $schema);
    expect($fencedReq->metadata['structured_output_mode'])->toBe('prompt_fence');
    expect($fencedReq->systemPrompt)->toContain('```json');

    $parsed = $negotiator->parseAndValidate("```json\n{\"code\":\"AB-1\",\"count\":3}\n```", $schema);
    expect($parsed)->toBe(['code' => 'AB-1', 'count' => 3]);

    expect(static fn (): array => $negotiator->parseAndValidate('{"code":"AB-1","count":"wrong"}', $schema))
        ->toThrow(OcrException::class);
});

// ---------------------------------------------------------------------------
// 6. RemoteHttpDriver + CircuitBreaker + __debugInfo token redaction
// ---------------------------------------------------------------------------

it('supports RemoteHttpDriver sync, async_poll, circuit breaker tripping, and token redaction', function (): void {
    $dir = makeV11TempDir('anagnosis-remote-');
    $samplePath = $dir.'/sample.png';
    file_put_contents($samplePath, makeV11SamplePngBytes());

    try {
        $input = OcrDocumentInput::fromPath($samplePath, 'sample.png', 'image/png');
        $options = new OcrOptions;
        $secretToken = 'tok_super_secret_value_12345';

        // Sync mode
        Http::fake([
            'https://ocr.internal.test/scan' => Http::response(['text' => 'REMOTE SYNC TEXT', 'confidence' => 0.91], 200),
            'https://ocr.internal.test/async' => Http::response(['status' => 'queued', 'job_id' => 'job-42'], 202),
            'https://ocr.internal.test/async/jobs/job-42' => Http::sequence()
                ->push(['status' => 'processing'], 200)
                ->push(['status' => 'completed', 'result' => ['text' => 'REMOTE ASYNC TEXT', 'confidence' => 0.88]], 200),
            'https://ocr.internal.test/fail' => Http::response(['error' => 'upstream down'], 503),
        ]);

        $syncDriver = new RemoteHttpDriver(
            config: [
                'endpoint' => 'https://ocr.internal.test/scan',
                'token' => $secretToken,
                'mode' => 'sync',
            ],
            circuitBreaker: new CircuitBreaker(new CacheRepository(new ArrayStore), failureThreshold: 2, cooldownSeconds: 60),
        );

        $syncResult = $syncDriver->scan($input, $options);
        expect($syncResult->text)->toBe('REMOTE SYNC TEXT');
        expect($syncResult->trace->driver)->toBe('remote_http');

        // Token must never appear in __debugInfo or print_r.
        $debug = $syncDriver->__debugInfo();
        expect($debug['token'])->not->toBe($secretToken);
        expect(print_r($syncDriver, true))->not->toContain($secretToken);

        // Async poll mode
        $asyncDriver = new RemoteHttpDriver(
            config: [
                'endpoint' => 'https://ocr.internal.test/async',
                'token' => $secretToken,
                'mode' => 'async_poll',
                'poll_interval_ms' => 0,
                'max_poll_attempts' => 5,
            ],
            circuitBreaker: new CircuitBreaker(new CacheRepository(new ArrayStore), failureThreshold: 2, cooldownSeconds: 60),
        );

        $asyncResult = $asyncDriver->scan($input, $options);
        expect($asyncResult->text)->toBe('REMOTE ASYNC TEXT');

        // CircuitBreaker trip
        $breaker = new CircuitBreaker(new CacheRepository(new ArrayStore), failureThreshold: 2, cooldownSeconds: 60);
        $failingDriver = new RemoteHttpDriver(
            config: [
                'endpoint' => 'https://ocr.internal.test/fail',
                'mode' => 'sync',
                'breaker_key' => 'test:fail',
            ],
            circuitBreaker: $breaker,
        );

        expect(static fn () => $failingDriver->scan($input, $options))->toThrow(OcrException::class);
        expect(static fn () => $failingDriver->scan($input, $options))->toThrow(OcrException::class);
        expect($breaker->isOpen('test:fail'))->toBeTrue();

        try {
            $failingDriver->scan($input, $options);
            test()->fail('Expected circuit breaker open exception.');
        } catch (OcrException $e) {
            expect($e->httpStatus)->toBe(503);
            expect($e->errorCode)->toBe('remote_http_circuit_open');
        }
    } finally {
        File::deleteDirectory($dir);
    }
});

// ---------------------------------------------------------------------------
// 7. ChunkedUploadAction & HTTP routes (initiate -> append -> complete -> abort + traversal/cap)
// ---------------------------------------------------------------------------

it('handles chunked upload initiate, append, complete, abort, traversal rejection, cap enforcement, and ownership denial', function (): void {
    Storage::fake('local');
    $chunkDir = makeV11TempDir('anagnosis-chunks-');
    config()->set('ocr.storage.scratch_path', $chunkDir);
    config()->set('ocr.limits.max_chunk_total_kb', 2);

    $owner = makeV11User(41);
    $intruder = makeV11User(42);
    $pngBytes = makeV11SamplePngBytes();
    $splitAt = intdiv(strlen($pngBytes), 2);
    $part0 = substr($pngBytes, 0, $splitAt);
    $part1 = substr($pngBytes, $splitAt);

    try {
        // Initiate -> append -> complete via HTTP routes.
        $init = $this->actingAs($owner)
            ->postJson('/ocr/scans/chunks', [
                'expected_total_bytes' => strlen($pngBytes),
                'original_filename' => 'chunked.png',
            ])
            ->assertCreated();
        $uploadId = (string) $init->json('upload_id');
        expect(Str::isUuid($uploadId))->toBeTrue();

        // Intruder cannot append to another owner's session.
        $this->actingAs($intruder)
            ->call('POST', "/ocr/scans/chunks/{$uploadId}?chunk_index=0", [], [], [], [], $part0)
            ->assertForbidden();

        $this->actingAs($owner)
            ->call('POST', "/ocr/scans/chunks/{$uploadId}?chunk_index=0", [], [], [], [], $part0)
            ->assertOk()
            ->assertJsonPath('total_chunks', 1);

        $this->actingAs($owner)
            ->call('POST', "/ocr/scans/chunks/{$uploadId}?chunk_index=1", [], [], [], [], $part1)
            ->assertOk()
            ->assertJsonPath('total_chunks', 2);

        $this->actingAs($owner)
            ->postJson("/ocr/scans/chunks/{$uploadId}/complete", [
                'driver' => 'fixture',
                'original_filename' => 'chunked.png',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'completed');

        // Abort flow.
        $abortId = (string) $this->actingAs($owner)
            ->postJson('/ocr/scans/chunks', ['original_filename' => 'abort-me.png'])
            ->assertCreated()
            ->json('upload_id');

        $this->actingAs($owner)
            ->deleteJson("/ocr/scans/chunks/{$abortId}")
            ->assertOk()
            ->assertJsonPath('aborted', true);

        // Traversal / non-UUID upload ID rejection + max_chunk_total_kb cap.
        $manager = new ChunkedUploadManager(basePath: $chunkDir.'/direct', maxTotalKb: 1);
        expect(static fn () => $manager->appendChunk('../escape', 0, 'data'))
            ->toThrow(SecurityViolationException::class);
        expect(static fn () => $manager->initiate(expectedTotalBytes: 2048))
            ->toThrow(SecurityViolationException::class);

        $capped = $manager->initiate(expectedTotalBytes: 512, ownerId: 'owner:1');
        expect(static fn () => $manager->appendChunk($capped['upload_id'], 0, str_repeat('X', 1500), 'owner:1'))
            ->toThrow(SecurityViolationException::class);

        expect(app(ChunkedUploadAction::class))->toBeInstanceOf(ChunkedUploadAction::class);
    } finally {
        File::deleteDirectory($chunkDir);
    }
});

// ---------------------------------------------------------------------------
// 8. ExtractionCrudActions & HTTP routes (optimistic lock 409, PATCH, approve, notes, heartbeat, DELETE)
// ---------------------------------------------------------------------------

it('enforces optimistic version_lock 409, PATCH, approve, notes, heartbeat version_lock, and DELETE variants on extractions', function (): void {
    migrateV11Tables();
    $owner = makeV11User(51);
    $other = makeV11User(52);
    $reviewBatch = OcrBatch::query()->create([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getAuthIdentifier(),
        'status' => BatchStatus::ReadyForReview,
        'total_files' => 2,
        'processed_files' => 2,
        'failed_files' => 0,
    ]);
    $extraction = seedOwnedExtractionFixture($owner, batchId: $reviewBatch->id);

    // Heartbeat returns version_lock.
    $this->actingAs($owner)
        ->postJson("/ocr/extractions/{$extraction->id}/heartbeat")
        ->assertOk()
        ->assertJsonPath('extraction_id', $extraction->id)
        ->assertJsonPath('version_lock', 1);

    // Heartbeat held by another active reviewer fails with 409 optimistic_lock_conflict.
    $otherDoc = OcrDocument::query()->create([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getAuthIdentifier(),
        'original_filename' => 'locked-doc.png',
        'mime_type' => 'image/png',
        'disk' => 'local',
        'retention_policy' => RetentionPolicy::Ephemeral,
        'file_hash' => hash('sha256', (string) Str::uuid()),
        'page_count' => 1,
    ]);
    $lockedExtraction = OcrExtraction::query()->create([
        'document_id' => $otherDoc->id,
        'status' => ExtractionStatus::NeedsReview,
        'locked_by_user_id' => $other->id,
        'locked_at' => now(),
        'version_lock' => 3,
    ]);
    $this->actingAs($owner)
        ->postJson("/ocr/extractions/{$lockedExtraction->id}/heartbeat")
        ->assertStatus(409)
        ->assertJsonPath('code', 'optimistic_lock_conflict')
        ->assertJsonPath('current_version', 3)
        ->assertJsonPath('version_lock', 3);

    // Stale PATCH returns 409 optimistic_lock_conflict with both current_version and version_lock.
    $this->actingAs($owner)
        ->patchJson("/ocr/extractions/{$extraction->id}", [
            'version_lock' => 99,
            'mapped_payload' => ['reference_code' => 'STALE'],
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'optimistic_lock_conflict')
        ->assertJsonPath('current_version', 1)
        ->assertJsonPath('version_lock', 1);

    // Valid PATCH increments version_lock to 2.
    $this->actingAs($owner)
        ->patchJson("/ocr/extractions/{$extraction->id}", [
            'version_lock' => 1,
            'mapped_payload' => ['reference_code' => 'UPDATED-2'],
        ])
        ->assertOk()
        ->assertJsonPath('version_lock', 2)
        ->assertJsonPath('mapped_payload.reference_code', 'UPDATED-2');

    // Add reviewer note.
    $this->actingAs($owner)
        ->postJson("/ocr/extractions/{$extraction->id}/notes", [
            'note' => 'Verified reference code manually.',
        ])
        ->assertOk()
        ->assertJsonPath('reviewer_notes.0.note', 'Verified reference code manually.');

    // Approve advances status and increments version_lock to 3.
    $second = seedOwnedExtractionFixture($owner, batchId: $reviewBatch->id);
    $this->actingAs($owner)
        ->postJson("/ocr/extractions/{$extraction->id}/approve", ['version_lock' => 2])
        ->assertOk()
        ->assertJsonPath('extraction.status', 'committed')
        ->assertJsonPath('extraction.version_lock', 3)
        ->assertJsonPath('next_extraction_id', $second->id);

    // Another user cannot access or mutate owner's extraction.
    $this->actingAs($other)
        ->getJson("/ocr/extractions/{$second->id}")
        ->assertNotFound();

    // DELETE with stale version_lock returns 409.
    $this->actingAs($owner)
        ->deleteJson("/ocr/extractions/{$second->id}?version_lock=99")
        ->assertStatus(409)
        ->assertJsonPath('code', 'optimistic_lock_conflict')
        ->assertJsonPath('current_version', 1)
        ->assertJsonPath('version_lock', 1);

    // DELETE with delete: false rejects without deleting.
    $this->actingAs($owner)
        ->deleteJson("/ocr/extractions/{$second->id}", [
            'version_lock' => 1,
            'delete' => false,
            'reason' => 'Unreadable scan',
        ])
        ->assertOk()
        ->assertJsonPath('deleted', false)
        ->assertJsonPath('extraction.status', 'rejected')
        ->assertJsonPath('extraction.version_lock', 2);

    // DELETE with query version_lock removes record.
    $this->actingAs($owner)
        ->deleteJson("/ocr/extractions/{$second->id}?version_lock=2")
        ->assertOk()
        ->assertJsonPath('deleted', true);
    expect(OcrExtraction::query()->find($second->id))->toBeNull();

    // DELETE with body version_lock removes record.
    $third = seedOwnedExtractionFixture($owner);
    $this->actingAs($owner)
        ->deleteJson("/ocr/extractions/{$third->id}", ['version_lock' => 1])
        ->assertOk()
        ->assertJsonPath('deleted', true);
    expect(OcrExtraction::query()->find($third->id))->toBeNull();

    // Action-level conflict check when version_lock missing.
    $fourth = seedOwnedExtractionFixture($owner);
    expect(static fn () => app(ExtractionCrudActions::class)->update($fourth->id, [], $owner))
        ->toThrow(OptimisticLockConflictException::class);
});

// ---------------------------------------------------------------------------
// 9. Template variants, simulate, drift, inheritance, fallbacks, split, filename, parsers, rules, outlier, duplicate, encrypted disk
// ---------------------------------------------------------------------------

it('supports template variant CRUD, impact simulation, drift analysis, and inheritance cycle detection', function (): void {
    Event::fake([OcrTemplateDriftDetected::class]);
    migrateV11Tables();
    config()->set('ocr.templates.store', 'database');

    $owner = makeV11User(61);
    $intruder = makeV11User(62);
    $store = app(DatabaseTemplateStore::class);

    $saved = $store->save(new OcrTemplateData(
        id: null,
        slug: 'monthly-form',
        name: 'Monthly Form',
        definition: [
            'zones' => [
                [
                    'id' => 'z_ref',
                    'type' => 'field',
                    'key' => 'ref_code',
                    'label' => 'Reference',
                    'page_target' => 1,
                    'bbox' => ['x' => 0.05, 'y' => 0.02, 'w' => 0.45, 'h' => 0.08],
                    'strategy' => 'zone',
                ],
            ],
        ],
    ), $owner);

    $variantActions = app(TemplateVariantCrudActions::class);
    $variant = $variantActions->store($saved->slug, [
        'label' => 'Compact variant',
        'definition' => $saved->definition,
    ], $owner);

    expect($variantActions->index($saved->slug, $owner))->toHaveCount(1);
    $updated = $variantActions->update($saved->slug, $variant->id, ['label' => 'Compact v2', 'is_active' => false], $owner);
    expect($updated->label)->toBe('Compact v2');
    expect($updated->is_active)->toBeFalse();

    expect(static fn () => $variantActions->index($saved->slug, $intruder))
        ->toThrow(OcrException::class);

    $variantActions->destroy($saved->slug, $variant->id, $owner);
    expect($variantActions->index($saved->slug, $owner))->toHaveCount(0);

    // SimulateTemplateAction dry-run
    $snapshot = OcrResult::mock(text: 'REF-ALPHA-10');
    $simReport = app(SimulateTemplateAction::class)->simulate($saved->slug, [
        ['id' => 'snap-1', 'label' => 'Baseline', 'result' => $snapshot, 'expected_fields' => ['ref_code' => 'REF-ALPHA-10']],
    ], null, $owner);
    expect($simReport['snapshot_count'])->toBe(1);

    // DriftAnalyzer
    $drift = (new DriftAnalyzer(threshold: 0.25, minSamples: 1))->analyze($saved, [
        [
            'zone_id' => 'z_ref',
            'field_key' => 'ref_code',
            'page' => 1,
            'overridden' => true,
            'corrected_bbox' => ['x' => 0.12, 'y' => 0.04, 'w' => 0.40, 'h' => 0.08],
        ],
    ], dispatchEvent: true);

    expect($drift['drift_detected'])->toBeTrue();
    expect($drift['drifted_fields'])->toBe(['ref_code']);
    expect($drift['heatmap'])->toHaveCount(1);
    expect($drift['zones'][0]['suggested_patch'])->not->toBeNull();
    Event::assertDispatched(OcrTemplateDriftDetected::class);

    $patched = (new DriftAnalyzer)->applyPatch($saved, $drift['zones'][0]['suggested_patch']);
    expect($patched->definition['zones'][0]['bbox']['x'])->toBe(0.12);

    // TemplateInheritanceResolver (merge + cycle detection)
    $parent = new OcrTemplateData(
        id: 'tpl-parent',
        slug: 'parent',
        name: 'Parent',
        definition: [
            'zones' => [['id' => 'z_a', 'type' => 'field', 'key' => 'a', 'bbox' => ['x' => 0.1, 'y' => 0.1, 'w' => 0.2, 'h' => 0.05]]],
        ],
        autoTags: ['base'],
    );
    $child = new OcrTemplateData(
        id: 'tpl-child',
        slug: 'child',
        name: 'Child',
        parentTemplateId: 'tpl-parent',
        definition: [
            'zones' => [['id' => 'z_b', 'type' => 'field', 'key' => 'b', 'bbox' => ['x' => 0.1, 'y' => 0.2, 'w' => 0.2, 'h' => 0.05]]],
        ],
        autoTags: ['child'],
    );

    $resolver = new TemplateInheritanceResolver;
    $resolved = $resolver->resolve($child, [$parent, $child]);
    expect($resolved->definition['zones'])->toHaveCount(2);
    expect($resolved->autoTags)->toBe(['base', 'child']);

    $cycleA = new OcrTemplateData(id: 'cyc-a', slug: 'cyc-a', name: 'A', parentTemplateId: 'cyc-b', definition: ['zones' => []]);
    $cycleB = new OcrTemplateData(id: 'cyc-b', slug: 'cyc-b', name: 'B', parentTemplateId: 'cyc-a', definition: ['zones' => []]);
    expect(static fn () => $resolver->resolve($cycleA, [$cycleA, $cycleB]))
        ->toThrow(InvalidArgumentException::class, 'cycle');
});

it('covers FallbackChainExtractor, PerPageSplitter, and FilenamePatternFormatter Windows reserved/traversal guards', function (): void {
    $word = new OcrWord('CODE-77', 0.96, new BoundingBox(0.10, 0.10, 0.20, 0.05));
    $line = new OcrLine('CODE-77', 0.96, new BoundingBox(0.10, 0.10, 0.20, 0.05), [$word]);
    $page1 = new OcrPageResult(1, 1000, 1400, PageSourceType::OcrImage, false, 0.08, 0, 0.96, [], [$line], [$word]);
    $blankPage = new OcrPageResult(2, 1000, 1400, PageSourceType::OcrImage, true, 0.0, 0, 0.0);
    $word3 = new OcrWord('SECTION', 0.92, new BoundingBox(0.10, 0.10, 0.20, 0.05));
    $page3 = new OcrPageResult(3, 1000, 1400, PageSourceType::OcrImage, false, 0.08, 0, 0.92, [], [], [$word3]);

    $result = OcrResult::mock(text: 'CODE-77', pages: [$page1, $blankPage, $page3]);
    $template = new OcrTemplateData(
        id: 'fb-tpl',
        slug: 'fb-tpl',
        name: 'Fallback Template',
        mode: TemplateMode::PerPage,
        definition: [
            'zones' => [
                [
                    'id' => 'z_code',
                    'type' => 'field',
                    'key' => 'code',
                    'page_target' => 1,
                    'bbox' => ['x' => 0.70, 'y' => 0.70, 'w' => 0.20, 'h' => 0.05],
                    'strategy' => 'zone',
                    'fallbacks' => [
                        ['strategy' => 'regex', 'pattern' => '/(CODE-\d+)/'],
                    ],
                ],
            ],
        ],
    );

    $extracted = (new FallbackChainExtractor)->extractAll($result, $template);
    expect($extracted['fields']['code'])->toBe('CODE-77');
    expect($extracted['results']['code']['winning_strategy'])->toBe('regex');
    expect($extracted['results']['code']['winning_step'])->toBe(1);

    $split = (new PerPageSplitter)->split($result, $template, dropBlankSeparators: true);
    expect($split['segments'])->toHaveCount(2);
    expect($split['dropped_blank_pages'])->toBe([2]);

    $formatter = new FilenamePatternFormatter;
    $reservedCon = $formatter->sanitizeFilename('CON', 'pdf');
    $reservedNul = $formatter->sanitizeFilename('NUL.txt');
    $traversal = $formatter->format('../../{name}', ['name' => '../secret\\path'], extension: 'pdf');

    expect($reservedCon)->toBe('_CON.pdf');
    expect($reservedNul)->toBe('_NUL.txt');
    expect($traversal)->not->toContain('..');
    expect($traversal)->not->toContain('/');
    expect($traversal)->not->toContain('\\');
});

it('covers LocaleNumberParser, UnitConverter, SynonymMapper, FieldSplitCombine, validation rules, OutlierDetector, DuplicateDetector, and EncryptedDiskWrapper', function (): void {
    // LocaleNumberParser
    $parser = new LocaleNumberParser;
    expect($parser->parse('1.234,56', 'de_DE'))->toBe('1234.56');
    expect($parser->parse('1,234.56', 'en_US'))->toBe('1234.56');
    expect($parser->parse("1\u{202F}234,56", 'fr_FR'))->toBe('1234.56');
    expect($parser->parseWithCurrency('(€ 1.234,50)', 'de_DE'))->toBe([
        'value' => '-1234.50',
        'currency' => 'EUR',
        'is_negative' => true,
    ]);

    // UnitConverter
    $units = new UnitConverter;
    expect($units->convert('2.5', 'kg', 'g', 2))->toBe('2500');
    expect($units->convert('1', 'm', 'cm', 0))->toBe('100');
    expect($units->tryConvert('1', 'kg', 'cm'))->toBeNull();

    // SynonymMapper
    $synonyms = new SynonymMapper(['pending_review' => ['in review', 'awaiting check']]);
    expect($synonyms->map('  IN   REVIEW '))->toBe('pending_review');
    expect($synonyms->resolve('in reviev', fuzzyThreshold: 0.8)['match_type'])->toBe('fuzzy');

    // FieldSplitCombine
    $splitter = new FieldSplitCombine;
    expect($splitter->split('alpha beta gamma', ['first', 'rest']))->toBe(['first' => 'alpha', 'rest' => 'beta gamma']);
    expect($splitter->combine(['one', '  ', null, 'two'], '-'))->toBe('one-two');
    expect($splitter->combineTemplate('{first}, , {last}', ['first' => 'Ada', 'last' => '']))->toBe('Ada');

    // OcrMinConfidence
    $lowConfValidator = Validator::make(
        ['code' => 'ABC'],
        ['code' => [OcrMinConfidence::forField(0.85, 0.55, manuallyVerified: false)]],
    );
    expect($lowConfValidator->fails())->toBeTrue();

    $verifiedValidator = Validator::make(
        ['code' => 'ABC'],
        ['code' => [OcrMinConfidence::forField(0.85, 0.55, manuallyVerified: true)]],
    );
    expect($verifiedValidator->passes())->toBeTrue();

    // OcrValidChecksum (IBAN, Luhn, EAN-13, ISBN-13)
    expect(OcrValidChecksum::isValidIban('DE89370400440532013000'))->toBeTrue();
    expect(OcrValidChecksum::isValidIban('DE00370400440532013000'))->toBeFalse();
    expect(OcrValidChecksum::isValidLuhn('79927398713'))->toBeTrue();
    expect(OcrValidChecksum::isValidLuhn('79927398714'))->toBeFalse();
    expect(OcrValidChecksum::isValidEan13('4006381333931'))->toBeTrue();
    expect(OcrValidChecksum::isValidEan13('4006381333932'))->toBeFalse();
    expect(OcrValidChecksum::isValidIsbn13('9780306406157'))->toBeTrue();
    expect(OcrValidChecksum::isValidIsbn13('9780306406158'))->toBeFalse();

    // OutlierDetector (soft warnings only)
    $outliers = new OutlierDetector;
    expect($outliers->detect(500, [10, 11, 12, 11, 10, 12], 'iqr')['code'] ?? null)->toBe('outlier_iqr');
    expect($outliers->detect(500, [10, 11, 12, 11, 10, 12], 'z_score')['code'] ?? null)->toBe('outlier_z_score');
    expect($outliers->detect(100, [10, 11, 12], 'ratio')['code'] ?? null)->toBe('outlier_ratio');
    expect($outliers->detect(11, [10, 11, 12, 11, 10, 12], 'iqr'))->toBeNull();

    // DuplicateDetector
    $dupDetector = new DuplicateDetector;
    $hash = hash('sha256', 'same-content');
    $exactMatch = $dupDetector->findDuplicate($hash, 'text one two three', [
        ['document_id' => 'doc-1', 'file_hash' => $hash],
    ]);
    expect($exactMatch?->reason)->toBe('file_hash');

    $fp = $dupDetector->computeTextFingerprint('alpha beta gamma delta epsilon zeta eta theta');
    $nearMatch = $dupDetector->findDuplicate(hash('sha256', 'other'), 'alpha beta gamma delta epsilon zeta eta theta', [
        ['document_id' => 'doc-2', 'file_hash' => hash('sha256', 'orig'), 'text_fingerprint' => $fp],
    ]);
    expect($nearMatch?->reason)->toBe('text_similarity');
    expect($nearMatch?->similarity)->toBe(1.0);

    // EncryptedDiskWrapper (round-trip, wrong-key, AAD path swap)
    Storage::fake('secure');
    $disk = Storage::disk('secure');
    $wrapper = new EncryptedDiskWrapper($disk, secret: 'primary-secret-key-0123456789');
    $wrongKey = new EncryptedDiskWrapper($disk, secret: 'wrong-secret-key-0123456789');

    $wrapper->put('docs/a.txt', 'sensitive-payload');
    expect($disk->get('docs/a.txt'))->not->toContain('sensitive-payload');
    expect($wrapper->get('docs/a.txt'))->toBe('sensitive-payload');
    expect(static fn () => $wrongKey->get('docs/a.txt'))->toThrow(SecurityViolationException::class);

    $disk->put('docs/b.txt', (string) $disk->get('docs/a.txt'));
    expect(static fn () => $wrapper->get('docs/b.txt'))->toThrow(SecurityViolationException::class);
});

// ---------------------------------------------------------------------------
// 10 & 11. Commands: LangInstallCommand, StateExportCommand, StateImportCommand, BenchmarkCommand
// ---------------------------------------------------------------------------

it('rejects invalid or mismatched --sha256 in ocr:lang:install and installs verified local pack', function (): void {
    $dir = makeV11TempDir('anagnosis-lang-');
    $sourcePath = $dir.'/eng.traineddata';
    $targetDir = $dir.'/tessdata';
    file_put_contents($sourcePath, 'fake-traineddata-content');
    $validSha = (string) hash_file('sha256', $sourcePath);
    $wrongSha = str_repeat('a', 64);

    try {
        $this->artisan('ocr:lang:install', [
            'lang' => 'eng',
            '--dir' => $targetDir,
            '--source' => $sourcePath,
            '--sha256' => 'not-a-sha256',
        ])->assertFailed();
        expect($targetDir.'/eng.traineddata')->not->toBeFile();

        $this->artisan('ocr:lang:install', [
            'lang' => 'eng',
            '--dir' => $targetDir,
            '--source' => $sourcePath,
            '--sha256' => $wrongSha,
        ])->assertFailed();
        expect($targetDir.'/eng.traineddata')->not->toBeFile();

        $this->artisan('ocr:lang:install', [
            'lang' => 'eng',
            '--dir' => $targetDir,
            '--source' => $sourcePath,
            '--sha256' => $validSha,
        ])->assertSuccessful();
        expect($targetDir.'/eng.traineddata')->toBeFile();
    } finally {
        File::deleteDirectory($dir);
    }
});

it('round-trips ocr:state:export and ocr:state:import and executes ocr:benchmark cleanly', function (): void {
    migrateV11Tables();
    $dir = makeV11TempDir('anagnosis-state-');
    $snapshotPath = $dir.'/state.json';

    try {
        $tpl = OcrTemplate::query()->create([
            'slug' => 'state-tpl',
            'name' => 'State Template',
            'ocr_profile' => OcrProfile::Balanced,
            'mode' => TemplateMode::Standard,
            'schema_version' => 1,
            'version' => 1,
            'definition' => ['zones' => []],
        ]);
        $dossier = OcrDossier::query()->create(['title' => 'State Dossier']);
        $prompt = OcrSavedPrompt::query()->create([
            'user_id' => '99',
            'label' => 'Saved',
            'prompt' => 'Summarize',
            'default_scope' => ContextScope::TextOnly,
        ]);
        $batch = OcrBatch::query()->create([
            'status' => BatchStatus::Pending,
            'total_files' => 1,
            'processed_files' => 0,
            'failed_files' => 0,
        ]);

        $this->artisan('ocr:state:export', ['path' => $snapshotPath])->assertSuccessful();
        expect($snapshotPath)->toBeFile();

        $decoded = json_decode((string) file_get_contents($snapshotPath), true, 512, JSON_THROW_ON_ERROR);
        expect($decoded['format'])->toBe('anagnosis-state');
        expect($decoded['schema_version'])->toBe(1);

        // Skipping existing records without --force
        $this->artisan('ocr:state:import', ['path' => $snapshotPath])
            ->expectsOutputToContain('0 imported, 4 skipped')
            ->assertSuccessful();

        $tpl->forceDelete();
        $dossier->delete();
        $prompt->delete();
        $batch->delete();

        $this->artisan('ocr:state:import', ['path' => $snapshotPath])
            ->expectsOutputToContain('4 imported, 0 skipped')
            ->assertSuccessful();

        expect(OcrTemplate::query()->where('slug', 'state-tpl')->exists())->toBeTrue();
        expect(OcrDossier::query()->where('title', 'State Dossier')->exists())->toBeTrue();

        $this->artisan('ocr:benchmark', ['--driver' => 'fixture', '--profile' => 'balanced', '--iterations' => 2])
            ->assertSuccessful();
    } finally {
        File::deleteDirectory($dir);
    }
});

// ---------------------------------------------------------------------------
// 12. HasOcrDocuments trait, Notifications, and optional bridges fallbacks
// ---------------------------------------------------------------------------

it('wires HasOcrDocuments trait, PII-safe notifications, and unavailable optional bridge fallbacks', function (): void {
    migrateV11Tables();
    Schema::create('test_host_owners', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });

    try {
        $host = TestHostDocumentOwner::query()->create(['name' => 'Alpha Owner']);
        $firstDoc = OcrDocument::query()->create([
            'ocrable_type' => $host->getMorphClass(),
            'ocrable_id' => $host->getKey(),
            'original_filename' => 'first.png',
            'mime_type' => 'image/png',
            'disk' => 'local',
            'retention_policy' => RetentionPolicy::Ephemeral,
            'file_hash' => hash('sha256', 'first'),
            'page_count' => 1,
        ]);
        $secondDoc = OcrDocument::query()->create([
            'ocrable_type' => $host->getMorphClass(),
            'ocrable_id' => $host->getKey(),
            'original_filename' => 'second.png',
            'mime_type' => 'image/png',
            'disk' => 'local',
            'retention_policy' => RetentionPolicy::Ephemeral,
            'file_hash' => hash('sha256', 'second'),
            'page_count' => 1,
        ]);

        expect($host->ocrDocuments()->count())->toBe(2);
        expect($host->latestOcrDocument()->first()?->id)->toBeIn([$firstDoc->id, $secondDoc->id]);

        // 3 Notifications
        $notifiable = makeV11User(77);
        $batchNotif = new OcrBatchCompletedNotification('batch-1', BatchStatus::Completed, 3, 3, 0, 'record');
        expect($batchNotif->via($notifiable))->toBe(['database']);
        expect($batchNotif->toArray($notifiable)['type'])->toBe('ocr_batch_completed');
        expect($batchNotif->toMail($notifiable)->subject)->toContain('completed');

        $reviewNotif = new OcrReviewRequiredNotification('ext-1', 'doc-1', 'record', 'batch-1', 0.72, 1, 2);
        expect($reviewNotif->toArray($notifiable)['type'])->toBe('ocr_review_required');
        expect($reviewNotif->toMail($notifiable)->subject)->toContain('review');

        $driftEvent = new OcrTemplateDriftDetected('tpl-1', 'monthly-form', 0.4, 0.25, ['ref_code']);
        $driftNotif = OcrTemplateDriftDetectedNotification::fromEvent($driftEvent);
        expect($driftNotif->toArray($notifiable)['type'])->toBe('ocr_template_drift_detected');
        expect($driftNotif->toMail($notifiable)->subject)->toContain('monthly-form');

        // Bridges graceful fallbacks when optional packages are absent
        expect(SpatieMediaBridge::isAvailable())->toBeFalse();
        expect(SpatieMediaBridge::isMediaObject(new stdClass))->toBeFalse();

        $health = new SpatieHealthCheck;
        expect(SpatieHealthCheck::isAvailable())->toBeFalse();
        expect($health->toSpatieResult())->toBeNull();
        expect($health->run())->toHaveKeys(['status', 'summary', 'checks']);

        expect(PennantFeatures::isAvailable())->toBeFalse();
        config()->set('ocr.features.templates', false);
        expect(PennantFeatures::enabled(PennantFeatures::TEMPLATES))->toBeFalse();
        expect(PennantFeatures::disabled(PennantFeatures::TEMPLATES))->toBeTrue();
    } finally {
        Schema::dropIfExists('test_host_owners');
    }
});

// ---------------------------------------------------------------------------
// 13. Route parity between routes/web.php and routes/api.php (74 routes each)
// ---------------------------------------------------------------------------

it('registers full route parity of 74 routes each across routes/web.php and routes/api.php', function (): void {
    $extractRoutes = static function (string $filePath): array {
        $source = (string) file_get_contents($filePath);
        preg_match_all(
            "/Route::(get|post|put|patch|delete)\(\s*'([^']+)'\s*,[\s\S]*?->name\(\s*'([^']+)'\s*\)/",
            $source,
            $matches,
            PREG_SET_ORDER,
        );

        $routes = [];
        foreach ($matches as $match) {
            $name = preg_replace('/^api\./', '', $match[3]);
            $routes[] = [
                'method' => strtoupper($match[1]),
                'uri' => $match[2],
                'name' => $name,
            ];
        }

        return $routes;
    };

    $root = dirname(__DIR__, 2);
    $webRoutes = $extractRoutes($root.'/routes/web.php');
    $apiRoutes = $extractRoutes($root.'/routes/api.php');

    expect($webRoutes)->toHaveCount(74);
    expect($apiRoutes)->toHaveCount(74);
    expect($apiRoutes)->toBe($webRoutes);
});
