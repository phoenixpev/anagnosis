<?php

declare(strict_types=1);

use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrWord;
use Phoenixpev\Anagnosis\Enums\ExportFormat;
use Phoenixpev\Anagnosis\Exporters\CsvExporter;
use Phoenixpev\Anagnosis\Exporters\MdExporter;
use Phoenixpev\Anagnosis\Exporters\PdfExporter;
use Phoenixpev\Anagnosis\Exporters\TsvExporter;
use Phoenixpev\Anagnosis\Targets\FieldTypeRegistry;
use Phoenixpev\Anagnosis\Targets\OcrField;
use Phoenixpev\Anagnosis\Targets\OcrRelation;
use Phoenixpev\Anagnosis\Targets\OcrTarget;
use Phoenixpev\Anagnosis\Targets\SchemaDriftDetector;

enum SampleStatusEnum: string
{
    case Draft = 'draft';
    case Approved = 'approved';
}

it('registers and parses all 12 built-in field types strictly including OCR date typos and rollover defense', function (): void {
    $registry = new FieldTypeRegistry;
    $expectedTypes = [
        'string',
        'text',
        'integer',
        'decimal',
        'money',
        'date',
        'datetime',
        'boolean',
        'enum',
        'email',
        'phone',
        'url',
    ];

    expect(array_keys($registry->all()))->toBe($expectedTypes);

    expect($registry->get('string')?->parse('  hello world  ', ['collapse_whitespace' => true, 'uppercase' => true], [])->normalized)->toBe('HELLO WORLD');
    expect($registry->get('text')?->parse("line 1\r\nline 2", [], [])->normalized)->toBe("line 1\nline 2");
    expect($registry->get('integer')?->parse('1,250', [], [])->normalized)->toBe(1250);
    expect($registry->get('integer')?->parse('12.5', [], [])->parsedOk)->toBeFalse();

    expect($registry->get('decimal')?->parse('1,234.56', [], [])->normalized)->toBe('1234.56');
    expect($registry->get('decimal')?->parse('1.234,56', [], [])->normalized)->toBe('1234.56');

    $moneyParsed = $registry->get('money')?->parse('$1,240.50', [], []);
    expect($moneyParsed?->parsedOk)->toBeTrue();
    expect($moneyParsed?->normalized)->toBe('1240.50');
    expect($moneyParsed?->metadata['currency'] ?? null)->toBe('USD');

    $moneyParens = $registry->get('money')?->parse('(£45.10)', ['as_cents' => true], []);
    expect($moneyParens?->parsedOk)->toBeTrue();
    expect($moneyParens?->normalized)->toBe(-4510);
    expect($moneyParens?->metadata['currency'] ?? null)->toBe('GBP');

    // DateFieldType: OCR letter 'O' typo and impossible calendar rollover must fail cleanly.
    $badDate = $registry->get('date')?->parse('O1/12/2026', [], []);
    expect($badDate?->parsedOk)->toBeFalse();
    expect($badDate?->normalized)->toBeNull();
    expect($badDate?->error)->toContain('O1/12/2026');

    $rolloverDate = $registry->get('date')?->parse('31/02/2026', [], []);
    expect($rolloverDate?->parsedOk)->toBeFalse();
    expect($rolloverDate?->normalized)->toBeNull();

    expect($registry->get('date')?->parse('24/12/2026', [], [])->normalized)->toBe('2026-12-24');
    expect($registry->get('date')?->parse('2026-12-24', [], [])->normalized)->toBe('2026-12-24');

    expect($registry->get('datetime')?->parse('2026-12-24T10:30:00Z', [], [])->parsedOk)->toBeTrue();
    expect($registry->get('datetime')?->parse('31/02/2026 10:00', [], [])->parsedOk)->toBeFalse();

    expect($registry->get('boolean')?->parse('[x]', [], [])->normalized)->toBeTrue();
    expect($registry->get('boolean')?->parse('[ ]', [], [])->normalized)->toBeFalse();
    expect($registry->get('boolean')?->parse('maybe', [], [])->parsedOk)->toBeFalse();

    expect($registry->get('enum')?->parse('Approved', ['enum' => SampleStatusEnum::class], [])->normalized)->toBe('approved');
    expect($registry->get('enum')?->parse('unknown', ['enum' => SampleStatusEnum::class], [])->parsedOk)->toBeFalse();

    expect($registry->get('email')?->parse('User@Example.Test', [], [])->normalized)->toBe('user@example.test');
    expect($registry->get('email')?->parse('not-an-email', [], [])->parsedOk)->toBeFalse();

    expect($registry->get('phone')?->parse('+44 (20) 7946-0958', [], [])->normalized)->toBe('+442079460958');
    expect($registry->get('phone')?->parse('555-CALL-NOW', [], [])->parsedOk)->toBeFalse();

    expect($registry->get('url')?->parse('https://example.test/doc', [], [])->normalized)->toBe('https://example.test/doc');
    expect($registry->get('url')?->parse('javascript:alert(1)', [], [])->parsedOk)->toBeFalse();
    expect($registry->get('url')?->parse('data:text/html,<h1>x</h1>', [], [])->parsedOk)->toBeFalse();
});

