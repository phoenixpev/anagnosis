<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Data\OcrLine;
use Phoenixpev\Anagnosis\Data\OcrPageResult;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Data\OcrWord;
use Phoenixpev\Anagnosis\Enums\PageSourceType;
use Phoenixpev\Anagnosis\Templates\JsonFileTemplateStore;
use Phoenixpev\Anagnosis\Templates\PiiAnchorGuard;
use Phoenixpev\Anagnosis\Templates\ShiftAligner;
use Phoenixpev\Anagnosis\Templates\TemplateExtractor;
use Phoenixpev\Anagnosis\Templates\TemplateMatcher;
use Phoenixpev\Anagnosis\Templates\TemplatePackValidator;
use Phoenixpev\Anagnosis\Templates\TransformPipeline;

function makeTemplateSampleResult(float $dx = 0.0, float $dy = 0.0, bool $includeNegative = false): OcrResult
{
    $rows = [
        [
            ['ACME CORP', 0.10, 0.06, 0.10],
            ['STATEMENT', 0.22, 0.06, 0.16],
        ],
        [
            ['Reference:', 0.10, 0.16, 0.14],
            ['REF-2026-99', 0.26, 0.16, 0.18],
        ],
        [
            ['Code:', 0.10, 0.24, 0.09],
            ['ab-1234', 0.21, 0.24, 0.12],
        ],
        [
            ['SECRET', 0.10, 0.34, 0.12],
            ['TOKEN99', 0.24, 0.34, 0.12],
        ],
        [
            ['Desc', 0.10, 0.44, 0.10],
            ['Amount', 0.65, 0.44, 0.14],
        ],
        [
            ['Widget', 0.10, 0.49, 0.14],
            ['120.00', 0.65, 0.49, 0.12],
        ],
        [
            ['TOTAL:', 0.10, 0.55, 0.12],
            ['120.00', 0.65, 0.55, 0.12],
        ],
    ];

    if ($includeNegative) {
        $rows[] = [['CANCELLED', 0.60, 0.06, 0.18]];
    }

    $words = [];
    $lines = [];
    foreach ($rows as $row) {
        $rowWords = [];
        foreach ($row as [$text, $x, $y, $w]) {
            $word = new OcrWord(
                text: $text,
                confidence: 0.98,
                bbox: (new BoundingBox($x + $dx, $y + $dy, $w, 0.03))->clamp(),
            );
            $rowWords[] = $word;
            $words[] = $word;
        }
        $lineBox = $rowWords[0]->bbox;
        for ($i = 1, $count = count($rowWords); $i < $count; $i++) {
            $lineBox = $lineBox->union($rowWords[$i]->bbox);
        }
        $lines[] = new OcrLine(
            text: implode(' ', array_map(static fn (OcrWord $w): string => $w->text, $rowWords)),
            confidence: 0.98,
            bbox: $lineBox,
            words: $rowWords,
        );
    }

    $page = new OcrPageResult(
        pageNumber: 1,
        widthPx: 1000,
        heightPx: 1414,
        sourceType: PageSourceType::OcrImage,
        averageConfidence: 0.98,
        lines: $lines,
        words: $words,
    );

    return new OcrResult(
        id: 'tpl-scan-1',
        text: $page->text(),
        averageConfidence: 0.98,
        pages: [$page],
    );
}

