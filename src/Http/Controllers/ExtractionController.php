<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use Phoenixpev\Anagnosis\Actions\ExtractionCrudActions;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Requests\UpdateExtractionRequest;
use Phoenixpev\Anagnosis\Models\OcrExtraction;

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

    public function destroy(Request $request, string $extraction, ExtractionCrudActions $actions): JsonResponse
    {
        $validated = $request->validate([
            'version_lock' => ['nullable', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:4000'],
            'delete' => ['nullable', 'boolean'],
        ]);

        $rawVersion = $validated['version_lock'] ?? $request->query('version_lock');
        if ($rawVersion !== null && ! is_int($rawVersion) && (! is_string($rawVersion) || ! ctype_digit($rawVersion) || (int) $rawVersion < 1)) {
            throw ValidationException::withMessages([
                'version_lock' => ['The version lock field must be an integer of at least 1.'],
            ]);
        }

        $expectedVersion = is_int($rawVersion)
            ? $rawVersion
            : (is_string($rawVersion) ? (int) $rawVersion : null);

        $reason = is_string($validated['reason'] ?? null) ? $validated['reason'] : null;
        $shouldDelete = is_bool($validated['delete'] ?? null)
            ? $validated['delete']
            : (($validated['delete'] ?? null) === null || $request->boolean('delete'));

        try {
            $result = $actions->rejectOrDelete(
                extractionId: $extraction,
                reason: $reason,
                expectedVersion: $expectedVersion,
                delete: $shouldDelete,
                user: $request->user(),
            );
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        if ($result instanceof OcrExtraction) {
            return response()->json([
                'deleted' => false,
                'extraction' => $result->toArray(),
            ]);
        }

        return response()->json([
            'deleted' => true,
            'extraction_id' => $extraction,
        ]);
    }

    public function approve(Request $request, string $extraction, ExtractionCrudActions $actions): JsonResponse
    {
        $validated = $request->validate([
            'version_lock' => ['nullable', 'integer', 'min:1'],
            'mapped_payload' => ['nullable', 'array'],
            'target_key' => ['nullable', 'string', 'max:120'],
        ]);

        $rawVersion = $validated['version_lock'] ?? null;
        $expectedVersion = is_int($rawVersion)
            ? $rawVersion
            : (is_string($rawVersion) && ctype_digit($rawVersion) && (int) $rawVersion >= 1 ? (int) $rawVersion : null);

        $mappedPayload = null;
        if (is_array($validated['mapped_payload'] ?? null)) {
            $mappedPayload = [];
            foreach ($validated['mapped_payload'] as $k => $v) {
                if (is_string($k)) {
                    $mappedPayload[$k] = $v;
                }
            }
        }

        $targetKey = is_string($validated['target_key'] ?? null) ? $validated['target_key'] : null;

        try {
            $outcome = $actions->approveAndNext(
                extractionId: $extraction,
                expectedVersion: $expectedVersion,
                user: $request->user(),
                mappedPayload: $mappedPayload,
                targetKey: $targetKey,
            );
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
            'field' => ['nullable', 'string', 'max:120'],
            'version_lock' => ['nullable', 'integer', 'min:1'],
        ]);

        $note = is_string($validated['note'] ?? null) ? $validated['note'] : '';
        $rawField = $validated['field'] ?? null;
        $field = is_string($rawField) && trim($rawField) !== '' ? trim($rawField) : 'general';
        $rawVersion = $validated['version_lock'] ?? null;
        $expectedVersion = is_int($rawVersion)
            ? $rawVersion
            : (is_string($rawVersion) && ctype_digit($rawVersion) && (int) $rawVersion >= 1 ? (int) $rawVersion : null);

        try {
            $updated = $actions->addNote(
                extractionId: $extraction,
                note: $note,
                user: $request->user(),
                field: $field,
                expectedVersion: $expectedVersion,
            );
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($updated->toArray());
    }

    public function heartbeat(Request $request, string $extraction, ExtractionCrudActions $actions): JsonResponse
    {
        $validated = $request->validate([
            'version_lock' => ['nullable', 'integer', 'min:1'],
        ]);

        $rawVersion = $validated['version_lock'] ?? null;
        $expectedVersion = is_int($rawVersion)
            ? $rawVersion
            : (is_string($rawVersion) && ctype_digit($rawVersion) && (int) $rawVersion >= 1 ? (int) $rawVersion : null);

        try {
            $payload = $actions->lockHeartbeat($extraction, $request->user(), $expectedVersion);
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($payload);
    }
}
