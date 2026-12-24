<?php

declare(strict_types=1);

use App\Http\Middleware\DemoAutoAuthMiddleware;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Phoenixpev\Anagnosis\Models\OcrBatch;
use Phoenixpev\Anagnosis\Models\OcrDocument;
use Phoenixpev\Anagnosis\Models\OcrExtraction;
use Symfony\Component\HttpFoundation\Response;

it('renders /batch and seeds 1 OcrBatch, 3 OcrDocuments, and 3 OcrExtractions via JSON and redirect responses', function (): void {
    Storage::fake('local');
    $this->seed(DemoSeeder::class);

    $this->get('/batch')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('Batch')
            ->where('batches', [])
            ->where('extractions', [])
            ->where('targetKey', 'invoice')
        );

    $originalStoragePath = app()->storagePath();
    $tempStoragePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anagnosis-demo-batch-'.bin2hex(random_bytes(8));
    app()->useStoragePath($tempStoragePath);

    try {
        $this->artisan('demo:generate-samples')->assertSuccessful();

        // JSON response -> 201 Created with 1 batch + 3 documents + 3 extractions.
        $jsonResponse = $this->postJson('/demo/batches/seed-sample')
            ->assertCreated()
            ->assertJsonStructure([
                'batch_id',
                'batch' => ['id', 'status', 'total_files', 'processed_files', 'failed_files', 'target_key'],
                'extractions',
            ])
            ->assertJsonPath('batch.total_files', 3)
            ->assertJsonPath('batch.processed_files', 3)
            ->assertJsonCount(3, 'extractions');

        $batchId = (string) $jsonResponse->json('batch_id');
        expect(OcrBatch::query()->count())->toBe(1);
        expect(OcrDocument::query()->count())->toBe(3);
        expect(OcrExtraction::query()->count())->toBe(3);

        // /batch renders the seeded batch and 3 extractions.
        $this->get("/batch?batch={$batchId}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Batch')
                ->where('activeBatchId', $batchId)
                ->has('batches', 1)
                ->has('extractions', 3)
            );

        // Clear tables and verify non-JSON request returns 302 redirect creating 1 batch + 3 docs + 3 extractions.
        OcrExtraction::query()->delete();
        OcrDocument::query()->delete();
        OcrBatch::query()->delete();

        $redirectResponse = $this->post('/demo/batches/seed-sample')
            ->assertRedirect();

        expect((string) $redirectResponse->headers->get('Location'))->toContain('/batch?batch=');
        expect(OcrBatch::query()->count())->toBe(1);
        expect(OcrDocument::query()->count())->toBe(3);
        expect(OcrExtraction::query()->count())->toBe(3);
    } finally {
        app()->useStoragePath($originalStoragePath);
        File::deleteDirectory($tempStoragePath);
    }
});

it('renders /playground and returns decision, shift, and per-candidate score breakdown from debug-match', function (): void {
    $this->seed(DemoSeeder::class);

    $this->get('/playground')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('Playground')
            ->has('templates', 2)
            ->has('samples')
        );

    $response = $this->postJson('/demo/playground/debug-match', [
        'sample_id' => '10-acme-invoice-2-tilted',
    ])
        ->assertOk()
        ->assertJsonStructure([
            'sample_id',
            'decision',
            'applied_template_id',
            'applied_template_name',
            'score',
            'shift' => ['dx', 'dy', 'sx', 'sy'],
            'auto_apply_threshold',
            'suggest_threshold',
            'candidate_count',
            'candidates' => [
                '*' => [
                    'template_id',
                    'name',
                    'score',
                    'text_score',
                    'layout_score',
                    'visual_score',
                    'structure_score',
                    'matched_anchors',
                    'failed_anchors',
                    'negative_anchor_triggered',
                    'decision',
                ],
            ],
        ])
        ->assertJsonPath('sample_id', '10-acme-invoice-2-tilted')
        ->assertJsonPath('decision', 'auto_applied');

    expect((int) $response->json('candidate_count'))->toBeGreaterThanOrEqual(1);
    // Rotated cm matrix (1.6 deg around PDF origin + tx=16, ty=-12) shifts the rendered header left at y=768pt.
    $dx = (float) $response->json('shift.dx');
    $dy = (float) $response->json('shift.dy');
    $sx = (float) $response->json('shift.sx');
    $sy = (float) $response->json('shift.sy');

    expect(abs($dx))->toBeGreaterThan(0.001);
    expect(abs($dy))->toBeGreaterThan(0.001);
    expect($dx)->toBeLessThan(0.0)->toBeGreaterThan(-0.02);
    expect($dy)->toBeLessThan(0.0)->toBeGreaterThan(-0.02);
    expect($sx)->toBeGreaterThan(0.95)->toBeLessThan(1.05);
    expect($sy)->toBeGreaterThan(1.0)->toBeLessThan(1.2);

    // Unknown sample fails closed with 404.
    $this->postJson('/demo/playground/debug-match', [
        'sample_id' => 'non-existent-sample',
    ])
        ->assertNotFound()
        ->assertJsonPath('code', 'sample_not_found');
});

it('fails closed in DemoAutoAuthMiddleware outside local/testing when demo.auto_auth_enabled is false', function (): void {
    $this->seed(DemoSeeder::class);

    $originalEnv = app()['env'];
    $middleware = new DemoAutoAuthMiddleware;

    try {
        Auth::logout();
        app()['env'] = 'staging';
        config()->set('demo.auto_auth_enabled', false);

        $request = Request::create('/quick-scan', 'GET');
        $middleware->handle($request, static fn (Request $req): Response => new Response('ok', 200));
        expect(Auth::check())->toBeFalse();

        // Explicitly enabling auto_auth_enabled allows login in non-local/testing environments.
        config()->set('demo.auto_auth_enabled', true);
        $middleware->handle($request, static fn (Request $req): Response => new Response('ok', 200));
        expect(Auth::check())->toBeTrue();
        expect(Auth::user())->toBeInstanceOf(User::class);
        expect(Auth::user()?->email)->toBe('demo@anagnosis.test');
    } finally {
        Auth::logout();
        app()['env'] = $originalEnv;
    }
});
