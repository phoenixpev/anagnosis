<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Phoenixpev\Anagnosis\Actions\RunAiAssistAction;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Requests\AiAssistRequest;
use Phoenixpev\Anagnosis\Support\LogRedactor;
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
            return $this->respondWithOcrException($e);
        }

        if ($outcome instanceof StreamedResponse) {
            return $outcome;
        }

        return response()->json($outcome);
    }

    private function respondWithOcrException(OcrException $e): JsonResponse
    {
        if ($e->httpStatus >= 500) {
            report($e);
            $this->logOcrException('error', $e);
        } elseif ($e->httpStatus === 429 || ($e->httpStatus === 403 && in_array($e->errorCode, ['privacy_boundary_escalation', 'ai_provider_not_allowed', 'ai_freeform_disabled'], true))) {
            $this->logOcrException('warning', $e);
        }

        return response()->json($e->toArray(), $e->httpStatus);
    }

    /**
     * @param  'error'|'warning'  $level
     */
    private function logOcrException(string $level, OcrException $e): void
    {
        try {
            $channel = config('ocr.security.log_channel');
            $redactor = new LogRedactor;
            $context = [
                'error_code' => $e->errorCode,
                'http_status' => $e->httpStatus,
                'exception' => $e::class,
                'context' => $redactor->redact($e->context),
            ];
            $message = 'anagnosis.http_exception: '.$redactor->redactString($e->getMessage());

            if (is_string($channel) && $channel !== '') {
                $level === 'error'
                    ? Log::channel($channel)->error($message, $context)
                    : Log::channel($channel)->warning($message, $context);
            } else {
                $level === 'error'
                    ? Log::error($message, $context)
                    : Log::warning($message, $context);
            }
        } catch (\Throwable) {
            // Never let logging failures mask the HTTP response.
        }
    }
}