function makeSampleTemplate(): OcrTemplateData
{
    return new OcrTemplateData(
        id: 'tpl-acme-1',
        slug: 'acme-statement',
        name: 'Acme Statement',
        targetKey: 'record',
        definition: [
            'page_aspect_ratio' => 0.707,
            'expected_page_count' => 1,
            'margin_mask' => ['top_pct' => 0.02, 'bottom_pct' => 0.02, 'left_pct' => 0.0, 'right_pct' => 0.0],
            'zones' => [
                [
                    'id' => 'z_anchor_header',
                    'type' => 'anchor',
                    'label' => 'Header',
                    'page_target' => 1,
                    'bbox' => ['x' => 0.10, 'y' => 0.06, 'w' => 0.28, 'h' => 0.03],
                    'text' => 'ACME CORP STATEMENT',
                    'weight' => 2.0,
                    'required' => true,
                    'fuzzy_tolerance' => 0.80,
                ],
                [
                    'id' => 'z_anchor_ref',
                    'type' => 'anchor',
                    'label' => 'Ref Label',
                    'page_target' => 1,
                    'bbox' => ['x' => 0.10, 'y' => 0.16, 'w' => 0.14, 'h' => 0.03],
                    'text' => 'Reference:',
                    'weight' => 1.0,
                    'required' => true,
                    'fuzzy_tolerance' => 0.80,
                ],
                [
                    'id' => 'z_neg_cancelled',
                    'type' => 'negative_anchor',
                    'label' => 'Cancelled Veto',
                    'page_target' => 1,
                    'bbox' => ['x' => 0.60, 'y' => 0.06, 'w' => 0.18, 'h' => 0.03],
                    'text' => 'CANCELLED',
                    'weight' => 1.0,
                    'required' => false,
                    'fuzzy_tolerance' => 0.85,
                ],
                [
                    'id' => 'z_redact_secret',
                    'type' => 'redaction',
                    'label' => 'Redact Secret',
                    'page_target' => 1,
                    'bbox' => ['x' => 0.09, 'y' => 0.33, 'w' => 0.30, 'h' => 0.05],
                ],
                [
                    'id' => 'z_field_reference',
                    'type' => 'field',
                    'key' => 'reference_code',
                    'label' => 'Reference Code',
                    'page_target' => 1,
                    'strategy' => 'anchor_relative',
                    'anchor_text' => 'Reference:',
                    'direction' => 'right_of',
                    'bbox' => ['x' => 0.25, 'y' => 0.15, 'w' => 0.22, 'h' => 0.05],
                    'target_field_path' => 'reference_code',
                    'transforms' => [['type' => 'trim'], ['type' => 'uppercase']],
                ],
                [
                    'id' => 'z_field_regex',
                    'type' => 'field',
                    'key' => 'code_digits',
                    'label' => 'Code Digits',
                    'page_target' => 1,
                    'strategy' => 'regex',
                    'pattern' => '/ab-(\d+)/i',
                    'bbox' => ['x' => 0.20, 'y' => 0.23, 'w' => 0.18, 'h' => 0.05],
                    'target_field_path' => 'obsolete_removed_field',
                ],
                [
                    'id' => 'z_table_items',
                    'type' => 'repeating_group',
                    'key' => 'lines',
                    'label' => 'Lines',
                    'page_target' => 1,
                    'strategy' => 'table',
                    'bbox' => ['x' => 0.08, 'y' => 0.43, 'w' => 0.78, 'h' => 0.20],
                    'skip_header_rows' => 1,
                    'stop_pattern' => '^TOTAL:',
                    'columns' => [
                        ['key' => 'label', 'x' => 0.09, 'w' => 0.25],
                        ['key' => 'amount', 'x' => 0.63, 'w' => 0.16],
                    ],
                ],
            ],
        ],
    );
}

it('computes translation and scale shift vectors with ShiftAligner', function (): void {
    $aligner = new ShiftAligner;

    expect($aligner->compute([])->toArray())->toBe(['dx' => 0.0, 'dy' => 0.0, 'sx' => 1.0, 'sy' => 1.0]);

    $single = $aligner->compute([
        [
            'template' => new BoundingBox(0.10, 0.10, 0.20, 0.04),
            'matched' => new BoundingBox(0.14, 0.13, 0.20, 0.04),
        ],
    ]);
    expect($single->dx)->toEqualWithDelta(0.04, 0.0001);
    expect($single->dy)->toEqualWithDelta(0.03, 0.0001);
    expect($single->sx)->toBe(1.0);
    expect($single->sy)->toBe(1.0);

    $shifted = $aligner->alignBox((new BoundingBox(0.95, 0.95, 0.10, 0.10))->clamp(), $single);
    expect($shifted->isNormalized())->toBeTrue();
});

