<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Phoenixpev\Anagnosis\Contracts\TemplateStore;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Data\OcrOptions;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\OcrManager;
use Phoenixpev\Anagnosis\Templates\TemplateMatcher;

class DemoPlaygroundController extends Controller
{
    public function index(Request $request, TemplateStore $templateStore): Response
    {
        $templates = $this->loadActiveTemplateModels($request, $templateStore)
            ->map(static fn (OcrTemplateData $template): array => $template->toArray())
            ->values()
            ->all();

        return Inertia::render('Playground', [
            'templates' => $templates,
            'samples' => $this->resolveSamples(),
        ]);
    }

    public function debugMatch(
        Request $request,
        OcrManager $ocrManager,
        TemplateStore $templateStore,
        TemplateMatcher $templateMatcher,
    ): JsonResponse {
        /** @var array{sample_id: string, template_ids?: list<string>|null} $validated */
        $validated = $request->validate([
            'sample_id' => ['required', 'string', 'max:120'],
            'template_ids' => ['sometimes', 'nullable', 'array', 'max:50'],
            'template_ids.*' => ['string', 'max:128'],
        ]);

        $sample = $this->findAllowedSample($validated['sample_id']);
        if ($sample === null) {
            return response()->json([
                'code' => 'sample_not_found',
                'message' => 'Sample not found.',
            ], 404);
        }

        $resolvedPath = $this->resolveSampleFilePath($sample['filename']);
        $pending = $ocrManager->driver('fixture')->withFixtureKey($sample['id']);

        try {
            if ($resolvedPath !== null) {
                $ocrResult = $pending->scan(OcrDocumentInput::fromPath(
                    path: $resolvedPath,
                    originalFilename: $sample['filename'],
                    mimeType: $sample['mimeType'],
                ));
                $documentImagePath = str_starts_with($sample['mimeType'], 'image/') ? $resolvedPath : null;
            } else {
                // FixtureDriver resolves committed fixture JSON by fixtureKey even before raster samples are generated.
                $ocrResult = $pending->driver()->scan(
                    new OcrDocumentInput(
                        path: '',
                        originalFilename: $sample['filename'],
                        mimeType: $sample['mimeType'],
                        fileHash: '',
                    ),
                    new OcrOptions(fixtureKey: $sample['id']),
                );
                $documentImagePath = null;
            }
        } catch (OcrException $e) {
            if ($e->httpStatus >= 500) {
                report($e);
            }

            return response()->json($e->toArray(), $e->httpStatus);
        }

        $templates = $this->loadActiveTemplateModels($request, $templateStore);

        $rawFilterIds = $validated['template_ids'] ?? null;
        if (is_array($rawFilterIds) && $rawFilterIds !== []) {
            $allowedIds = array_values(array_filter(
                $rawFilterIds,
                static fn (mixed $value): bool => is_string($value) && trim($value) !== '',
            ));
            $templates = $templates
                ->filter(static fn (OcrTemplateData $template): bool => (
                    ($template->id !== null && in_array($template->id, $allowedIds, true))
                    || in_array($template->slug, $allowedIds, true)
                ))
                ->values();
        }

        $templatesByKey = [];
        foreach ($templates as $template) {
            $key = $template->id !== null && $template->id !== '' ? $template->id : $template->slug;
            $templatesByKey[$key] = $template;
        }

        $matchResult = $templateMatcher->match(
            result: $ocrResult,
            templates: $templates,
            documentImagePath: $documentImagePath,
            dispatchEvents: false,
        );

        $autoApplyThreshold = $this->resolveThreshold('ocr.templates.auto_apply_threshold', 0.85);
        $suggestThreshold = $this->resolveThreshold('ocr.templates.suggest_threshold', 0.60);

        $candidates = [];
        foreach ($matchResult->candidates as $candidate) {
            $template = $templatesByKey[$candidate->templateId] ?? null;
            $shift = $template !== null
                ? $templateMatcher->shiftForTemplate($ocrResult, $template)->toArray()
                : null;

            // TemplateMatcher caps score strictly below autoApplyThreshold when a required anchor fails.
            $candidateDecision = match (true) {
                $candidate->negativeAnchorTriggered => 'none',
                $candidate->score >= $autoApplyThreshold => 'auto_applied',
                $candidate->score >= $suggestThreshold => 'suggested',
                default => 'none',
            };

            $candidates[] = [
                ...$candidate->toArray(),
                'slug' => $template?->slug,
                'shift' => $shift,
                'decision' => $candidateDecision,
            ];
        }

        return response()->json([
            'sample_id' => $sample['id'],
            'sample_filename' => $sample['filename'],
            'sample_title' => $sample['title'],
            'decision' => $matchResult->decision,
            'applied_template_id' => $matchResult->appliedTemplateId,
            'applied_template_name' => $matchResult->appliedTemplateName,
            'score' => $matchResult->score,
            'shift' => $matchResult->shift?->toArray(),
            'auto_apply_threshold' => $autoApplyThreshold,
            'suggest_threshold' => $suggestThreshold,
            'candidate_count' => count($candidates),
            'candidates' => $candidates,
        ]);
    }

