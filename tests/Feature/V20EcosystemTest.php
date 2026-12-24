<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Phoenixpev\Anagnosis\Actions\CompareAiProvidersAction;
use Phoenixpev\Anagnosis\Actions\ExtractionCrudActions;
use Phoenixpev\Anagnosis\Actions\FourEyesAction;
use Phoenixpev\Anagnosis\Actions\LearnTemplateCorrectionsAction;
use Phoenixpev\Anagnosis\Actions\StreamFigureAction;
use Phoenixpev\Anagnosis\Ai\MultiProviderComparator;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Phoenixpev\Anagnosis\Data\AiRequest;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrBlock;
use Phoenixpev\Anagnosis\Data\OcrLine;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Data\OcrWord;
use Phoenixpev\Anagnosis\Data\PrivacyProfile;
use Phoenixpev\Anagnosis\Enums\ContextScope;
use Phoenixpev\Anagnosis\Enums\DataLocality;
use Phoenixpev\Anagnosis\Enums\ExportFormat;
use Phoenixpev\Anagnosis\Enums\ExtractionStatus;
use Phoenixpev\Anagnosis\Enums\PageSourceType;
use Phoenixpev\Anagnosis\Enums\RetentionPolicy;
use Phoenixpev\Anagnosis\Events\OcrDateTriggerFired;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Exceptions\OptimisticLockConflictException;
use Phoenixpev\Anagnosis\Exceptions\SecurityViolationException;
use Phoenixpev\Anagnosis\Exporters\AltoExporter;
use Phoenixpev\Anagnosis\Exporters\AuditPdfExporter;
use Phoenixpev\Anagnosis\Exporters\ExporterRegistry;
use Phoenixpev\Anagnosis\Exporters\HocrExporter;
use Phoenixpev\Anagnosis\Exporters\IcsExporter;
use Phoenixpev\Anagnosis\Exporters\PageXmlExporter;
use Phoenixpev\Anagnosis\Exporters\PdfaExporter;
use Phoenixpev\Anagnosis\Exporters\VcfExporter;
use Phoenixpev\Anagnosis\Exporters\XlsxExporter;
use Phoenixpev\Anagnosis\Jobs\DispatchOcrWebhook;
use Phoenixpev\Anagnosis\Jobs\ProcessOcrDocument;
use Phoenixpev\Anagnosis\Models\OcrDateTrigger;
use Phoenixpev\Anagnosis\Models\OcrDocument;
use Phoenixpev\Anagnosis\Models\OcrDropLink;
use Phoenixpev\Anagnosis\Models\OcrExtraction;
use Phoenixpev\Anagnosis\Pipeline\Specialized\ColorBadgeDetector;
use Phoenixpev\Anagnosis\Pipeline\Specialized\FormulaLatexHandoff;
use Phoenixpev\Anagnosis\Pipeline\Specialized\MicrLineParser;
use Phoenixpev\Anagnosis\Pipeline\Specialized\MonospaceDetector;
use Phoenixpev\Anagnosis\Pipeline\Specialized\OcrAMrzParser;
use Phoenixpev\Anagnosis\Pipeline\Specialized\SevenSegmentDetector;
use Phoenixpev\Anagnosis\Pipeline\Specialized\StrikethroughDetector;
use Phoenixpev\Anagnosis\Storage\ContainerExtractor;
use Phoenixpev\Anagnosis\Support\ConsentPolicyHasher;
use Phoenixpev\Anagnosis\Support\WebhookSigner;
use Phoenixpev\Anagnosis\Targets\Attributes\OcrFieldAttribute;
use Phoenixpev\Anagnosis\Targets\Attributes\OcrTargetAttribute;
use Phoenixpev\Anagnosis\Targets\ChainOfCustodyHasher;
use Phoenixpev\Anagnosis\Targets\Enrichment\ChecksumEnrichmentResolver;
use Phoenixpev\Anagnosis\Targets\Enrichment\EanEnrichmentResolver;
use Phoenixpev\Anagnosis\Targets\Enrichment\IsbnEnrichmentResolver;
use Phoenixpev\Anagnosis\Targets\Enrichment\PostcodeEnrichmentResolver;
use Phoenixpev\Anagnosis\Targets\FourEyesApprovalService;
use Phoenixpev\Anagnosis\Targets\ModelTargetScaffolder;
use Phoenixpev\Anagnosis\Targets\QaSampler;
use Phoenixpev\Anagnosis\Templates\JsonFileTemplateStore;
use Phoenixpev\Anagnosis\Templates\PatternLearner;
use Phoenixpev\Anagnosis\Testing\OcrAiFake;
use Phoenixpev\Anagnosis\Testing\OcrTestDocument;

beforeEach(function (): void {
    Http::preventStrayRequests();
});

#[OcrTargetAttribute(key: 'scaffold_record', label: 'Scaffold Record', authorize: true)]
final class TestV20ScaffoldRecord extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'title',
        'amount',
        'secret_token',
        'is_admin',
        'tenant_id',
        'password',
        'notes',
    ];

    /** @var list<string> */
    protected $hidden = [
        'notes',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'amount' => 'decimal:2',
        'is_admin' => 'boolean',
    ];

    #[OcrFieldAttribute(type: 'string', label: 'Record Title', required: true, rules: ['max:100'])]
    public string $title;

    #[OcrFieldAttribute(type: 'string', sensitive: true, pii: true)]
    public string $tax_ref;
}

final class TestV20MethodCastsRecord extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'published_on',
        'unit_price',
        'is_verified',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'published_on' => 'date',
            'unit_price' => 'decimal:2',
            'is_verified' => 'boolean',
        ];
    }
}

function makeV20User(int $id = 1): User
{
    $user = new User;
    $user->forceFill([
        'id' => $id,
        'name' => 'Reviewer '.$id,
        'email' => "v20-user-{$id}@example.test",
    ]);
    $user->exists = true;

    return $user;
}

function migrateV20Tables(): void
{
    $migrationDir = dirname(__DIR__, 2).'/database/migrations';
    $files = glob($migrationDir.'/*.php') ?: [];
    sort($files, SORT_STRING);

    foreach ($files as $file) {
        $migration = require $file;
        $migration->up();
    }
}

function makeV20TempDir(string $prefix = 'anagnosis-v20-'): string
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);

    return $dir;
}

function makeV20SolidPngBytes(int $width, int $height, int $r, int $g, int $b): string
{
    $image = imagecreatetruecolor($width, $height);
    if (! $image instanceof GdImage) {
        throw new RuntimeException('Failed to create GD canvas.');
    }

    try {
        $color = imagecolorallocate($image, $r, $g, $b);
        if (is_int($color)) {
            imagefilledrectangle($image, 0, 0, $width, $height, $color);
        }
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
    } finally {
        unset($image);
    }

    return is_string($bytes) ? $bytes : '';
}

function seedV20Scan(User $owner, OcrResult $result, array $extraMeta = []): string
{
    $scanId = $result->id !== '' ? $result->id : 'scan-v20-'.bin2hex(random_bytes(4));

    app(WorkspaceStore::class)->putScan($scanId, [
        'scanId' => $scanId,
        'status' => 'completed',
        'progress' => ['processed_pages' => count($result->pages), 'total_pages' => count($result->pages), 'percent' => 100],
        'ownerType' => $owner->getMorphClass(),
        'ownerId' => (string) $owner->getAuthIdentifier(),
        'sessionId' => null,
        'originalFilename' => 'sample-record.png',
        'mimeType' => 'image/png',
        'fileHash' => $result->fileHash,
        'disk' => 'local',
        'originalPath' => null,
        'pageCount' => count($result->pages),
        'driver' => 'fixture',
        'profile' => 'balanced',
        'targetKey' => $extraMeta['targetKey'] ?? null,
        'retentionPolicy' => 'ephemeral',
        'passwordRequired' => false,
        ...$extraMeta,
    ], $result);

    return $scanId;
}

function seedV20Extraction(User $owner, ExtractionStatus $status = ExtractionStatus::Draft): OcrExtraction
{
    $document = OcrDocument::query()->create([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => (string) $owner->getAuthIdentifier(),
        'original_filename' => 'record-doc.png',
        'mime_type' => 'image/png',
        'disk' => 'local',
        'retention_policy' => RetentionPolicy::Ephemeral,
        'file_hash' => hash('sha256', 'doc-'.bin2hex(random_bytes(4))),
        'page_count' => 1,
        'average_confidence' => 0.94,
    ]);

    return OcrExtraction::query()->create([
        'document_id' => $document->id,
        'target_key' => 'record',
        'status' => $status,
        'mapped_payload' => ['reference_code' => 'REF-1001'],
        'version_lock' => 1,
        'committed_by_user_id' => (string) $owner->getAuthIdentifier(),
    ]);
}

/**
 * @param  list<array{name: string, content: string, unix_mode?: int, encrypt_password?: string}>  $entries
 */
function makeV20Zip(string $zipPath, array $entries): void
{
    $zip = new ZipArchive;
    $opened = $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    if ($opened !== true) {
        throw new RuntimeException('Failed to create test zip archive.');
    }

    foreach ($entries as $index => $entry) {
        $zip->addFromString($entry['name'], $entry['content']);
        if (isset($entry['unix_mode'])) {
            $zip->setExternalAttributesIndex($index, ZipArchive::OPSYS_UNIX, $entry['unix_mode'] << 16);
        }
        if (isset($entry['encrypt_password'])) {
            $encrypted = $zip->setEncryptionName($entry['name'], ZipArchive::EM_AES_256, $entry['encrypt_password']);
            if (! $encrypted) {
                $zip->setEncryptionName($entry['name'], ZipArchive::EM_TRAD_PKWARE, $entry['encrypt_password']);
            }
        }
    }

    $zip->close();
}

