<?php

declare(strict_types=1);

use App\Http\Middleware\DemoRuntimeSettingsMiddleware;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia;

it('runs DemoSeeder idempotently on SQLite memory', function (): void {
    $this->seed(DemoSeeder::class);

    $assertSeededCounts = static function (): void {
        expect(DB::table('users')->count())->toBe(2);
        expect(DB::table('vendors')->count())->toBe(3);
        expect(DB::table('tags')->count())->toBe(5);
        expect(DB::table('invoices')->count())->toBe(2);
        expect(DB::table('invoice_items')->count())->toBe(6);
        expect(DB::table('addresses')->count())->toBe(2);
        expect(DB::table('invoice_tag')->count())->toBe(5);
    };

    $assertSeededCounts();

    $this->seed(DemoSeeder::class);

    $assertSeededCounts();
});

it('redirects root path to /quick-scan', function (): void {
    $this->seed(DemoSeeder::class);

    $this->get('/')->assertRedirect('/quick-scan');
});

it('renders all 7 workspace routes with expected Inertia components and default demo props', function (string $uri, string $component): void {
    $this->seed(DemoSeeder::class);

    $this->get($uri)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component($component)
            ->where('auth.user.email', 'demo@anagnosis.test')
            ->where('demoState.sampleCount', 13)
            ->where('demoState.aiProvider', null)
            ->where('demoState.sandboxMode', true)
            ->where('demoState.ocrDriver', 'fixture')
            ->where('capabilities.aiEnabled', false)
        );
})->with([
    'quick-scan' => ['/quick-scan', 'QuickScan'],
    'vault' => ['/vault', 'Vault'],
    'importer' => ['/importer', 'Importer'],
    'records' => ['/records', 'Records'],
    'batch' => ['/batch', 'Batch'],
    'playground' => ['/playground', 'Playground'],
    'audit-logs' => ['/audit-logs', 'AuditLogs'],
]);

it('allows switching ocr_driver to browser_wasm and ai_provider to fake without leaking global config', function (): void {
    $this->seed(DemoSeeder::class);

    $originalDriver = config('ocr.default');
    $originalAiDefault = config('ocr.ai.default');

    $this->post('/demo/settings', [
        'ocr_driver' => 'browser_wasm',
        'ai_provider' => 'fake',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionHas(DemoRuntimeSettingsMiddleware::SESSION_OCR_DRIVER, 'browser_wasm')
        ->assertSessionHas(DemoRuntimeSettingsMiddleware::SESSION_AI_PROVIDER, 'fake');

    expect(config('ocr.default'))->toBe($originalDriver);
    expect(config('ocr.ai.default'))->toBe($originalAiDefault);

    $this->get('/quick-scan')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('QuickScan')
            ->where('demoState.ocrDriver', 'browser_wasm')
            ->where('demoState.aiProvider', 'fake')
            ->where('capabilities.aiEnabled', true)
        );

    expect(config('ocr.default'))->toBe($originalDriver);
    expect(config('ocr.ai.default'))->toBe($originalAiDefault);
});

it('rejects external ai providers with HTTP 422 when demo.sandbox_mode is true', function (string $provider): void {
    $this->seed(DemoSeeder::class);

    expect(config('demo.sandbox_mode'))->toBeTrue();

    $this->postJson('/demo/settings', [
        'ai_provider' => $provider,
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['ai_provider'])
        ->assertSessionMissing(DemoRuntimeSettingsMiddleware::SESSION_AI_PROVIDER);
})->with([
    'openai' => ['openai'],
    'anthropic' => ['anthropic'],
    'gemini' => ['gemini'],
    'ollama' => ['ollama'],
]);

it('resets session overrides back to defaults via POST /demo/reset', function (): void {
    $this->seed(DemoSeeder::class);

    $this->post('/demo/settings', [
        'ocr_driver' => 'browser_wasm',
        'ai_provider' => 'fake',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $this->post('/demo/reset')
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionMissing(DemoRuntimeSettingsMiddleware::SESSION_OCR_DRIVER)
        ->assertSessionMissing(DemoRuntimeSettingsMiddleware::SESSION_AI_PROVIDER);

    $this->get('/quick-scan')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('QuickScan')
            ->where('demoState.ocrDriver', 'fixture')
            ->where('demoState.aiProvider', null)
            ->where('capabilities.aiEnabled', false)
        );
});

it('generates all 13 valid synthetic sample files via demo:generate-samples', function (): void {
    $originalStoragePath = app()->storagePath();
    $tempStoragePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anagnosis-demo-samples-'.bin2hex(random_bytes(8));

    app()->useStoragePath($tempStoragePath);

    try {
        $this->artisan('demo:generate-samples')
            ->expectsOutputToContain('generated: 13, skipped: 0')
            ->assertSuccessful();

        $samplesDir = $tempStoragePath.DIRECTORY_SEPARATOR.'samples';
        $configuredSamples = config('demo.samples');

        expect($configuredSamples)->toBeArray()->toHaveCount(13);

        $expectedFilenames = array_map(
            static fn (array $sample): string => (string) $sample['filename'],
            $configuredSamples
        );

        $actualFilenames = array_values(array_map(
            static fn (SplFileInfo $file): string => $file->getFilename(),
            File::files($samplesDir)
        ));

        sort($expectedFilenames);
        sort($actualFilenames);

        expect($actualFilenames)->toBe($expectedFilenames);

        foreach ($expectedFilenames as $filename) {
            $path = $samplesDir.DIRECTORY_SEPARATOR.$filename;
            $bytes = file_get_contents($path);

            expect($bytes)->toBeString()->not->toBe('');

            if (str_ends_with($filename, '.png')) {
                expect(str_starts_with((string) $bytes, "\x89PNG\r\n\x1a\n"))->toBeTrue();
                $imageInfo = getimagesize($path);
                expect($imageInfo)->toBeArray();
                expect($imageInfo[0])->toBeGreaterThan(0);
                expect($imageInfo[1])->toBeGreaterThan(0);
            } elseif (str_ends_with($filename, '.jpg')) {
                expect(str_starts_with((string) $bytes, "\xFF\xD8\xFF"))->toBeTrue();
                $imageInfo = getimagesize($path);
                expect($imageInfo)->toBeArray();
                expect($imageInfo[0])->toBeGreaterThan(0);
                expect($imageInfo[1])->toBeGreaterThan(0);
            } elseif (str_ends_with($filename, '.pdf')) {
                expect(str_starts_with((string) $bytes, '%PDF-1.4'))->toBeTrue();
                expect(str_contains((string) $bytes, '%%EOF'))->toBeTrue();
            } else {
                $this->fail("Unexpected sample file extension: {$filename}");
            }
        }

        // Running again without --force must skip all existing files.
        $this->artisan('demo:generate-samples')
            ->expectsOutputToContain('generated: 0, skipped: 13')
            ->assertSuccessful();

        // Running with --force must regenerate all 13 files.
        $this->artisan('demo:generate-samples', ['--force' => true])
            ->expectsOutputToContain('generated: 13, skipped: 0')
            ->assertSuccessful();
    } finally {
        app()->useStoragePath($originalStoragePath);
        File::deleteDirectory($tempStoragePath);
    }
});
