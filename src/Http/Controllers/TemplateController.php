<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use Phoenixpev\Anagnosis\Actions\TemplateCrudActions;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Data\OcrWarning;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Requests\ImportTemplateRequest;
use Phoenixpev\Anagnosis\Http\Requests\StoreTemplateRequest;
use Phoenixpev\Anagnosis\Http\Requests\UpdateTemplateRequest;
use Phoenixpev\Anagnosis\Http\Resources\TemplateResource;

final class TemplateController extends Controller
{
    public function index(Request $request, TemplateCrudActions $actions): JsonResponse
    {
        $templates = $actions->list($request->user());

        return response()->json([
            'data' => $templates
                ->map(static fn (OcrTemplateData $template): array => $template->toArray())
                ->values()
                ->all(),
        ]);
    }

    public function store(StoreTemplateRequest $request, TemplateCrudActions $actions): JsonResponse
    {
        $validated = $request->validated();
        $sampleTexts = $this->normalizeStringMap($validated['sample_texts'] ?? null);

        try {
            $outcome = $actions->store($validated, $request->user(), $sampleTexts);
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return (new TemplateResource($outcome['template'], $outcome['warnings']))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, string $template, TemplateCrudActions $actions): JsonResponse
    {
        try {
            $data = $actions->show($template, $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return (new TemplateResource($data))->response();
    }

    public function update(
        UpdateTemplateRequest $request,
        string $template,
        TemplateCrudActions $actions,
    ): JsonResponse {
        $validated = $request->validated();
        $sampleTexts = $this->normalizeStringMap($validated['sample_texts'] ?? null);

        try {
            $outcome = $actions->update($template, $validated, $request->user(), $sampleTexts);
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return (new TemplateResource($outcome['template'], $outcome['warnings']))->response();
    }

    public function destroy(Request $request, string $template, TemplateCrudActions $actions): JsonResponse
    {
        try {
            $actions->destroy($template, $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json(['deleted' => true]);
    }

    public function export(Request $request, string $template, TemplateCrudActions $actions): JsonResponse
    {
        try {
            $pack = $actions->exportPack($template, $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        $safeSlug = (string) preg_replace('/[^a-z0-9_-]/i', '-', $template);

        return response()->json($pack, 200, [
            'Content-Disposition' => 'attachment; filename="'.$safeSlug.'-template-pack.json"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function import(ImportTemplateRequest $request, TemplateCrudActions $actions): JsonResponse
    {
        $payload = $this->extractPackPayload($request);

        try {
            $outcome = $actions->importPack($payload, $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json([
            'imported' => array_map(
                static fn (OcrTemplateData $template): array => $template->toArray(),
                $outcome['imported'],
            ),
            'warnings' => array_map(
                static fn (OcrWarning $warning): array => $warning->toArray(),
                $outcome['warnings'],
            ),
        ], 201);
    }

    /**
     * @return array<string, mixed>|string
     */
    private function extractPackPayload(ImportTemplateRequest $request): array|string
    {
        $file = $request->file('file');
        if ($file instanceof UploadedFile) {
            $realPath = $file->getRealPath();
            if (is_string($realPath) && $realPath !== '') {
                $contents = @file_get_contents($realPath);
                if (is_string($contents)) {
                    return $contents;
                }
            }
        }

        $packJson = $request->input('pack_json');
        if (is_string($packJson)) {
            return $packJson;
        }

        $pack = $request->input('pack');
        if (is_string($pack) || is_array($pack)) {
            return $pack;
        }

        $direct = $request->only(['format', 'schema_version', 'exported_at', 'templates']);

        return $direct;
    }

    /**
     * @return array<string, string>
     */
    private function normalizeStringMap(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