    /**
     * @return Collection<int, OcrTemplateData>
     */
    private function loadActiveTemplateModels(Request $request, TemplateStore $templateStore): Collection
    {
        $owner = $this->resolveOwner($request);

        try {
            return $templateStore->activeFor($owner)->values();
        } catch (\Throwable) {
            return new Collection;
        }
    }

    private function resolveOwner(Request $request): ?Model
    {
        $user = $request->user();
        if ($user === null) {
            return null;
        }

        $resolver = config('ocr.templates.owner_resolver');
        if ((bool) config('ocr.templates.multi_tenant', false) && is_callable($resolver)) {
            $resolved = $resolver($user);

            return $resolved instanceof Model ? $resolved : null;
        }

        return $user instanceof Model ? $user : null;
    }

    /**
     * @return list<array{id: string, filename: string, title: string, category: string, mimeType: string, description: string}>
     */
    private function resolveSamples(): array
    {
        $configured = config('demo.samples', []);
        if (! is_array($configured)) {
            return [];
        }

        $samples = [];
        foreach ($configured as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $id = is_string($entry['id'] ?? null) ? $entry['id'] : '';
            $filename = is_string($entry['filename'] ?? null) ? $entry['filename'] : '';
            if ($id === '' || $filename === '') {
                continue;
            }

            $samples[] = [
                'id' => $id,
                'filename' => $filename,
                'title' => is_string($entry['title'] ?? null) ? $entry['title'] : $id,
                'category' => is_string($entry['category'] ?? null) ? $entry['category'] : '',
                'mimeType' => is_string($entry['mimeType'] ?? null) && $entry['mimeType'] !== ''
                    ? $entry['mimeType']
                    : 'application/octet-stream',
                'description' => is_string($entry['description'] ?? null) ? $entry['description'] : '',
            ];
        }

        return $samples;
    }

    /**
     * @return array{id: string, filename: string, title: string, category: string, mimeType: string, description: string}|null
     */
    private function findAllowedSample(string $requested): ?array
    {
        foreach ($this->resolveSamples() as $sample) {
            if ($requested === $sample['id'] || $requested === $sample['filename']) {
                return $sample;
            }
        }

        return null;
    }

    private function resolveSampleFilePath(string $filename): ?string
    {
        $safeFilename = basename($filename);
        $baseDir = realpath(storage_path('samples'));
        if ($baseDir === false) {
            return null;
        }

        $resolvedPath = realpath($baseDir.DIRECTORY_SEPARATOR.$safeFilename);
        if ($resolvedPath === false || ! is_file($resolvedPath) || ! $this->isPathWithin($resolvedPath, $baseDir)) {
            return null;
        }

        return $resolvedPath;
    }

    private function isPathWithin(string $candidate, string $directory): bool
    {
        $normalizedCandidate = str_replace('\\', '/', $candidate);
        $normalizedDirectory = rtrim(str_replace('\\', '/', $directory), '/').'/';

        if (PHP_OS_FAMILY === 'Windows') {
            $normalizedCandidate = strtolower($normalizedCandidate);
            $normalizedDirectory = strtolower($normalizedDirectory);
        }

        return str_starts_with($normalizedCandidate, $normalizedDirectory);
    }

    private function resolveThreshold(string $configKey, float $default): float
    {
        $raw = config($configKey, $default);
        $value = is_int($raw) || is_float($raw) || is_numeric($raw) ? (float) $raw : $default;

        return max(0.0, min(1.0, $value));
    }
}
