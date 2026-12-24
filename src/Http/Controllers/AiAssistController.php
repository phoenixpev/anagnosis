<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Phoenixpev\Anagnosis\Actions\RunAiAssistAction;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Requests\AiAssistRequest;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AiAssistController extends Controller
{
    public function assist(
        AiAssistRequest $request,
        string $scan,
        RunAiAssistAction $action,
    ): StreamedResponse|JsonResponse {
        try {
            $outcome = $action->execute(
                scanId: $scan,
                params: $request->validated(),
                user: $request->user(),
                ipAddress: $request->ip(),
            );
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        if ($outcome instanceof StreamedResponse) {
            return $outcome;
        }

        return response()->json($outcome);
    }
}
