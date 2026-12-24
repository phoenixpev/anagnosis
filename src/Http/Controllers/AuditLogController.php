<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Phoenixpev\Anagnosis\Actions\ListAuditLogsAction;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Resources\AuditLogResource;
use Phoenixpev\Anagnosis\Support\LogRedactor;

final class AuditLogController extends Controller
{
    public function index(Request $request, ListAuditLogsAction $action): AnonymousResourceCollection|JsonResponse
    {
        try {
            $paginator = $action->execute(
                user: $request->user(),
                filters: [
                    'action' => $request->query('action'),
                    'data_locality' => $request->query('data_locality'),
                    'ai_provider' => $request->query('ai_provider'),
                    'file_hash' => $request->query('file_hash'),
                    'user_id' => $request->query('user_id'),
                    'scan_id' => $request->query('scan_id'),
                    'driver' => $request->query('driver'),
                    'from' => $request->query('from'),
                    'to' => $request->query('to'),
                ],
                perPage: $request->integer('per_page', 25),
                page: $request->integer('page', 1),
            );
        } catch (OcrException $e) {
            return $this->respondWithOcrException($e);
        }

        return AuditLogResource::collection($paginator);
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