function makeV20RichOcrResult(): OcrResult
{
    $word1 = new OcrWord('Alpha<script>', 0.96, new BoundingBox(0.05, 0.05, 0.2, 0.04));
    $word2 = new OcrWord('Beta&"Gamma\'', 0.88, new BoundingBox(0.28, 0.05, 0.2, 0.04));
    $line = new OcrLine('Alpha<script> Beta&"Gamma\'', 0.92, new BoundingBox(0.05, 0.05, 0.43, 0.04), [$word1, $word2]);
    $block = new OcrBlock($line->text, 0.92, $line->bbox, [$line]);
    $page = new OcrPageResult(
        pageNumber: 1,
        widthPx: 1200,
        heightPx: 1600,
        sourceType: PageSourceType::OcrImage,
        isBlankCandidate: false,
        inkCoverageRatio: 0.09,
        orientationDegrees: 0,
        averageConfidence: 0.92,
        blocks: [$block],
        lines: [$line],
        words: [$word1, $word2],
    );

    return OcrResult::mock(
        text: "Pat Example; Jr.\nEmail: pat@example.test\nPhone: +44 20 7946 0958\nWeb: https://example.test/info\nReview Date: 2026-08-15",
        confidence: 0.92,
        pages: [$page],
        id: 'v20-export-doc',
        extractedFields: [
            'full_name' => 'Pat Example; Jr., PhD',
            'organization' => "Northwind\nLabs; Inc.",
            'email' => 'pat@example.test',
            'phone' => '+44 20 7946 0958',
            'website' => 'https://example.test/info',
            'review_date' => '2026-08-15',
            'secret_value' => 'TOP-SECRET-TOKEN-999',
        ],
    );
}

// ---------------------------------------------------------------------------
// 1. ExporterRegistry & v2.0 Exporters
// ---------------------------------------------------------------------------

it('registers all 14 ExportFormat cases in ExporterRegistry', function (): void {
    $registry = new ExporterRegistry;
    $cases = ExportFormat::cases();

    expect($cases)->toHaveCount(14);
    expect($registry->formats())->toHaveCount(14);

    foreach ($cases as $case) {
        expect($registry->has($case))->toBeTrue("Missing exporter for format {$case->value}");
        expect($registry->getOrFail($case)->format())->toBe($case);
    }
});

it('exports valid OpenXML XLSX archives and neutralizes formula injection payloads', function (): void {
    expect(XlsxExporter::columnLetter(1))->toBe('A');
    expect(XlsxExporter::columnLetter(27))->toBe('AA');

    $result = OcrResult::mock(
        text: 'Spreadsheet test',
        id: 'xlsx-doc-1',
        extractedFields: [
            'eq' => "=cmd|'/C calc'!A0",
            'plus' => '+1',
            'minus' => '-1',
            'at' => '@SUM(A1:A2)',
            'ws_eq' => ' =HYPERLINK("https://evil.test")',
            'unicode' => 'Résumé — Ω & <tag>',
        ],
    );

    $artifact = (new XlsxExporter)->export($result, ['sheet_name' => 'Bad:Name/With*?Chars[1]LongTitleHere']);
    expect($artifact->format)->toBe(ExportFormat::Xlsx);
    expect($artifact->mimeType)->toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    expect($artifact->filename)->toEndWith('.xlsx');

    $tempDir = makeV20TempDir('anagnosis-xlsx-');
    $xlsxPath = $tempDir.'/export.xlsx';

    try {
        file_put_contents($xlsxPath, $artifact->contents);

        $zip = new ZipArchive;
        expect($zip->open($xlsxPath, ZipArchive::RDONLY))->toBeTrue();

        try {
            $requiredParts = [
                '[Content_Types].xml',
                '_rels/.rels',
                'xl/workbook.xml',
                'xl/_rels/workbook.xml.rels',
                'xl/styles.xml',
                'xl/worksheets/sheet1.xml',
            ];

            foreach ($requiredParts as $part) {
                $xmlBytes = $zip->getFromName($part);
                expect($xmlBytes)->toBeString("Missing XLSX part {$part}");

                $dom = new DOMDocument;
                expect($dom->loadXML((string) $xmlBytes))->toBeTrue("Invalid XML in {$part}");
            }

            $sheetXml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
            expect($sheetXml)->toContain('t="inlineStr"');
            expect($sheetXml)->toContain("'=cmd|'/C calc'!A0");
            expect($sheetXml)->toContain("'+1");
            expect($sheetXml)->toContain("'-1");
            expect($sheetXml)->toContain("'@SUM(A1:A2)");
            expect($sheetXml)->toContain("' =HYPERLINK");
            expect($sheetXml)->toContain('Résumé — Ω &amp; &lt;tag&gt;');

            $workbookXml = (string) $zip->getFromName('xl/workbook.xml');
            expect($workbookXml)->not->toContain('Bad:Name/With');
        } finally {
            $zip->close();
        }
    } finally {
        File::deleteDirectory($tempDir);
    }
});

it('exports valid escaped VCF, ICS, PDF/A-2b, hOCR, ALTO, PAGE XML, and Audit PDF artifacts', function (): void {
    $result = makeV20RichOcrResult();

    // 1. VCF
    $vcf = (new VcfExporter)->export($result);
    expect($vcf->mimeType)->toBe('text/vcard; charset=UTF-8');
    expect($vcf->contents)
        ->toContain("BEGIN:VCARD\r\n")
        ->toContain("VERSION:4.0\r\n")
        ->toContain('FN:Pat Example\\; Jr.\\, PhD')
        ->toContain('ORG:Northwind\\nLabs\\; Inc.')
        ->toContain('EMAIL:pat@example.test')
        ->toContain('TEL;VALUE=uri:tel:+442079460958')
        ->toContain('URL:https://example.test/info')
        ->toContain("END:VCARD\r\n");

    foreach (explode("\r\n", rtrim($vcf->contents, "\r\n")) as $line) {
        expect(strlen($line))->toBeLessThanOrEqual(75);
    }

    // 2. ICS
    $icsResult = OcrResult::mock(
        text: "Meeting on 2026-09-20\nReminder; urgent, check\nline2",
        id: 'ics-doc-1',
        extractedFields: [
            'review_date' => "2026-09-20; notes, here\ninjected",
        ],
    );
    $ics = (new IcsExporter)->export($icsResult);
    expect($ics->mimeType)->toBe('text/calendar; charset=UTF-8');
    expect($ics->contents)
        ->toContain("BEGIN:VCALENDAR\r\n")
        ->toContain("VERSION:2.0\r\n")
        ->toContain("BEGIN:VEVENT\r\n")
        ->toContain('DTSTART;VALUE=DATE:20260920')
        ->toContain('DTEND;VALUE=DATE:20260921')
        ->toContain('DESCRIPTION:2026-09-20\\; notes\\, here\\ninjected')
        ->toContain("END:VEVENT\r\n")
        ->toContain("END:VCALENDAR\r\n");

    // 3. PDF/A-2b with XML-escaped title
    $pdfa = (new PdfaExporter)->export($result, ['title' => 'Archive <Test> & "Report"']);
    expect($pdfa->mimeType)->toBe('application/pdf');
    expect(str_starts_with($pdfa->contents, '%PDF-1.7'))->toBeTrue();
    expect($pdfa->contents)
        ->toContain('<pdfaid:part>2</pdfaid:part>')
        ->toContain('<pdfaid:conformance>B</pdfaid:conformance>')
        ->toContain('/OutputIntents')
        ->toContain('/GTS_PDFA1')
        ->toContain('sRGB IEC61966-2.1')
        ->toContain('/DestOutputProfile')
        ->toContain('/ID [')
        ->toContain('Archive &lt;Test&gt; &amp; &quot;Report&quot;')
        ->toContain('%%EOF');

    // 4. hOCR 1.2 (valid XHTML, escaped word content)
    $hocr = (new HocrExporter)->export($result);
    expect($hocr->mimeType)->toBe('text/vnd.hocr+html; charset=UTF-8');
    $hocrDom = new DOMDocument;
    expect($hocrDom->loadXML($hocr->contents))->toBeTrue();
    expect($hocr->contents)
        ->toContain('class="ocr_page"')
        ->toContain('class="ocr_carea"')
        ->toContain('class="ocr_line"')
        ->toContain('class="ocrx_word"')
        ->toContain('x_wconf 96')
        ->toContain('Alpha&lt;script&gt;')
        ->not->toContain('Alpha<script>');

    // 5. ALTO XML v4
    $alto = (new AltoExporter)->export($result);
    expect($alto->mimeType)->toBe('application/xml; charset=UTF-8');
    $altoDom = new DOMDocument;
    expect($altoDom->loadXML($alto->contents))->toBeTrue();
    expect($alto->contents)
        ->toContain('xmlns="http://www.loc.gov/standards/alto/ns-v4#"')
        ->toContain('<Layout>')
        ->toContain('<PrintSpace')
        ->toContain('<TextBlock')
        ->toContain('<TextLine')
        ->toContain('<String')
        ->toContain('CONTENT="Alpha&lt;script&gt;"')
        ->not->toContain('Alpha<script>');

    // 6. PAGE XML
    $pageXml = (new PageXmlExporter)->export($result);
    expect($pageXml->mimeType)->toBe('application/xml; charset=UTF-8');
    $pageDom = new DOMDocument;
    expect($pageDom->loadXML($pageXml->contents))->toBeTrue();
    expect($pageXml->contents)
        ->toContain('xmlns="http://schema.primaresearch.org/PAGE/gts/pagecontent/2019-07-15"')
        ->toContain('<PcGts')
        ->toContain('<TextRegion')
        ->toContain('<TextLine')
        ->toContain('<Word')
        ->toContain('<Coords')
        ->toContain('<TextEquiv')
        ->toContain('<Unicode>Alpha&lt;script&gt;</Unicode>')
        ->not->toContain('Alpha<script>');

    // 7. Audit PDF (masks values by default, includes when opted in)
    $auditMasked = (new AuditPdfExporter)->export($result);
    expect($auditMasked->mimeType)->toBe('application/pdf');
    expect(str_starts_with($auditMasked->contents, '%PDF-1.4'))->toBeTrue();
    expect($auditMasked->contents)
        ->toContain('OCR Chain-of-Custody & Extraction Audit Report')
        ->toContain('[MASKED:')
        ->not->toContain('TOP-SECRET-TOKEN-999')
        ->toContain('%%EOF');

    $auditUnmasked = (new AuditPdfExporter)->export($result, ['include_field_values' => true]);
    expect($auditUnmasked->contents)->toContain('TOP-SECRET-TOKEN-999');
});

