<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Phoenixpev\Anagnosis\Actions\ExtractionCrudActions;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Requests\UpdateExtractionRequest;

final class ExtractionController extends Controller
{
    public function index(Request $request, ExtractionCrudActions $actions): JsonResponse
    {
        $filters = [];
        if (is_string($request->query('status'))) {
            $filters['status'] = (string) $request->query('status');
        }
        if (is_string($request->query('batch_id'))) {
            $filters['batch_id'] = (string) $request->query('batch_id');
        }

        try {
            $extractions = $actions->index($request->user(), $filters);
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json(['data' => $extractions->values()->all()]);
    }

    public function show(Request $request, string $extraction, ExtractionCrudActions $actions): JsonResponse
    {
        try {
            $model = $actions->show($extraction, $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($model->toArray());
    }

    public function update(
        UpdateExtractionRequest $request,
        string $extraction,
        ExtractionCrudActions $actions,
    ): JsonResponse {
        try {
            $updated = $actions->update($extraction, $request->validated(), $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($updated->toArray());
    }

    public function approve(Request $request, string $extraction, ExtractionCrudActions $actions): JsonResponse
    {
        $validated = $request->validate([
            'version_lock' => ['nullable', 'integer', 'min:1'],
        ]);

        $expectedVersion = is_int($validated['version_lock'] ?? null)
            ? $validated['version_lock']
            : (is_numeric($validated['version_lock'] ?? null) ? (int) $validated['version_lock'] : null);

        try {
            $outcome = $actions->approveAndNext($extraction, $expectedVersion, $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json([
            'extraction' => $outcome['extraction']->toArray(),
            'next_extraction_id' => $outcome['next_extraction_id'],
            'next_extraction' => $outcome['next_extraction'],
        ]);
    }

    public function addNote(Request $request, string $extraction, ExtractionCrudActions $actions): JsonResponse
    {
        $validated = $request->validate([
            'note' => ['required', 'string', 'max:4000'],
        ]);

        $note = is_string($validated['note'] ?? null) ? $validated['note'] : '';

        try {
            $updated = $actions->addNote($extraction, $note, $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($updated->toArray());
    }

    public function heartbeat(Request $request, string $extraction, ExtractionCrudActions $actions): JsonResponse
    {
        try {
            $payload = $actions->lockHeartbeat($extraction, $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($payload);
    }
}
