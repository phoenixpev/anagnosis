<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Phoenixpev\Anagnosis\Actions\FourEyesAction;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Requests\FourEyesRequest;

final class FourEyesController extends Controller
{
    public function requestApproval(
        FourEyesRequest $request,
        string $extraction,
        FourEyesAction $action,
    ): JsonResponse {
        $validated = $request->validated();

        try {
            $updated = $action->requestApproval(
                extractionId: $extraction,
                user: $request->user(),
                expectedVersion: $this->extractVersion($validated),
                reason: is_string($validated['reason'] ?? null) ? $validated['reason'] : null,
            );
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($updated->toArray());
    }

    public function approve(
        FourEyesRequest $request,
        string $extraction,
        FourEyesAction $action,
    ): JsonResponse {
        $validated = $request->validated();

        try {
            $updated = $action->approve(
                extractionId: $extraction,
                user: $request->user(),
                expectedVersion: $this->extractVersion($validated),
                note: is_string($validated['note'] ?? null) ? $validated['note'] : null,
            );
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($updated->toArray());
    }

    public function reject(
        FourEyesRequest $request,
        string $extraction,
        FourEyesAction $action,
    ): JsonResponse {
        $validated = $request->validated();

        try {
            $updated = $action->reject(
                extractionId: $extraction,
                user: $request->user(),
                reason: is_string($validated['reason'] ?? null) ? $validated['reason'] : null,
                expectedVersion: $this->extractVersion($validated),
            );
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($updated->toArray());
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function extractVersion(array $validated): ?int
    {
        $raw = $validated['version_lock'] ?? null;
        if (is_int($raw) && $raw >= 1) {
            return $raw;
        }

        if (is_string($raw) && ctype_digit($raw) && (int) $raw >= 1) {
            return (int) $raw;
        }

        return null;
    }
}