// ---------------------------------------------------------------------------
// 2. ContainerExtractor security guards + clean extraction
// ---------------------------------------------------------------------------

it('rejects unsafe zip containers and safely extracts clean zip and eml containers', function (): void {
    $tempDir = makeV20TempDir('anagnosis-containers-');
    $pngBytes = makeV20SolidPngBytes(16, 16, 200, 210, 220);
    $extractor = new ContainerExtractor;

    try {
        // Path traversal
        $traversalZip = $tempDir.'/traversal.zip';
        makeV20Zip($traversalZip, [['name' => '../evil.txt', 'content' => 'nope']]);
        try {
            $extractor->extract($traversalZip);
            test()->fail('Expected path traversal entry to be rejected.');
        } catch (SecurityViolationException $e) {
            expect($e->errorCode)->toBe('security_violation');
            expect($e->reason)->toBe('container_path_traversal');
        }

        // Absolute path
        $absZip = $tempDir.'/abs.zip';
        makeV20Zip($absZip, [['name' => '/etc/passwd', 'content' => 'root:x:0:0']]);
        try {
            $extractor->extract($absZip);
            test()->fail('Expected absolute path entry to be rejected.');
        } catch (SecurityViolationException $e) {
            expect($e->errorCode)->toBe('security_violation');
            expect($e->reason)->toBe('container_path_traversal');
        }

        // Encrypted entry
        $encryptedZip = $tempDir.'/encrypted.zip';
        makeV20Zip($encryptedZip, [['name' => 'secret.png', 'content' => $pngBytes, 'encrypt_password' => 'pass123']]);
        try {
            $extractor->extract($encryptedZip);
            test()->fail('Expected encrypted zip entry to be rejected.');
        } catch (SecurityViolationException $e) {
            expect($e->errorCode)->toBe('security_violation');
            expect($e->reason)->toBe('container_encrypted_member');
        }

        // Excessive file count (> 25)
        $manyEntries = [];
        for ($i = 1; $i <= 26; $i++) {
            $manyEntries[] = ['name' => "page_{$i}.png", 'content' => $pngBytes];
        }
        $manyZip = $tempDir.'/many.zip';
        makeV20Zip($manyZip, $manyEntries);
        try {
            $extractor->extract($manyZip);
            test()->fail('Expected > 25 files to be rejected.');
        } catch (SecurityViolationException $e) {
            expect($e->errorCode)->toBe('security_violation');
            expect($e->reason)->toBe('container_file_limit_exceeded');
        }

        // Excessive uncompressed size
        $sizeZip = $tempDir.'/oversized.zip';
        makeV20Zip($sizeZip, [['name' => 'big.png', 'content' => $pngBytes.str_repeat('X', 2048)]]);
        $smallLimitExtractor = new ContainerExtractor(maxUncompressedKb: 1);
        try {
            $smallLimitExtractor->extract($sizeZip);
            test()->fail('Expected uncompressed size limit breach to be rejected.');
        } catch (SecurityViolationException $e) {
            expect($e->errorCode)->toBe('security_violation');
            expect($e->reason)->toBe('container_size_exceeded');
        }

        // Zip bomb compression ratio (> 100:1 on > 64KB payload)
        $bombZip = $tempDir.'/bomb.zip';
        makeV20Zip($bombZip, [['name' => 'bomb.png', 'content' => str_repeat('A', 200_000)]]);
        try {
            $extractor->extract($bombZip);
            test()->fail('Expected zip bomb compression ratio to be rejected.');
        } catch (SecurityViolationException $e) {
            expect($e->errorCode)->toBe('security_violation');
            expect($e->reason)->toBe('container_zip_bomb_detected');
        }

        // Nested depth > 2 (outer 0 -> inner1 1 -> inner2 2 -> inner3 3)
        $l3 = $tempDir.'/level3.zip';
        $l2 = $tempDir.'/level2.zip';
        $l1 = $tempDir.'/level1.zip';
        $l0 = $tempDir.'/level0.zip';
        makeV20Zip($l3, [['name' => 'deep.png', 'content' => $pngBytes]]);
        makeV20Zip($l2, [['name' => 'level3.zip', 'content' => (string) file_get_contents($l3)]]);
        makeV20Zip($l1, [['name' => 'level2.zip', 'content' => (string) file_get_contents($l2)]]);
        makeV20Zip($l0, [['name' => 'level1.zip', 'content' => (string) file_get_contents($l1)]]);
        try {
            $extractor->extract($l0);
            test()->fail('Expected nested depth > 2 to be rejected.');
        } catch (SecurityViolationException $e) {
            expect($e->errorCode)->toBe('security_violation');
            expect($e->reason)->toBe('container_nesting_exceeded');
        }

        // Symlink entry (POSIX mode 0120777)
        $symlinkZip = $tempDir.'/symlink.zip';
        makeV20Zip($symlinkZip, [['name' => 'link.png', 'content' => '/etc/hosts', 'unix_mode' => 0120777]]);
        try {
            $extractor->extract($symlinkZip);
            test()->fail('Expected symlink entry to be rejected.');
        } catch (SecurityViolationException $e) {
            expect($e->errorCode)->toBe('security_violation');
            expect($e->reason)->toBe('container_symlink_rejected');
        }

        // Clean .zip extraction with automatic cleanup
        $cleanZip = $tempDir.'/clean.zip';
        makeV20Zip($cleanZip, [['name' => 'scan_1.png', 'content' => $pngBytes]]);
        $workspaceSeen = '';
        $count = $extractor->withExtracted($cleanZip, static function (array $members, string $workspace) use (&$workspaceSeen): int {
            $workspaceSeen = $workspace;
            expect($members)->toHaveCount(1);
            expect($members[0]['mime_type'])->toBe('image/png');
            expect($members[0]['path'])->toBeFile();

            return count($members);
        });
        expect($count)->toBe(1);
        expect(is_dir($workspaceSeen))->toBeFalse();

        // Clean .eml extraction
        $emlPath = $tempDir.'/clean.eml';
        $b64 = chunk_split(base64_encode($pngBytes), 76, "\r\n");
        $emlContent = "From: sender@example.test\r\n"
            ."To: inbox@example.test\r\n"
            ."Subject: Attached scan\r\n"
            ."MIME-Version: 1.0\r\n"
            ."Content-Type: multipart/mixed; boundary=\"BOUNDARY123\"\r\n\r\n"
            ."--BOUNDARY123\r\n"
            ."Content-Type: text/plain; charset=UTF-8\r\n\r\n"
            ."See attachment.\r\n"
            ."--BOUNDARY123\r\n"
            ."Content-Type: image/png; name=\"attached.png\"\r\n"
            ."Content-Transfer-Encoding: base64\r\n"
            ."Content-Disposition: attachment; filename=\"attached.png\"\r\n\r\n"
            .$b64
            ."--BOUNDARY123--\r\n";
        file_put_contents($emlPath, $emlContent);

        $emlMembers = $extractor->extract($emlPath, $tempDir.'/eml-out');
        expect($emlMembers)->toHaveCount(1);
        expect($emlMembers[0]['filename'])->toBe('attached.png');
        expect($emlMembers[0]['mime_type'])->toBe('image/png');
    } finally {
        File::deleteDirectory($tempDir);
    }
});

// ---------------------------------------------------------------------------
// 3. Specialized Pipeline Parsers & Detectors
// ---------------------------------------------------------------------------

it('validates ICAO MRZ and E-13B MICR check digits and flags tampered digits', function (): void {
    $mrzParser = new OcrAMrzParser;

    $docNum = 'L898902C3';
    $docCheck = OcrAMrzParser::computeCheckDigit($docNum);
    $dob = '740812';
    $dobCheck = OcrAMrzParser::computeCheckDigit($dob);
    $expiry = '120415';
    $expiryCheck = OcrAMrzParser::computeCheckDigit($expiry);
    $optional = 'ZE184226B<<<<<';
    $optionalCheck = OcrAMrzParser::computeCheckDigit($optional);
    $compositeInput = $docNum.$docCheck.$dob.$dobCheck.$expiry.$expiryCheck.$optional.$optionalCheck;
    $compositeCheck = OcrAMrzParser::computeCheckDigit($compositeInput);

    $td3Line1 = 'P<UTOERIKSSON<<ANNA<MARIA<<<<<<<<<<<<<<<<<<<';
    $td3Line2 = $docNum.$docCheck.'UTO'.$dob.$dobCheck.'F'.$expiry.$expiryCheck.$optional.$optionalCheck.$compositeCheck;
    $parsedTd3 = $mrzParser->parse($td3Line1."\n".$td3Line2);

    expect($parsedTd3)->not->toBeNull();
    expect($parsedTd3['format'])->toBe('TD3');
    expect($parsedTd3['primary_identifier'])->toBe('ERIKSSON');
    expect($parsedTd3['secondary_identifier'])->toBe('ANNA MARIA');
    expect($parsedTd3['document_number'])->toBe('L898902C3');
    expect($parsedTd3['all_checks_valid'])->toBeTrue();
    expect($parsedTd3['valid_composite'])->toBeTrue();

    $badDocCheck = ($docCheck + 1) % 10;
    $tamperedLine2 = $docNum.$badDocCheck.'UTO'.$dob.$dobCheck.'F'.$expiry.$expiryCheck.$optional.$optionalCheck.$compositeCheck;
    $parsedBad = $mrzParser->parse($td3Line1."\n".$tamperedLine2);
    expect($parsedBad)->not->toBeNull();
    expect($parsedBad['checks']['document_number'])->toBeFalse();
    expect($parsedBad['checks']['composite'])->toBeFalse();
    expect($parsedBad['all_checks_valid'])->toBeFalse();
    expect($mrzParser->parse('ordinary text without mrz'))->toBeNull();

    // MICR parser
    $micrParser = new MicrLineParser;
    expect(MicrLineParser::isValidAbaRouting('021000021'))->toBeTrue();
    expect(MicrLineParser::isValidAbaRouting('021000022'))->toBeFalse();
    expect(MicrLineParser::isValidAbaRouting('000000000'))->toBeFalse();

    $unicodeMicr = $micrParser->parse('⑆021000021⑆ 123456789⑈ 0042 ⑇000012500⑇');
    expect($unicodeMicr)->not->toBeNull();
    expect($unicodeMicr['routing_number'])->toBe('021000021');
    expect($unicodeMicr['routing_valid'])->toBeTrue();
    expect($unicodeMicr['account_number'])->toBe('123456789');
    expect($unicodeMicr['check_number'])->toBe('0042');
    expect($unicodeMicr['amount_cents'])->toBe(12500);

    $tamperedMicr = $micrParser->parse('A021000022A 123456789C 0042');
    expect($tamperedMicr)->not->toBeNull();
    expect($tamperedMicr['routing_valid'])->toBeFalse();
});