it('scores TemplateMatcher auto_applied (>=0.85), suggested (0.60..0.85), and negative_anchor veto', function (): void {
    $matcher = new TemplateMatcher;
    $template = makeSampleTemplate();

    // Exact match -> auto_applied (>= 0.85).
    $autoMatch = $matcher->match(makeTemplateSampleResult(), [$template]);
    expect($autoMatch->decision)->toBe('auto_applied');
    expect($autoMatch->appliedTemplateId)->toBe('tpl-acme-1');
    expect($autoMatch->score)->toBeGreaterThanOrEqual(0.85);

    // Negative anchor present -> instant veto (score 0.0, decision none).
    $vetoed = $matcher->match(makeTemplateSampleResult(includeNegative: true), [$template]);
    expect($vetoed->decision)->toBe('none');
    expect($vetoed->score)->toBe(0.0);
    expect($vetoed->candidates[0]->negativeAnchorTriggered)->toBeTrue();

    // Partial match (missing optional anchor, still >= 0.60) -> suggested.
    $partialTemplate = new OcrTemplateData(
        id: 'tpl-partial',
        slug: 'partial',
        name: 'Partial Template',
        definition: [
            'page_aspect_ratio' => 0.707,
            'expected_page_count' => 1,
            'zones' => [
                [
                    'id' => 'a1',
                    'type' => 'anchor',
                    'bbox' => ['x' => 0.10, 'y' => 0.06, 'w' => 0.28, 'h' => 0.03],
                    'text' => 'ACME CORP STATEMENT',
                    'weight' => 1.0,
                    'required' => false,
                ],
                [
                    'id' => 'a2',
                    'type' => 'anchor',
                    'bbox' => ['x' => 0.10, 'y' => 0.70, 'w' => 0.28, 'h' => 0.03],
                    'text' => 'NONEXISTENT SECTION XYZ',
                    'weight' => 1.0,
                    'required' => false,
                ],
            ],
        ],
    );

    $suggested = $matcher->match(makeTemplateSampleResult(), [$partialTemplate]);
    expect($suggested->decision)->toBe('suggested');
    expect($suggested->appliedTemplateId)->toBeNull();
    expect($suggested->score)->toBeGreaterThanOrEqual(0.60)->toBeLessThan(0.85);
});

it('extracts shift-aligned fields, tables, redactions, and emits schema_drift_field_removed warnings', function (): void {
    $extractor = new TemplateExtractor;
    $template = makeSampleTemplate();
    $shiftedResult = makeTemplateSampleResult(dx: 0.03, dy: 0.02);

    $output = $extractor->extract(
        result: $shiftedResult,
        template: $template,
        knownTargetFieldPaths: ['reference_code'],
    );

    expect($output['shift']['dx'])->toEqualWithDelta(0.03, 0.005);
    expect($output['shift']['dy'])->toEqualWithDelta(0.02, 0.005);
    expect($output['fields']['reference_code'])->toBe('REF-2026-99');
    expect($output['fields']['code_digits'])->toBe('1234');
    expect($output['fields']['lines'])->toBe([
        ['label' => 'Widget', 'amount' => '120.00'],
    ]);
    expect($output['redaction_zones'])->toHaveCount(1);
    expect($output['warnings'])->not->toBeEmpty();

    $driftCodes = array_map(static fn ($w): string => $w->code, $output['warnings']);
    expect($driftCodes)->toContain('schema_drift_field_removed');
});

