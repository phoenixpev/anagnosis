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
        CompareAiProvidersAction $action,
    ): JsonResponse {
        try {
            $payload = $action->execute(
                params: $request->validated(),
                user: $request->user(),
            );
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($payload);
    }
}