it('runs StrikethroughDetector, ColorBadgeDetector, SevenSegmentDetector, MonospaceDetector, and FormulaLatexHandoff', function (): void {
    $tempDir = makeV20TempDir('anagnosis-spec-');

    try {
        // Strikethrough image
        $strikePath = $tempDir.'/strike.png';
        $img = imagecreatetruecolor(200, 60);
        $white = imagecolorallocate($img, 255, 255, 255);
        $black = imagecolorallocate($img, 0, 0, 0);
        imagefilledrectangle($img, 0, 0, 200, 60, (int) $white);
        imagefilledrectangle($img, 20, 29, 180, 31, (int) $black);
        imagepng($img, $strikePath);
        unset($img);

        $strikeDetector = new StrikethroughDetector;
        $struckWord = new OcrWord('VOID', 0.9, new BoundingBox(0.1, 0.2, 0.8, 0.6));
        $cleanWord = new OcrWord('OK', 0.9, new BoundingBox(0.1, 0.0, 0.3, 0.2));
        expect($strikeDetector->isWordStruck($strikePath, $struckWord->bbox))->toBeTrue();
        expect($strikeDetector->isWordStruck($strikePath, $cleanWord->bbox))->toBeFalse();

        // Color badge image (deep blue)
        $badgePath = $tempDir.'/badge.png';
        file_put_contents($badgePath, makeV20SolidPngBytes(60, 40, 18, 52, 130));
        $badge = (new ColorBadgeDetector)->detect($badgePath, new BoundingBox(0.0, 0.0, 1.0, 1.0));
        expect($badge['is_colored'])->toBeTrue();
        expect($badge['best_text_hex'])->toBe('#FFFFFF');
        expect($badge['contrast_ratio'])->toBeGreaterThanOrEqual(4.5);

        // 7-segment digit '8'
        $segPath = $tempDir.'/seven-seg.png';
        $segImg = imagecreatetruecolor(100, 100);
        $sWhite = imagecolorallocate($segImg, 255, 255, 255);
        $sBlack = imagecolorallocate($segImg, 0, 0, 0);
        imagefilledrectangle($segImg, 0, 0, 100, 100, (int) $sWhite);
        imagefilledrectangle($segImg, 30, 15, 70, 23, (int) $sBlack); // top
        imagefilledrectangle($segImg, 30, 46, 70, 54, (int) $sBlack); // middle
        imagefilledrectangle($segImg, 30, 77, 70, 85, (int) $sBlack); // bottom
        imagefilledrectangle($segImg, 30, 15, 38, 85, (int) $sBlack); // left
        imagefilledrectangle($segImg, 62, 15, 70, 85, (int) $sBlack); // right
        imagepng($segImg, $segPath);
        unset($segImg);

        $segResult = (new SevenSegmentDetector)->detect($segPath, new BoundingBox(0.1, 0.05, 0.8, 0.9));
        expect($segResult['polarity'])->toBe('dark_on_light');
        expect($segResult['text'])->toBe('8');

        // Monospace detector
        $monoLine = new OcrLine('AB CD EF', 0.95, new BoundingBox(0.05, 0.1, 0.5, 0.04), [
            new OcrWord('AB', 0.95, new BoundingBox(0.05, 0.1, 0.04, 0.04)),
            new OcrWord('CD', 0.95, new BoundingBox(0.12, 0.1, 0.04, 0.04)),
            new OcrWord('EF', 0.95, new BoundingBox(0.19, 0.1, 0.04, 0.04)),
        ]);
        $propLine = new OcrLine('i WWW M', 0.95, new BoundingBox(0.05, 0.2, 0.5, 0.04), [
            new OcrWord('i', 0.95, new BoundingBox(0.05, 0.2, 0.01, 0.04)),
            new OcrWord('WWW', 0.95, new BoundingBox(0.08, 0.2, 0.18, 0.04)),
            new OcrWord('M', 0.95, new BoundingBox(0.30, 0.2, 0.05, 0.04)),
        ]);
        $monoDetector = new MonospaceDetector;
        expect($monoDetector->analyzeLine($monoLine)['is_monospace'])->toBeTrue();
        expect($monoDetector->analyzeLine($propLine)['is_monospace'])->toBeFalse();

        // Formula LaTeX handoff detector
        $formulaPage = new OcrPageResult(
            pageNumber: 1,
            widthPx: 1000,
            heightPx: 1200,
            lines: [
                new OcrLine('f(x) = ax^2 + bx + c', 0.9, new BoundingBox(0.1, 0.1, 0.5, 0.04)),
                new OcrLine('This is ordinary narrative text.', 0.95, new BoundingBox(0.1, 0.2, 0.6, 0.04)),
            ],
        );
        $formulas = (new FormulaLatexHandoff)->detect($formulaPage);
        expect($formulas)->toHaveCount(1);
        expect($formulas[0]['requires_handoff'])->toBeTrue();
        expect($formulas[0]['text'])->toBe('f(x) = ax^2 + bx + c');
    } finally {
        File::deleteDirectory($tempDir);
    }
});

// ---------------------------------------------------------------------------
// 4. Four-Eyes Dual-Control Approval Workflow (Web & API prefixes)
// ---------------------------------------------------------------------------