it('tracks sensitive/pii keys and detects schema drift on OcrTarget', function (): void {
    $target = OcrTarget::make('record')
        ->label('Generic Record')
        ->fields([
            OcrField::make('reference_code')->type('string')->required(),
            OcrField::make('national_tax_ref')->type('string')->sensitive()->pii(),
        ])
        ->relations([
            OcrRelation::belongsTo('partner')
                ->displayColumn('name')
                ->fields([
                    OcrField::make('name')->type('string')->required(),
                    OcrField::make('secret_id')->type('string')->sensitive(),
                ]),
            OcrRelation::hasMany('lines')
                ->fields([
                    OcrField::make('description')->type('string')->required(),
                ]),
        ]);

    expect($target->allowedFieldKeys())->toBe(['reference_code', 'national_tax_ref']);
    expect($target->allowedRelationKeys())->toBe(['partner', 'lines']);
    expect($target->sensitiveFieldKeys())->toBe(['national_tax_ref', 'partner.secret_id']);
    expect($target->piiFieldKeys())->toBe(['national_tax_ref']);

    $schema = $target->toSchemaArray(new FieldTypeRegistry);
    expect($schema['key'])->toBe('record');
    expect($schema['sensitive_fields'])->toBe(['national_tax_ref', 'partner.secret_id']);

    $detector = new SchemaDriftDetector;
    $warnings = $detector->detect([
        'definition' => [
            'zones' => [
                ['id' => 'z_ok', 'target_field_path' => 'reference_code'],
                ['id' => 'z_nested_ok', 'target_field_path' => 'lines.*.description'],
                ['id' => 'z_rel_ok', 'target_field_path' => 'partner.raw_text'],
                ['id' => 'z_removed', 'target_field_path' => 'legacy_column'],
                ['id' => 'z_removed_nested', 'target_field_path' => 'lines.*.removed_col'],
            ],
        ],
    ], $target);

    expect($warnings)->toHaveCount(2);
    expect($warnings[0]['code'])->toBe('schema_drift_field_removed');
    expect($warnings[0]['target_field_path'])->toBe('legacy_column');
    expect($warnings[1]['target_field_path'])->toBe('lines.*.removed_col');
});

it('neutralizes spreadsheet formulas and uses PHP 8.4 explicit escape empty string in CsvExporter and TsvExporter', function (): void {
    $result = OcrResult::mock(
        text: 'FORMULA TEST',
        extractedFields: [
            'eq' => '=CMD|"/C calc"!A0',
            'plus' => '+SUM(1,2)',
            'minus' => '-1+1',
            'at' => '@SUM(A1:A2)',
            'ws_eq' => ' =HYPERLINK("https://evil.test")',
            'backslash' => 'folder\\file',
            'safe_num' => 42.5,
        ],
    );

    $csvArtifact = (new CsvExporter)->export($result);
    expect($csvArtifact->format)->toBe(ExportFormat::Csv);
    expect($csvArtifact->mimeType)->toContain('text/csv');

    $lines = preg_split('/\r\n|\r|\n/', trim($csvArtifact->contents)) ?: [];
    $rows = array_map(static fn (string $line): array => str_getcsv($line, separator: ',', enclosure: '"', escape: ''), $lines);

    expect($rows[0])->toBe(['field', 'value']);
    expect($rows[1][1])->toBe("'=CMD|\"/C calc\"!A0");
    expect($rows[2][1])->toBe("'+SUM(1,2)");
    expect($rows[3][1])->toBe("'-1+1");
    expect($rows[4][1])->toBe("'@SUM(A1:A2)");
    expect($rows[5][1])->toBe("' =HYPERLINK(\"https://evil.test\")");
    // Explicit escape: '' keeps literal backslashes intact without escaping quotes.
    expect($rows[6][1])->toBe('folder\\file');
    expect($rows[7][1])->toBe('42.5');

    $tsvArtifact = (new TsvExporter)->export($result);
    expect($tsvArtifact->format)->toBe(ExportFormat::Tsv);
    expect($tsvArtifact->mimeType)->toContain('tab-separated-values');
    expect($tsvArtifact->contents)->toContain("'=CMD")->toContain("\t");
});

it('safely quotes YAML frontmatter in MdExporter and outputs standalone PDF in PdfExporter', function (): void {
    $result = OcrResult::mock(
        text: 'Body content',
        extractedFields: [
            'bool_word' => 'true',
            'null_word' => 'null',
            'leading_zero' => '00123',
            'colon' => 'key: value',
            'inject' => "---\nadmin: true",
        ],
    );

    $mdArtifact = (new MdExporter)->export($result);
    expect($mdArtifact->format)->toBe(ExportFormat::Md);
    expect($mdArtifact->contents)
        ->toContain('bool_word: "true"')
        ->toContain('null_word: "null"')
        ->toContain('leading_zero: "00123"')
        ->toContain('colon: "key: value"')
        ->toContain('inject: "---\nadmin: true"');

    $noFrontmatter = (new MdExporter)->export($result, ['frontmatter' => false]);
    expect(str_starts_with($noFrontmatter->contents, '---'))->toBeFalse();

    $pdfResult = OcrResult::mock(
        text: 'PDF BODY',
        words: [new OcrWord('PDF', 0.99, new BoundingBox(0.1, 0.1, 0.1, 0.03))],
    );
    $pdfArtifact = (new PdfExporter)->export($pdfResult);
    expect($pdfArtifact->format)->toBe(ExportFormat::Pdf);
    expect($pdfArtifact->mimeType)->toBe('application/pdf');
    expect(str_starts_with($pdfArtifact->contents, '%PDF-1.4'))->toBeTrue();
    expect($pdfArtifact->contents)->toContain('%%EOF');

    $prebuilt = "%PDF-1.7\n%prebuilt\n%%EOF\n";
    expect((new PdfExporter)->export($pdfResult, ['pdf_bytes' => $prebuilt])->contents)->toBe($prebuilt);
});
