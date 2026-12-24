<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Phoenixpev\Anagnosis\Actions\BatchCrudActions;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Requests\StoreBatchRequest;

final class BatchController extends Controller
{
    public function index(Request $request, BatchCrudActions $actions): JsonResponse
    {
        try {
            $batches = $actions->index($request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json(['data' => $batches->values()->all()]);
    }

    public function store(StoreBatchRequest $request, BatchCrudActions $actions): JsonResponse
    {
        try {
            $batch = $actions->store($request->validated(), $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($batch->toArray(), 201);
    }

    public function show(Request $request, string $batch, BatchCrudActions $actions): JsonResponse
    {
        try {
            $model = $actions->show($batch, $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($model->toArray());
    }

    public function destroy(Request $request, string $batch, BatchCrudActions $actions): JsonResponse
    {
        try {
            $actions->destroy($batch, $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json(['deleted' => true]);
    }

    public function collateDuplex(Request $request, string $batch, BatchCrudActions $actions): JsonResponse
    {
        $validated = $request->validate([
            'front_order' => ['nullable', 'array', 'max:500'],
            'front_order.*' => ['string', 'max:128'],
            'back_order' => ['nullable', 'array', 'max:500'],
            'back_order.*' => ['string', 'max:128'],
        ]);

        $fronts = $this->normalizeStringList($validated['front_order'] ?? null);
        $backs = $this->normalizeStringList($validated['back_order'] ?? null);

        try {
            $outcome = $actions->collateDuplex($batch, $fronts, $backs, $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json([
            'batch' => $outcome['batch']->toArray(),
            'collated_order' => $outcome['collated_order'],
        ]);
    }

    /**
     * @return list<string>
     */
    private function normalizeStringList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $list = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $list[] = trim($entry);
            }
        }

        return $list;
    }
}