it('enforces four-eyes dual control, self-approval 403, stale version_lock 409, reject, and API parity', function (): void {
    migrateV20Tables();

    $submitter = makeV20User(101);
    $reviewer = makeV20User(202);
    $extraction = seedV20Extraction($submitter, ExtractionStatus::Draft);
    $service = app(FourEyesApprovalService::class);

    // 1. Submitter requests approval -> pending_approval (version_lock 2).
    $this->actingAs($submitter)
        ->postJson("/ocr/extractions/{$extraction->id}/request-approval", [
            'version_lock' => 1,
            'reason' => 'Ready for dual review',
        ])
        ->assertOk()
        ->assertJsonPath('status', ExtractionStatus::PendingApproval->value)
        ->assertJsonPath('version_lock', 2)
        ->assertJsonPath('approved_by_user_id', null);

    $pending = $extraction->fresh();
    expect($pending)->not->toBeNull();
    expect($service->canApprove($pending, $submitter))->toBeFalse();
    expect($service->canApprove($pending, $reviewer))->toBeTrue();

    // 2. Self-approval rejected via HTTP -> 403 four_eyes_self_approval_forbidden.
    $this->actingAs($submitter)
        ->postJson("/ocr/extractions/{$extraction->id}/four-eyes/approve", [
            'version_lock' => 2,
        ])
        ->assertForbidden()
        ->assertJsonPath('code', 'four_eyes_self_approval_forbidden');

    // 3. Direct service call with stale version_lock -> OptimisticLockConflictException (409).
    expect(static fn () => $service->approve($pending, $reviewer, expectedVersion: 1))
        ->toThrow(OptimisticLockConflictException::class);

    $this->actingAs($reviewer)
        ->postJson("/ocr/extractions/{$extraction->id}/four-eyes/approve", [
            'version_lock' => 1,
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'optimistic_lock_conflict');

    // 4. Distinct second reviewer approves -> 200 committed + approved_by_user_id recorded.
    $this->actingAs($reviewer)
        ->postJson("/ocr/extractions/{$extraction->id}/four-eyes/approve", [
            'version_lock' => 2,
            'note' => 'Verified totals',
        ])
        ->assertOk()
        ->assertJsonPath('status', ExtractionStatus::Committed->value)
        ->assertJsonPath('version_lock', 3);

    $committed = $extraction->fresh();
    expect((string) $committed?->approved_by_user_id)->toBe('202');
    expect($committed?->approved_at)->not->toBeNull();

    // 5. Reject workflow with reason.
    $rejectTarget = seedV20Extraction($submitter, ExtractionStatus::Draft);
    $this->actingAs($submitter)
        ->postJson("/ocr/extractions/{$rejectTarget->id}/request-approval", ['version_lock' => 1])
        ->assertOk();

    $this->actingAs($reviewer)
        ->postJson("/ocr/extractions/{$rejectTarget->id}/four-eyes/reject", [
            'version_lock' => 2,
            'reason' => 'Reference mismatch',
        ])
        ->assertOk()
        ->assertJsonPath('status', ExtractionStatus::Rejected->value)
        ->assertJsonPath('approved_by_user_id', null);

    expect($rejectTarget->fresh()?->reviewer_notes[0]['note'] ?? null)->toBe('Reference mismatch');

    // 6. API route prefix parity for POST /api/ocr/extractions/{id}/four-eyes/approve.
    Route::middleware(['api', 'auth'])
        ->prefix('api/ocr')
        ->group(dirname(__DIR__, 2).'/routes/api.php');

    app('router')->getRoutes()->refreshNameLookups();

    expect(Route::has('ocr.extractions.four_eyes.approve'))->toBeTrue();
    expect(Route::has('api.ocr.extractions.four_eyes.approve'))->toBeTrue();

    $apiExtraction = seedV20Extraction($submitter, ExtractionStatus::Draft);
    $this->actingAs($submitter)
        ->postJson("/api/ocr/extractions/{$apiExtraction->id}/request-approval", ['version_lock' => 1])
        ->assertOk();

    $this->actingAs($reviewer)
        ->postJson("/api/ocr/extractions/{$apiExtraction->id}/four-eyes/approve", ['version_lock' => 2])
        ->assertOk()
        ->assertJsonPath('status', ExtractionStatus::Committed->value);
});

// ---------------------------------------------------------------------------
// 5. WebhookSigner & DispatchOcrWebhook SSRF Protections
// ---------------------------------------------------------------------------

it('signs and verifies HMAC-SHA256 webhooks with replay window protection', function (): void {
    $signer = new WebhookSigner;
    $payload = '{"event":"scan.completed","id":"abc"}';
    $secret = 'whsec_test_signing_secret_12345';
    $ts = 1766600000;

    $header = $signer->sign($payload, $secret, $ts);
    expect($header)->toMatch('/^t=1766600000,v1=[0-9a-f]{64}$/');
    expect($signer->verify($payload, $header, $secret, 300, $ts + 60))->toBeTrue();
    expect($signer->verify($payload.' ', $header, $secret, 300, $ts + 60))->toBeFalse();
    expect($signer->verify($payload, $header, 'wrong_secret', 300, $ts + 60))->toBeFalse();
    expect($signer->verify($payload, $header, $secret, 300, $ts + 301))->toBeFalse();
});

it('blocks SSRF targets and signs outbound webhook requests in DispatchOcrWebhook', function (): void {
    $blockedUrls = [
        'https://127.0.0.1/hook',
        'https://169.254.169.254/latest/meta-data',
        'https://10.0.0.5/hook',
        'https://172.16.0.1/hook',
        'https://192.168.1.1/hook',
        'https://[::1]/hook',
        'https://localhost/hook',
        'http://93.184.216.34/hook',
        'file:///etc/passwd',
        'https://user:pass@93.184.216.34/hook',
        'https://2130706433/hook',
    ];

    foreach ($blockedUrls as $url) {
        try {
            DispatchOcrWebhook::validateTargetUrl($url, allowInsecureLocal: false);
            test()->fail("Expected SSRF validation to reject {$url}.");
        } catch (OcrException $e) {
            expect($e->errorCode, "URL {$url}")->toBe('webhook_ssrf_blocked');
            expect($e->httpStatus, "URL {$url}")->toBe(422);
        }
    }

    $secret = 'whsec_delivery_secret_9876';
    $capturedHeader = '';
    $capturedBody = '';
    Http::fake([
        'https://93.184.216.34/webhook' => function ($request) use (&$capturedHeader, &$capturedBody) {
            $capturedHeader = (string) $request->header(WebhookSigner::SIGNATURE_HEADER)[0];
            $capturedBody = $request->body();

            return Http::response(['ok' => true], 200);
        },
    ]);

    $job = DispatchOcrWebhook::forEndpoint(
        url: 'https://93.184.216.34/webhook',
        event: 'scan.completed',
        payload: ['scan_id' => 'scan-wh-1'],
        secret: $secret,
        deliveryId: 'deliv-1',
    );
    expect($job->__debugInfo()['encryptedSecret'])->toBe('[REDACTED]');
    expect($job->__debugInfo()['payload'])->toBe('[REDACTED]');

    $job->handle(new WebhookSigner);
    expect((new WebhookSigner)->verify($capturedBody, $capturedHeader, $secret))->toBeTrue();
});

// ---------------------------------------------------------------------------
// 6. MultiProviderComparator & POST /ocr/scans/{scan}/ai/compare
// ---------------------------------------------------------------------------

it('returns 404 when AI is disabled for /ocr/scans/{scan}/ai/compare', function (): void {
    $user = makeV20User(10);
    $scanId = seedV20Scan($user, OcrResult::mock(text: 'Local only', id: 'scan-cmp-disabled'));

    expect(config('ocr.ai.default'))->toBeNull();
    expect(Route::has('ocr.scans.ai.compare'))->toBeFalse();

    $this->actingAs($user)
        ->postJson("/ocr/scans/{$scanId}/ai/compare", [
            'providers' => ['fake'],
            'prompt' => 'Summarize',
        ])
        ->assertNotFound();

    config()->set('ocr.routes.ai_enabled', true);
    Route::middleware(['web', 'auth'])
        ->prefix('ocr')
        ->group(dirname(__DIR__, 2).'/routes/web.php');

    $this->actingAs($user)
        ->postJson("/ocr/scans/{$scanId}/ai/compare", [
            'providers' => ['fake'],
            'prompt' => 'Summarize',
        ])
        ->assertNotFound()
        ->assertJsonPath('code', 'ai_disabled');
});

it('enforces per-provider consent, ownership, browser client_only, stripping, and excerpt/page scoping on ai/compare', function (): void {
    config()->set('ocr.routes.ai_enabled', true);
    config()->set('ocr.ai.default', 'fake_alpha');
    config()->set('ocr.ai.allowed_providers', ['fake_alpha', 'fake_beta', 'browser']);

    Route::middleware(['web', 'auth'])
        ->prefix('ocr')
        ->group(dirname(__DIR__, 2).'/routes/web.php');

    $profileAlpha = new PrivacyProfile(
        providerName: 'Alpha Sandbox AI',
        locality: DataLocality::External,
        requiresConsent: true,
        endpointRegion: 'EU-Test',
    );
    $profileBeta = new PrivacyProfile(
        providerName: 'Beta Sandbox AI',
        locality: DataLocality::External,
        requiresConsent: true,
        endpointRegion: 'US-Test',
    );

    $fakeAlpha = OcrAiFake::fake(responses: 'Alpha comparison draft', providerKey: 'fake_alpha', profile: $profileAlpha);
    $fakeBeta = OcrAiFake::fake(responses: 'Beta comparison draft', providerKey: 'fake_beta', profile: $profileBeta);

    $owner = makeV20User(11);
    $otherUser = makeV20User(12);

    $secretWord = new OcrWord('SECRET99', 0.99, new BoundingBox(0.1, 0.1, 0.2, 0.05));
    $publicWord = new OcrWord('PUBLIC1', 0.99, new BoundingBox(0.5, 0.1, 0.2, 0.05));
    $page1 = new OcrPageResult(
        pageNumber: 1,
        widthPx: 1000,
        heightPx: 1000,
        lines: [new OcrLine('SECRET99 PUBLIC1', 0.99, new BoundingBox(0.1, 0.1, 0.6, 0.05), [$secretWord, $publicWord])],
        words: [$secretWord, $publicWord],
    );
    $page2 = new OcrPageResult(
        pageNumber: 2,
        widthPx: 1000,
        heightPx: 1000,
        lines: [new OcrLine('PAGE TWO ONLY', 0.99, new BoundingBox(0.1, 0.1, 0.5, 0.05))],
    );
    $scanResult = OcrResult::mock(
        text: "SECRET99 PUBLIC1\n\nPAGE TWO ONLY",
        pages: [$page1, $page2],
        id: 'scan-cmp-1',
    );
    $scanId = seedV20Scan($owner, $scanResult, [
        'redactionZones' => [
            ['page' => 1, 'bbox' => ['x' => 0.08, 'y' => 0.08, 'w' => 0.25, 'h' => 0.08]],
        ],
    ]);

    // Other user rejected by VerifyScanOwnership (403).
    $this->actingAs($otherUser)
        ->postJson("/ocr/scans/{$scanId}/ai/compare", [
            'providers' => ['fake_alpha'],
            'prompt' => 'Compare',
        ])
        ->assertForbidden()
        ->assertJsonPath('code', 'forbidden');

    // Valid consent for fake_alpha only; fake_beta missing consent; browser client_only; disallowed provider forbidden.
    $alphaHash = ConsentPolicyHasher::forProvider('fake_alpha', $profileAlpha);
    $response = $this->actingAs($owner)
        ->postJson("/ocr/scans/{$scanId}/ai/compare", [
            'providers' => ['fake_alpha', 'fake_beta', 'browser', 'unlisted_provider'],
            'prompt' => 'Summarize record',
            'page_numbers' => [1],
            'sensitive_values' => ['token_val' => 'SECRET99'],
            'consent_by_provider' => [
                'fake_alpha' => [
                    'ai_consent_confirmed' => true,
                    'ai_consent_provider' => 'fake_alpha',
                    'ai_consent_policy_hash' => $alphaHash,
                ],
            ],
        ])
        ->assertOk();

    $rows = collect($response->json('results'))->keyBy('provider');
    expect($rows['fake_alpha']['status'])->toBe('completed');
    expect($rows['fake_alpha']['http_status'])->toBe(200);
    expect($rows['fake_alpha']['content'])->toBe('Alpha comparison draft');
    expect($rows['fake_alpha']['stripped_sensitive_fields'])->not->toBeEmpty();

    expect($rows['fake_beta']['status'])->toBe('consent_required');
    expect($rows['fake_beta']['http_status'])->toBe(428);
    expect($rows['fake_beta']['error_code'])->toBe('ai_consent_required');
    $fakeBeta->assertNothingSent();

    expect($rows['browser']['status'])->toBe('client_only');
    expect($rows['browser']['http_status'])->toBe(422);
    expect($rows['browser']['error_code'])->toBe('browser_provider_client_only');

    expect($rows['unlisted_provider']['status'])->toBe('forbidden');
    expect($rows['unlisted_provider']['http_status'])->toBe(403);

    $sentText = (string) ($fakeAlpha->recorded()[0]['request']->documentText ?? '');
    expect($sentText)->toContain('PUBLIC1');
    expect($sentText)->not->toContain('SECRET99');
    expect($sentText)->not->toContain('PAGE TWO ONLY');

    // Selected excerpt scope overrides full document text.
    $comparator = app(MultiProviderComparator::class);
    $excerptRows = $comparator->compare(
        request: new AiRequest(prompt: 'Clean excerpt', scope: ContextScope::SelectedExcerpt, documentText: 'EXCERPT ONLY TEXT'),
        providerKeys: ['fake_alpha'],
        consentMetaByProvider: [
            'fake_alpha' => [
                'ai_consent_confirmed' => true,
                'ai_consent_provider' => 'fake_alpha',
                'ai_consent_policy_hash' => $alphaHash,
            ],
        ],
    );
    expect($excerptRows[0]['status'])->toBe('completed');
    expect($fakeAlpha->recorded()[1]['request']->documentText)->toBe('EXCERPT ONLY TEXT');
});

// ---------------------------------------------------------------------------
// 7. ModelTargetScaffolder, PatternLearner, ChainOfCustodyHasher, QaSampler
// ---------------------------------------------------------------------------

it('scaffolds allowlisted OcrTarget from model attributes and respects explicit only allowlist', function (): void {
    $scaffolder = new ModelTargetScaffolder;

    $defaultTarget = $scaffolder->fromModel(TestV20ScaffoldRecord::class);
    expect($defaultTarget->key())->toBe('scaffold_record');
    expect($defaultTarget->getLabel())->toBe('Scaffold Record');
    expect($defaultTarget->isAuthorized(null))->toBeTrue();
    expect($defaultTarget->allowedFieldKeys())->toContain('title', 'amount', 'tax_ref');
    expect($defaultTarget->allowedFieldKeys())->not->toContain('secret_token', 'is_admin', 'tenant_id', 'password', 'notes');

    expect($defaultTarget->field('title')?->isRequired())->toBeTrue();
    expect($defaultTarget->field('title')?->getLabel())->toBe('Record Title');
    expect($defaultTarget->field('title')?->getRules())->toBe(['max:100']);
    expect($defaultTarget->field('amount')?->getType())->toBe('decimal');
    expect($defaultTarget->field('tax_ref')?->isSensitive())->toBeTrue();
    expect($defaultTarget->field('tax_ref')?->isPii())->toBeTrue();

    $restricted = $scaffolder->fromModel(TestV20ScaffoldRecord::class, only: ['title', 'amount']);
    expect($restricted->allowedFieldKeys())->toBe(['title', 'amount']);

    expect(static fn () => $scaffolder->fromModel(stdClass::class))
        ->toThrow(InvalidArgumentException::class);
});

it('learns deterministic template updates without AI and rejects PII anchors', function (): void {
    $template = new OcrTemplateData(
        id: 'tpl-learn-1',
        slug: 'learn-record',
        name: 'Learn Record',
        definition: [
            'zones' => [
                [
                    'id' => 'z_ref',
                    'key' => 'ref_code',
                    'label' => 'Reference Code',
                    'type' => 'field',
                    'bbox' => ['x' => 0.1, 'y' => 0.1, 'w' => 0.2, 'h' => 0.05],
                    'strategy' => 'zone',
                    'target_field_path' => 'ref_code',
                ],
            ],
        ],
    );

    $learner = new PatternLearner;
    $suggestions = $learner->suggestUpdates($template, [
        [
            'field_key' => 'ref_code',
            'original_value' => 'ab-100',
            'corrected_value' => 'AB-100',
            'corrected_bbox' => ['x' => 0.4, 'y' => 0.3, 'w' => 0.25, 'h' => 0.05],
            'anchor_text' => 'Ref Code:',
        ],
        [
            'field_key' => 'ref_code',
            'original_value' => 'cd-200',
            'corrected_value' => 'CD-200',
            'corrected_bbox' => ['x' => 0.4, 'y' => 0.3, 'w' => 0.25, 'h' => 0.05],
            'anchor_text' => 'alice@example.test',
        ],
    ]);

    expect($suggestions)->toHaveCount(1);
    expect($suggestions[0]['changes']['anchor_text'] ?? null)->toBe('Ref Code:');
    expect($suggestions[0]['changes']['strategy'] ?? null)->toBe('anchor_relative');
    expect($suggestions[0]['changes']['pattern'] ?? null)->toBe('([A-Z]{1,6}-\d{1,12})');
    expect($suggestions[0]['changes']['transforms'] ?? [])->toContain(['type' => 'uppercase']);

    $updated = $learner->applySuggestions($template, $suggestions);
    expect($updated->version)->toBe(2);
    expect($template->version)->toBe(1);

    // Explicit PII anchor must be blocked during applySuggestions as well.
    $piiBlocked = $learner->applySuggestions($template, [
        [
            'zone_id' => 'z_ref',
            'field_key' => 'ref_code',
            'changes' => [
                'anchor_text' => 'GB82WEST12345698765432',
            ],
        ],
    ]);
    expect($piiBlocked->version)->toBe(1);
    expect($piiBlocked->definition['zones'][0]['anchor_text'] ?? null)->toBeNull();

    // LearnTemplateCorrectionsAction round-trip with JsonFileTemplateStore.
    $tempDir = makeV20TempDir('anagnosis-learn-');
    try {
        $store = new JsonFileTemplateStore($tempDir);
        $store->save($template, null);
        $action = new LearnTemplateCorrectionsAction($store, $learner);
        $result = $action->execute('learn-record', [
            [
                'field_key' => 'ref_code',
                'original_value' => 'ab-100',
                'corrected_value' => 'AB-100',
                'anchor_text' => 'Ref Code:',
            ],
        ], apply: true);
        expect($result['applied'])->toBeTrue();
        expect($result['version'])->toBe(2);
    } finally {
        File::deleteDirectory($tempDir);
    }
});

it('builds tamper-evident ChainOfCustodyHasher chains and deterministic QaSampler selections', function (): void {
    $hasher = new ChainOfCustodyHasher;
    $payloadA = $hasher->hashPayload(['b' => 2, 'a' => ['y' => 1, 'x' => 0]]);
    $payloadB = $hasher->hashPayload(['a' => ['x' => 0, 'y' => 1], 'b' => 2]);
    expect($payloadA)->toBe($payloadB);

    $hash1 = $hasher->hash(
        fileHash: hash('sha256', 'file-1'),
        scanId: 'scan-1',
        templateVersion: 2,
        driver: 'fixture',
        extractedPayloadHash: $payloadA,
        previousHash: null,
        committedAt: '2026-12-24T12:00:00Z',
    );
    $hash2 = $hasher->hash(
        fileHash: hash('sha256', 'file-2'),
        scanId: 'scan-2',
        templateVersion: 2,
        driver: 'fixture',
        extractedPayloadHash: $payloadB,
        previousHash: $hash1,
        committedAt: '2026-12-24T14:00:00+02:00',
    );

    expect($hasher->verify($hash1, hash('sha256', 'file-1'), 'scan-1', 2, 'fixture', $payloadA, null, '2026-12-24T12:00:00Z'))->toBeTrue();
    expect($hasher->verify($hash2, hash('sha256', 'file-2'), 'scan-2', 2, 'fixture', $payloadB, $hash1, '2026-12-24T12:00:00Z'))->toBeTrue();
    expect($hasher->verify($hash2, hash('sha256', 'file-2'), 'scan-2', 3, 'fixture', $payloadB, $hash1, '2026-12-24T12:00:00Z'))->toBeFalse();
    expect($hasher->verify('not-a-hash', hash('sha256', 'file-1'), 'scan-1', 2, 'fixture', $payloadA, null, '2026-12-24T12:00:00Z'))->toBeFalse();

    $sampler = new QaSampler;
    expect($sampler->shouldSample(0.0, 'seed-1'))->toBeFalse();
    expect($sampler->shouldSample(1.0, 'seed-1'))->toBeTrue();
    expect($sampler->resolveExtractionStatus(ExtractionStatus::Committed, 0.0, 'seed-1'))->toBe(ExtractionStatus::Committed);
    expect($sampler->resolveExtractionStatus(ExtractionStatus::Committed, 1.0, 'seed-1'))->toBe(ExtractionStatus::PendingApproval);

    $first = $sampler->shouldSample(0.25, 'fixed-seed-42');
    expect($sampler->shouldSample(0.25, 'fixed-seed-42'))->toBe($first);

    $hits = 0;
    for ($i = 0; $i < 400; $i++) {
        if ($sampler->shouldSample(0.5, "record-seed-{$i}")) {
            $hits++;
        }
    }
    expect($hits)->toBeGreaterThan(140);
    expect($hits)->toBeLessThan(260);
});

// ---------------------------------------------------------------------------
// 8. CheckDateTriggersCommand idempotency
// ---------------------------------------------------------------------------

it('evaluates due date triggers idempotently with ocr:triggers:check --dry-run and real run', function (): void {
    migrateV20Tables();
    Event::fake([OcrDateTriggerFired::class]);

    $due = OcrDateTrigger::query()->create([
        'field_key' => 'renewal_date',
        'target_date' => '2026-07-01',
        'offset_days' => -30,
        'trigger_at' => '2026-06-01 09:00:00',
        'payload' => ['note' => 'Due soon'],
    ]);
    $future = OcrDateTrigger::query()->create([
        'field_key' => 'expiry_date',
        'target_date' => '2027-01-01',
        'offset_days' => -30,
        'trigger_at' => '2026-12-01 09:00:00',
        'payload' => ['note' => 'Future'],
    ]);

    $this->artisan('ocr:triggers:check', ['--date' => '2026-06-15', '--dry-run' => true])
        ->expectsOutputToContain('[DRY RUN]')
        ->assertSuccessful();

    expect($due->fresh()?->fired_at)->toBeNull();
    Event::assertNotDispatched(OcrDateTriggerFired::class);

    $this->artisan('ocr:triggers:check', ['--date' => '2026-06-15'])
        ->assertSuccessful();

    expect($due->fresh()?->fired_at)->not->toBeNull();
    expect($future->fresh()?->fired_at)->toBeNull();
    Event::assertDispatchedTimes(OcrDateTriggerFired::class, 1);

    // Re-running must never double-fire.
    $this->artisan('ocr:triggers:check', ['--date' => '2026-06-15'])
        ->assertSuccessful();
    Event::assertDispatchedTimes(OcrDateTriggerFired::class, 1);

    $this->artisan('ocr:triggers:check', ['--date' => 'not-a-valid-date'])
        ->assertFailed();
});

// ---------------------------------------------------------------------------
// 9. Public signed handoff & drop-link endpoints
// ---------------------------------------------------------------------------

it('creates signed handoff and drop links, hides secrets, enforces quotas and MIME checks', function (): void {
    migrateV20Tables();
    Storage::fake('local');

    $owner = makeV20User(55);
    $doc = OcrTestDocument::make(240, 180)->heading('GUEST UPLOAD');

    try {
        foreach (['/ocr/handoff', '/ocr/drop-links'] as $createEndpoint) {
            Queue::fake();

            $created = $this->actingAs($owner)
                ->postJson($createEndpoint, [
                    'target_key' => 'record',
                    'max_uploads' => 1,
                ])
                ->assertCreated()
                ->assertJsonStructure(['id', 'token', 'url', 'upload_url', 'expires_at', 'max_uploads', 'remaining_uploads']);

            $plainToken = (string) $created->json('token');
            $signedShowUrl = (string) $created->json('url');
            $signedUploadUrl = (string) $created->json('upload_url');
            $linkRow = OcrDropLink::query()->find($created->json('id'));

            expect($plainToken)->not->toBe('');
            expect($linkRow?->token_hash)->toBe(hash('sha256', $plainToken));

            // Unsigned guest GET returns 403.
            $unsignedPath = $createEndpoint === '/ocr/handoff'
                ? "/ocr/handoff/{$plainToken}"
                : "/ocr/drop/{$plainToken}";
            $this->app['auth']->forgetGuards();
            $this->getJson($unsignedPath)->assertForbidden();

            // Valid signed guest GET returns 200 without leaking secrets or internal paths.
            $this->getJson($signedShowUrl)
                ->assertOk()
                ->assertJsonPath('active', true)
                ->assertJsonPath('remaining_uploads', 1)
                ->assertJsonMissingPath('token')
                ->assertJsonMissingPath('token_hash')
                ->assertJsonMissingPath('owner_id')
                ->assertJsonMissingPath('owner_type')
                ->assertJsonMissingPath('original_path')
                ->assertJsonMissingPath('disk');

            // Disallowed MIME upload returns 415 without consuming quota.
            $spoofPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anagnosis-guest-spoof-'.bin2hex(random_bytes(5)).'.png';
            file_put_contents($spoofPath, '<html><body>not an image</body></html>');
            try {
                $spoofFile = new UploadedFile($spoofPath, 'spoof.png', 'image/png', null, true);
                $this->post($signedUploadUrl, ['file' => $spoofFile], ['Accept' => 'application/json'])
                    ->assertStatus(415)
                    ->assertJsonPath('code', 'unsupported_format');
                expect($linkRow?->fresh()?->upload_count)->toBe(0);
                Queue::assertNotPushed(ProcessOcrDocument::class);
            } finally {
                @unlink($spoofPath);
            }

            // Valid upload queues scan (202), dispatches ProcessOcrDocument, and increments upload_count.
            $uploadResponse = $this->post($signedUploadUrl, ['file' => $doc->toUploadedFile('guest.png', 'png')], ['Accept' => 'application/json'])
                ->assertStatus(202)
                ->assertJsonPath('status', 'queued')
                ->assertJsonPath('upload_count', 1)
                ->assertJsonPath('remaining_uploads', 0);

            $queuedScanId = (string) $uploadResponse->json('scan_id');
            Queue::assertPushed(
                ProcessOcrDocument::class,
                static fn (ProcessOcrDocument $job): bool => $job->scanId === $queuedScanId,
            );
            Queue::assertPushed(ProcessOcrDocument::class, 1);

            // Second upload after quota reached returns 429.
            $this->post($signedUploadUrl, ['file' => $doc->toUploadedFile('guest2.png', 'png')], ['Accept' => 'application/json'])
                ->assertStatus(429);
        }
    } finally {
        $doc->cleanup();
    }
});

// ---------------------------------------------------------------------------
// 10. StreamFigureAction security headers & traversal rejection
// ---------------------------------------------------------------------------

it('enforces signed ownership, traversal rejection, and safe headers on StreamFigureAction', function (): void {
    Storage::fake('local');
    $owner = makeV20User(61);
    $other = makeV20User(62);
    $scanId = 'scan-fig-1';
    $pngBytes = makeV20SolidPngBytes(20, 20, 40, 80, 120);

    Storage::disk('local')->put("anagnosis/scans/{$scanId}/figures/fig_1.png", $pngBytes);
    seedV20Scan($owner, OcrResult::mock(text: 'Figure doc', id: $scanId));

    // Invalid signature -> 403
    $this->actingAs($owner)
        ->get("/ocr/scans/{$scanId}/figures/fig_1")
        ->assertForbidden();

    // Wrong user with valid signature -> 403
    $signedUrl = URL::temporarySignedRoute('ocr.scans.figures.show', now()->addMinutes(10), [
        'scan' => $scanId,
        'figure' => 'fig_1',
    ]);
    $this->actingAs($other)->get($signedUrl)->assertForbidden();

    // Traversal figure ID via HTTP -> 404
    $badUrl = URL::temporarySignedRoute('ocr.scans.figures.show', now()->addMinutes(10), [
        'scan' => $scanId,
        'figure' => 'bad.traversal!',
    ]);
    $this->actingAs($owner)
        ->get($badUrl)
        ->assertNotFound()
        ->assertJsonPath('code', 'figure_not_found');

    // Direct action rejects ../ traversal
    $action = app(StreamFigureAction::class);
    try {
        $action->execute($scanId, '../secret');
        test()->fail('Expected traversal figure id to fail with 404.');
    } catch (OcrException $e) {
        expect($e->httpStatus)->toBe(404);
        expect($e->errorCode)->toBe('figure_not_found');
    }

    // Valid owner request returns safe image headers
    $response = $this->actingAs($owner)->get($signedUrl)->assertOk();
    expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    expect((string) $response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
    expect($response->headers->get('Content-Type'))->toBe('image/png');
});

// ---------------------------------------------------------------------------
// 11. Offline Enrichment Resolvers
// ---------------------------------------------------------------------------

it('runs all offline enrichment resolvers with isExternal() === false', function (): void {
    $isbn = new IsbnEnrichmentResolver;
    expect($isbn->isExternal())->toBeFalse();
    $isbn10 = $isbn->resolve('0-306-40615-2', []);
    expect($isbn10->found)->toBeTrue();
    expect($isbn10->value)->toBe('9780306406157');
    expect($isbn->resolve('080442957X', [])->found)->toBeTrue();
    expect($isbn->resolve('978-0-306-40615-7', [])->found)->toBeTrue();
    expect($isbn->resolve('978-0-306-40615-0', [])->found)->toBeFalse();

    $ean = new EanEnrichmentResolver;
    expect($ean->isExternal())->toBeFalse();
    $ean13 = $ean->resolve('4006381333931', []);
    expect($ean13->found)->toBeTrue();
    expect($ean13->metadata['gs1_range'])->toBe('GS1 Germany');
    expect($ean->resolve('96385074', [])->found)->toBeTrue();
    expect($ean->resolve('4006381333932', [])->found)->toBeFalse();

    $postcode = new PostcodeEnrichmentResolver;
    expect($postcode->isExternal())->toBeFalse();
    expect($postcode->resolve('sw1a1aa', ['country' => 'GB'])->value)->toBe('SW1A 1AA');
    expect($postcode->resolve('902101234', ['country' => 'US'])->value)->toBe('90210-1234');
    expect($postcode->resolve('1012ab', ['country' => 'NL'])->value)->toBe('1012 AB');
    expect($postcode->resolve('10115', ['country' => 'DE'])->value)->toBe('10115');
    expect($postcode->resolve('INVALID', ['country' => 'GB'])->found)->toBeFalse();

    $checksum = new ChecksumEnrichmentResolver;
    expect($checksum->isExternal())->toBeFalse();
    $iban = $checksum->resolve('GB82 WEST 1234 5698 7654 32', []);
    expect($iban->found)->toBeTrue();
    expect((string) $iban->value)->toContain('****')->not->toContain('12345698');
    expect($checksum->resolve('GB82 WEST 1234 5698 7654 33', [])->found)->toBeFalse();

    $luhn = $checksum->resolve('4242 4242 4242 4242', []);
    expect($luhn->found)->toBeTrue();
    expect($luhn->value)->toBe('**** **** **** 4242');
    expect($checksum->resolve('4242 4242 4242 4241', [])->found)->toBeFalse();
});

// ---------------------------------------------------------------------------
// 12. Full Route Parity (74 web + 74 API across verb, URI, name, middleware)
// ---------------------------------------------------------------------------

it('registers 1:1 route parity of 74 routes each across routes/web.php and routes/api.php', function (): void {
    $extractRoutes = static function (string $filePath): array {
        $source = (string) file_get_contents($filePath);
        preg_match_all(
            "/Route::(get|post|put|patch|delete)\(\s*'([^']+)'\s*,([\s\S]*?)->name\(\s*'([^']+)'\s*\)/",
            $source,
            $matches,
            PREG_SET_ORDER,
        );

        $routes = [];
        foreach ($matches as $match) {
            $body = $match[3];
            $middleware = '';
            if (preg_match('/->middleware\(([^)]+)\)/', $body, $mwMatch) === 1) {
                $middleware = trim($mwMatch[1]);
            }

            $routes[] = [
                'method' => strtoupper($match[1]),
                'uri' => $match[2],
                'name' => preg_replace('/^api\./', '', $match[4]),
                'middleware' => $middleware,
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

// ---------------------------------------------------------------------------
// 13. Wave 15R1 Hardening Regressions
// ---------------------------------------------------------------------------

it('blocks NAT64 local-use, trailing-dot localhost, and port 0 SSRF targets, keeps stable deliveryId, and uses retryUntil without $tries on DispatchOcrWebhook', function (): void {
    $blockedUrls = [
        'https://[64:ff9b:1::a9fe:a9fe]/hook',
        'https://localhost./hook',
        'https://93.184.216.34:0/hook',
    ];

    foreach ($blockedUrls as $url) {
        try {
            DispatchOcrWebhook::validateTargetUrl($url, allowInsecureLocal: false);
            test()->fail("Expected SSRF validation to reject {$url}.");
        } catch (OcrException $e) {
            expect($e->errorCode, "URL {$url}")->toBe('webhook_ssrf_blocked');
            expect($e->httpStatus, "URL {$url}")->toBe(422);
        }
    }

    expect(DispatchOcrWebhook::isDisallowedIp('64:ff9b:1::a9fe:a9fe'))->toBeTrue();

    $job = DispatchOcrWebhook::forEndpoint(
        url: 'https://93.184.216.34/webhook',
        event: 'scan.completed',
        payload: ['scan_id' => 'scan-r1-wh'],
        secret: 'whsec_r1_secret_value',
    );

    expect($job->deliveryId)->not->toBe('');
    /** @var DispatchOcrWebhook $restored */
    $restored = unserialize(serialize($job));
    expect($restored->deliveryId)->toBe($job->deliveryId);

    expect(property_exists(DispatchOcrWebhook::class, 'tries'))->toBeFalse();
    expect(method_exists(DispatchOcrWebhook::class, 'retryUntil'))->toBeTrue();
    expect($job->retryUntil())->toBeInstanceOf(DateTimeInterface::class);
});

it('fails closed on null submitter, blocks self-rejection, rejects PendingApproval bypasses, and enforces reviewOcrExtractions gate', function (): void {
    migrateV20Tables();

    $submitter = makeV20User(301);
    $reviewer = makeV20User(302);
    $fourEyes = app(FourEyesApprovalService::class);
    $crud = app(ExtractionCrudActions::class);
    $action = app(FourEyesAction::class);

    // Null committed_by_user_id must fail closed on canApprove, approve, and reject.
    $nullSubmitter = seedV20Extraction($submitter, ExtractionStatus::PendingApproval);
    $nullSubmitter->forceFill(['committed_by_user_id' => null])->save();
    $nullSubmitter->refresh();

    expect($fourEyes->canApprove($nullSubmitter, $reviewer))->toBeFalse();

    try {
        $fourEyes->approve($nullSubmitter, $reviewer, expectedVersion: 1);
        test()->fail('Expected FourEyesApprovalService::approve() to fail closed when committed_by_user_id is null.');
    } catch (OcrException $e) {
        expect($e->httpStatus)->toBe(403);
        expect($e->errorCode)->toBe('four_eyes_submitter_required');
    }

    try {
        $fourEyes->reject($nullSubmitter, $reviewer, reason: 'Missing submitter', expectedVersion: 1);
        test()->fail('Expected FourEyesApprovalService::reject() to fail closed when committed_by_user_id is null.');
    } catch (OcrException $e) {
        expect($e->httpStatus)->toBe(403);
        expect($e->errorCode)->toBe('four_eyes_self_review_forbidden');
    }

    // Self-rejection forbidden.
    $pending = seedV20Extraction($submitter, ExtractionStatus::PendingApproval);
    try {
        $fourEyes->reject($pending, $submitter, reason: 'Self reject', expectedVersion: 1);
        test()->fail('Expected self-rejection to be forbidden.');
    } catch (OcrException $e) {
        expect($e->httpStatus)->toBe(403);
        expect($e->errorCode)->toBe('four_eyes_self_review_forbidden');
    }

    // ExtractionCrudActions::approveAndNext() and update() cannot bypass PendingApproval.
    try {
        $crud->approveAndNext($pending->id, expectedVersion: 1, user: $submitter);
        test()->fail('Expected approveAndNext() to reject PendingApproval extraction.');
    } catch (OcrException $e) {
        expect($e->httpStatus)->toBe(409);
        expect($e->errorCode)->toBe('four_eyes_approval_required');
    }

    try {
        $crud->update($pending->id, ['version_lock' => 1, 'mapped_payload' => ['reference_code' => 'BYPASS']], $submitter);
        test()->fail('Expected update() to reject editing PendingApproval extraction.');
    } catch (OcrException $e) {
        expect($e->httpStatus)->toBe(409);
        expect($e->errorCode)->toBe('four_eyes_approval_required');
    }

    $draft = seedV20Extraction($submitter, ExtractionStatus::Draft);
    try {
        $crud->update($draft->id, ['version_lock' => 1, 'status' => ExtractionStatus::Committed->value], $submitter);
        test()->fail('Expected update() to reject transitioning draft directly to committed.');
    } catch (OcrException $e) {
        expect($e->httpStatus)->toBe(409);
        expect($e->errorCode)->toBe('four_eyes_approval_required');
    }

    // FourEyesAction enforces reviewOcrExtractions gate.
    Gate::define('reviewOcrExtractions', static fn (): bool => false);

    try {
        $action->approve($pending->id, $reviewer, expectedVersion: 1);
        test()->fail('Expected FourEyesAction::approve() to deny when reviewOcrExtractions gate returns false.');
    } catch (OcrException $e) {
        expect($e->httpStatus)->toBe(403);
        expect($e->errorCode)->toBe('forbidden');
    }

    try {
        $action->reject($pending->id, $reviewer, reason: 'Denied by gate', expectedVersion: 1);
        test()->fail('Expected FourEyesAction::reject() to deny when reviewOcrExtractions gate returns false.');
    } catch (OcrException $e) {
        expect($e->httpStatus)->toBe(403);
        expect($e->errorCode)->toBe('forbidden');
    }
});

it('enforces allow_freeform_prompts = false with 403 ai_freeform_disabled on CompareAiProvidersAction', function (): void {
    config()->set('ocr.ai.default', 'fake_alpha');
    config()->set('ocr.ai.allowed_providers', ['fake_alpha']);
    config()->set('ocr.ai.allow_freeform_prompts', false);

    $profile = new PrivacyProfile(
        providerName: 'Alpha Sandbox AI',
        locality: DataLocality::External,
        requiresConsent: true,
        endpointRegion: 'EU-Test',
    );
    $fakeAlpha = OcrAiFake::fake(responses: 'Action output', providerKey: 'fake_alpha', profile: $profile);
    $owner = makeV20User(311);
    $scanId = seedV20Scan($owner, OcrResult::mock(text: 'Safe body', id: 'scan-r1-freeform'));
    $action = app(CompareAiProvidersAction::class);

    $blockedPayloads = [
        ['scan_id' => $scanId, 'providers' => ['fake_alpha'], 'prompt' => 'Custom freeform prompt'],
        ['scan_id' => $scanId, 'providers' => ['fake_alpha'], 'action_key' => 'summarize', 'prompt' => 'Override prompt'],
        ['scan_id' => $scanId, 'providers' => ['fake_alpha'], 'action_key' => 'summarize', 'system_prompt' => 'Override system'],
        ['scan_id' => $scanId, 'providers' => ['fake_alpha'], 'action_key' => 'unknown_action'],
    ];

    foreach ($blockedPayloads as $payload) {
        try {
            $action->execute($payload, $owner);
            test()->fail('Expected CompareAiProvidersAction to reject freeform prompt when allow_freeform_prompts is false.');
        } catch (OcrException $e) {
            expect($e->httpStatus)->toBe(403);
            expect($e->errorCode)->toBe('ai_freeform_disabled');
        }
    }

    $fakeAlpha->assertNothingSent();
});

it('reads Laravel 11/12 casts() method in ModelTargetScaffolder', function (): void {
    $scaffolder = new ModelTargetScaffolder;
    $target = $scaffolder->fromModel(TestV20MethodCastsRecord::class);

    expect($target->allowedFieldKeys())->toBe(['published_on', 'unit_price', 'is_verified']);
    expect($target->field('published_on')?->getType())->toBe('date');
    expect($target->field('unit_price')?->getType())->toBe('decimal');
    expect($target->field('is_verified')?->getType())->toBe('boolean');
});

it('preserves existing anchor_relative strategy and ignores redaction zones in PatternLearner', function (): void {
    $template = new OcrTemplateData(
        id: 'tpl-r1-preserve',
        slug: 'preserve-record',
        name: 'Preserve Record',
        definition: [
            'zones' => [
                [
                    'id' => 'z_ref',
                    'key' => 'ref_code',
                    'label' => 'Reference Code',
                    'type' => 'field',
                    'bbox' => ['x' => 0.1, 'y' => 0.1, 'w' => 0.2, 'h' => 0.05],
                    'strategy' => 'anchor_relative',
                    'anchor_text' => 'Invoice No:',
                    'target_field_path' => 'ref_code',
                ],
                [
                    'id' => 'z_redact',
                    'key' => 'secret_code',
                    'label' => 'Redacted Secret',
                    'type' => 'redaction',
                    'bbox' => ['x' => 0.1, 'y' => 0.4, 'w' => 0.3, 'h' => 0.05],
                ],
            ],
        ],
    );

    $learner = new PatternLearner;
    $suggestions = $learner->suggestUpdates($template, [
        [
            'field_key' => 'ref_code',
            'original_value' => 'INV-100',
            'corrected_value' => 'INV-100',
        ],
        [
            'field_key' => 'secret_code',
            'zone_id' => 'z_redact',
            'original_value' => 'SEC-999',
            'corrected_value' => 'SEC-999',
            'anchor_text' => 'Secret:',
            'corrected_bbox' => ['x' => 0.5, 'y' => 0.5, 'w' => 0.2, 'h' => 0.05],
        ],
    ]);

    expect($suggestions)->toHaveCount(1);
    expect($suggestions[0]['zone_id'])->toBe('z_ref');
    expect($suggestions[0]['changes']['pattern'] ?? null)->toBe('([A-Z]{1,6}-\d{1,12})');
    expect(array_key_exists('strategy', $suggestions[0]['changes']))->toBeFalse();

    $updated = $learner->applySuggestions($template, $suggestions);
    expect($updated->definition['zones'][0]['strategy'] ?? null)->toBe('anchor_relative');
    expect($updated->definition['zones'][0]['anchor_text'] ?? null)->toBe('Invoice No:');
    expect($updated->definition['zones'][0]['pattern'] ?? null)->toBe('([A-Z]{1,6}-\d{1,12})');

    // Redaction zone must remain untouched even if targeted directly during applySuggestions().
    $untouched = $learner->applySuggestions($template, [
        [
            'zone_id' => 'z_redact',
            'field_key' => 'secret_code',
            'changes' => [
                'bbox' => ['x' => 0.8, 'y' => 0.8, 'w' => 0.1, 'h' => 0.1],
                'anchor_text' => 'Secret:',
            ],
        ],
    ]);
    expect($untouched->version)->toBe(1);
    expect($untouched->definition['zones'][1]['bbox'])->toBe(['x' => 0.1, 'y' => 0.4, 'w' => 0.3, 'h' => 0.05]);
    expect($untouched->definition['zones'][1]['anchor_text'] ?? null)->toBeNull();
});
