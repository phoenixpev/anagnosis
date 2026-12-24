<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Phoenixpev\Anagnosis\Facades\Ocr;
use Phoenixpev\Anagnosis\Facades\OcrAi;
use Phoenixpev\Anagnosis\OcrServiceProvider;

it('boots OcrServiceProvider cleanly with zero database tables and zero AI egress', function (): void {
    expect(app()->getLoadedProviders())->toHaveKey(OcrServiceProvider::class);
    expect(Schema::getTableListing())->toBe([]);
    expect(config('ocr.default'))->toBe('fixture');
    expect(config('ocr.ai.default'))->toBeNull();
    expect(config('ocr.routes.enabled'))->toBeTrue();
    expect(config('ocr.routes.api_enabled'))->toBeFalse();
    expect(trans('anagnosis::ocr.title'))->toBe('Anagnosis OCR');
});

it('configures string morph_key_type and strict snake_case driver and provider keys', function (): void {
    $snakeCasePattern = '/^[a-z][a-z0-9]*(?:_[a-z0-9]+)*$/';

    expect(config('ocr.database.morph_key_type'))->toBe('string');

    $drivers = config('ocr.drivers');
    expect($drivers)->toBeArray()->not->toBeEmpty();

    foreach (array_keys($drivers) as $driverKey) {
        expect($driverKey)->toBeString()->toMatch($snakeCasePattern);
    }

    $providers = config('ocr.ai.providers');
    expect($providers)->toBeArray()->not->toBeEmpty();

    foreach ($providers as $providerKey => $providerConfig) {
        expect($providerKey)->toBeString()->toMatch($snakeCasePattern);
        expect($providerConfig)->toBeArray();
        expect($providerConfig['driver'] ?? null)->toBeString()->toMatch($snakeCasePattern);
        expect($providerConfig['data_locality'] ?? null)->toBeIn([
            'browser',
            'local_server',
            'self_hosted',
            'external',
        ]);
    }
});

it('resolves the Ocr and OcrAi facades cleanly', function (): void {
    $ocrRoot = Ocr::getFacadeRoot();
    $ocrAiRoot = OcrAi::getFacadeRoot();

    expect($ocrRoot)->toBeObject()->toBe(app('ocr'));
    expect($ocrAiRoot)->toBeObject()->toBe(app('ocr.ai'));
    expect($ocrRoot)->not->toBe($ocrAiRoot);
});

it('parses the default fixture JSON cleanly', function (): void {
    $fixturePath = dirname(__DIR__, 2).'/resources/ocr-fixtures/_default.json';

    expect($fixturePath)->toBeFile();

    $contents = file_get_contents($fixturePath);
    expect($contents)->toBeString();

    $decoded = json_decode((string) $contents, true, 512, JSON_THROW_ON_ERROR);

    expect($decoded)->toBeArray();
    expect($decoded['schema_version'] ?? null)->toBe(1);
    expect($decoded['driver'] ?? null)->toBe('fixture');
    expect($decoded['text'] ?? null)->toBeString()->not->toBe('');
    expect($decoded['confidence'] ?? null)->toBeFloat()->toBeGreaterThanOrEqual(0.0)->toBeLessThanOrEqual(1.0);
    expect($decoded['pages'] ?? null)->toBeArray()->not->toBeEmpty();
    expect($decoded['words'] ?? null)->toBeArray()->not->toBeEmpty();
    expect($decoded['lines'] ?? null)->toBeArray()->not->toBeEmpty();
    expect($decoded['blocks'] ?? null)->toBeArray()->not->toBeEmpty();
    expect($decoded['quality_report'] ?? null)->toBeArray();
    expect($decoded['warnings'] ?? null)->toBeArray();

    foreach ($decoded['words'] as $word) {
        expect($word)->toBeArray();

        foreach (['x', 'y', 'w', 'h'] as $coord) {
            expect($word[$coord] ?? null)->toBeFloat()->toBeGreaterThanOrEqual(0.0)->toBeLessThanOrEqual(1.0);
        }
    }
});

it('enforces repository hygiene and zero domain-leakage invariants', function (): void {
    $root = dirname(__DIR__, 2);

    expect(file_exists($root.'/.devcontainer'))->toBeFalse();
    expect(is_dir($root.'/.devcontainer'))->toBeFalse();

    $gitignorePath = $root.'/.gitignore';
    expect($gitignorePath)->toBeFile();

    $gitignore = file_get_contents($gitignorePath);
    expect($gitignore)->toBeString();
    expect(preg_match('/specs/i', (string) $gitignore))->toBe(0);

    $forbiddenPattern = '/\b(Invoice|InvoiceItem|Receipt|Vendor|Recipe|Address)\b/';
    $violations = [];

    foreach (['src', 'config', 'routes', 'resources', 'database', 'stubs'] as $directory) {
        $dirPath = $root.DIRECTORY_SEPARATOR.$directory;

        if (! is_dir($dirPath)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dirPath, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile()) {
                continue;
            }

            $content = file_get_contents($file->getPathname());

            if ($content === false) {
                continue;
            }

            if (preg_match($forbiddenPattern, $content, $matches) === 1) {
                $relativePath = ltrim(str_replace($root, '', $file->getPathname()), DIRECTORY_SEPARATOR);
                $violations[] = "{$relativePath} (matched: {$matches[0]})";
            }
        }
    }

    expect($violations)->toBe([]);
});
