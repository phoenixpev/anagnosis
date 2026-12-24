<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Phoenixpev\Anagnosis\Actions\CompareAiProvidersAction;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Requests\CompareAiProvidersRequest;

final class AiCompareController extends Controller
{
    public function compare(
        CompareAiProvidersRequest $request,
        string $scan,
        CompareAiProvidersAction $action,
    ): JsonResponse {
        try {
            $payload = $action->execute(
                params: array_merge($request->validated(), ['scan_id' => $scan]),
                user: $request->user(),
                ipAddress: $request->ip(),
            );
        } catch (OcrException $e) {
            if ($e->httpStatus >= 500) {
                report($e);
            }

            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($payload);
    }
}