it('executes all 11 TransformPipeline transforms and rejects unknown types', function (): void {
    $pipeline = new TransformPipeline;

    expect($pipeline->applyOne('  hello  ', ['type' => 'trim']))->toBe('hello');
    expect($pipeline->applyOne('hello', ['type' => 'uppercase']))->toBe('HELLO');
    expect($pipeline->applyOne('HELLO', ['type' => 'lowercase']))->toBe('hello');
    expect($pipeline->applyOne(" a \t b\nc ", ['type' => 'strip_whitespace']))->toBe('abc');
    expect($pipeline->applyOne('REF-12-34/5', ['type' => 'digits_only']))->toBe('12345');
    expect($pipeline->applyOne("a   b\t\tc", ['type' => 'collapse_spaces']))->toBe('a b c');
    expect($pipeline->applyOne('foo-bar', ['type' => 'replace', 'search' => '-', 'replace' => '_']))->toBe('foo_bar');
    expect($pipeline->applyOne('ID: 98765', ['type' => 'regex_extract', 'pattern' => '/ID:\s*(\d+)/']))->toBe('98765');
    expect($pipeline->applyOne('$120.00', ['type' => 'strip_prefix', 'prefix' => '$']))->toBe('120.00');
    expect($pipeline->applyOne('120.00 USD', ['type' => 'strip_suffix', 'suffix' => ' USD']))->toBe('120.00');
    expect($pipeline->applyOne('alpha|beta|gamma', ['type' => 'split_take', 'delimiter' => '|', 'index' => -1]))->toBe('gamma');

    expect($pipeline->apply('  $ref-42  ', [
        ['type' => 'trim'],
        ['type' => 'strip_prefix', 'prefix' => '$'],
        ['type' => 'uppercase'],
    ]))->toBe('REF-42');

    expect(static fn (): string => $pipeline->applyOne('x', ['type' => 'eval']))
        ->toThrow(InvalidArgumentException::class);
    expect(static fn (): ?array => TransformPipeline::safeMatch('(a+)+$', 'aaaa'))
        ->toThrow(InvalidArgumentException::class);
});

it('detects PII in template anchors with masked warnings via PiiAnchorGuard', function (): void {
    $guard = new PiiAnchorGuard;

    $cleanTemplate = makeSampleTemplate();
    expect($guard->inspectTemplate($cleanTemplate))->toBe([]);

    $piiTemplate = new OcrTemplateData(
        id: 'tpl-pii',
        slug: 'pii-template',
        name: 'PII Anchor Template',
        definition: [
            'zones' => [
                [
                    'id' => 'z_bad_anchor',
                    'type' => 'anchor',
                    'bbox' => ['x' => 0.1, 'y' => 0.1, 'w' => 0.4, 'h' => 0.03],
                    'text' => 'Contact alice.smith@example.test',
                ],
            ],
        ],
    );

    $warnings = $guard->warnings($piiTemplate);
    expect($warnings)->toHaveCount(1);
    expect($warnings[0]->code)->toBe('pii_detected_in_anchor');
    expect($warnings[0]->message)->not->toContain('alice.smith@example.test');
});

it('rejects ReDoS regexes, base64 payloads, executable keys, and path traversal in TemplatePackValidator', function (): void {
    $validator = new TemplatePackValidator;

    $validPack = [
        'format' => TemplatePackValidator::FORMAT_IDENTIFIER,
        'schema_version' => 1,
        'exported_at' => '2026-12-24T00:00:00Z',
        'templates' => [makeSampleTemplate()->toPackTemplateArray()],
    ];
    expect($validator->validatePack($validPack))->toBe([]);

    // ReDoS / unsafe regex checks.
    expect(TemplatePackValidator::isSafeRegex('(a+)+$'))->toBeFalse();
    expect(TemplatePackValidator::isSafeRegex('(a|aa)+$'))->toBeFalse();
    expect(TemplatePackValidator::isSafeRegex('(foo)\1'))->toBeFalse();
    expect(TemplatePackValidator::isSafeRegex(str_repeat('a', 257)))->toBeFalse();
    expect(TemplatePackValidator::isSafeRegex('/^REF-\d+$/i'))->toBeTrue();

    // Base64 / image / executable code rejection.
    $badPack = $validPack;
    $badPack['templates'][0]['slug'] = '../escape';
    $badPack['templates'][0]['filename_pattern'] = '../secret.pdf';
    $badPack['templates'][0]['image_base64'] = 'data:image/png;base64,iVBORw0KGgo=';
    $badPack['templates'][0]['script'] = 'alert(1)';
    $badPack['templates'][0]['definition']['zones'][0]['bbox'] = ['x' => 0.9, 'y' => 0.1, 'w' => 0.5, 'h' => 0.1];

    $errors = $validator->validatePack($badPack);
    expect($errors)->not->toBeEmpty();
    expect(implode(' ', $errors))
        ->toContain('slug')
        ->toContain('filename_pattern')
        ->toContain('image_base64')
        ->toContain('script')
        ->toContain('normalized');
});

it('writes atomically and isolates tenants in JsonFileTemplateStore', function (): void {
    $baseDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anagnosis-tpl-store-'.bin2hex(random_bytes(8));
    mkdir($baseDir, 0700, true);

    try {
        $store = new JsonFileTemplateStore($baseDir);

        $tenantA = new class extends Model
        {
            public $incrementing = false;

            protected $keyType = 'string';

            public function getMorphClass(): string
            {
                return 'tenant';
            }

            public function getKey(): string
            {
                return 'alpha';
            }
        };

        $tenantB = new class extends Model
        {
            public $incrementing = false;

            protected $keyType = 'string';

            public function getMorphClass(): string
            {
                return 'tenant';
            }

            public function getKey(): string
            {
                return 'beta';
            }
        };

        $template = makeSampleTemplate();

        $savedV1 = $store->save($template, $tenantA);
        $savedV2 = $store->save($savedV1, $tenantA);
        expect($savedV2->version)->toBe($savedV1->version + 1);

        // Tenant A sees its own template; Tenant B must not.
        expect($store->find('acme-statement', $tenantA))->not->toBeNull();
        expect($store->find('acme-statement', $tenantB))->toBeNull();
        expect($store->activeFor($tenantA))->toHaveCount(1);
        expect($store->activeFor($tenantB))->toHaveCount(0);

        // Tenant B deleting the same slug must not delete Tenant A's file.
        $store->delete('acme-statement', $tenantB);
        expect($store->find('acme-statement', $tenantA))->not->toBeNull();

        // Confirm no stray .tmp files remain after atomic rename.
        $tmpFiles = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($baseDir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.tmp')) {
                $tmpFiles[] = $file->getFilename();
            }
        }
        expect($tmpFiles)->toBe([]);

        // Traversal slug must be rejected.
        $badTemplate = new OcrTemplateData(id: null, slug: '../evil', name: 'Bad');
        expect(static fn (): OcrTemplateData => $store->save($badTemplate, $tenantA))
            ->toThrow(InvalidArgumentException::class);

        // Deleting by UUID (which also satisfies isValidSlug()) must remove the underlying {slug}.json file.
        $globalSaved = $store->save(new OcrTemplateData(
            id: null,
            slug: 'uuid-delete-global',
            name: 'UUID Delete Global',
            definition: ['zones' => []],
        ), null);
        $globalFile = $baseDir.DIRECTORY_SEPARATOR.'global'.DIRECTORY_SEPARATOR.'uuid-delete-global.json';
        expect($globalSaved->id)->toBeString()->not->toBe('');
        expect(TemplatePackValidator::isValidSlug((string) $globalSaved->id))->toBeTrue();
        expect($globalFile)->toBeFile();

        $store->delete((string) $globalSaved->id, null);
        expect($globalFile)->not->toBeFile();
        expect($store->find('uuid-delete-global', null))->toBeNull();

        $tenantSaved = $store->save(new OcrTemplateData(
            id: null,
            slug: 'uuid-delete-tenant',
            name: 'UUID Delete Tenant',
            definition: ['zones' => []],
        ), $tenantA);
        $tenantHash = hash('sha256', 'tenant:alpha');
        $tenantFile = $baseDir.DIRECTORY_SEPARATOR.'owners'.DIRECTORY_SEPARATOR.$tenantHash.DIRECTORY_SEPARATOR.'uuid-delete-tenant.json';
        expect($tenantSaved->id)->toBeString()->not->toBe('');
        expect($tenantFile)->toBeFile();

        // Cross-tenant UUID delete must not remove Tenant A's file.
        $store->delete((string) $tenantSaved->id, $tenantB);
        expect($tenantFile)->toBeFile();

        // Owning tenant UUID delete removes the underlying {slug}.json file.
        $store->delete((string) $tenantSaved->id, $tenantA);
        expect($tenantFile)->not->toBeFile();
        expect($store->find('uuid-delete-tenant', $tenantA))->toBeNull();
    } finally {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($baseDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($baseDir);
    }
});
