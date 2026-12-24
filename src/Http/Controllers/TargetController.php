<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Phoenixpev\Anagnosis\Actions\CommitTargetAction;
use Phoenixpev\Anagnosis\Actions\GetTargetSchemaAction;
use Phoenixpev\Anagnosis\Actions\SearchTargetRelationAction;
use Phoenixpev\Anagnosis\Actions\UndoCommitAction;
use Phoenixpev\Anagnosis\Actions\ValidateTargetAction;
use Phoenixpev\Anagnosis\Enums\ExtractionStatus;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Requests\CommitTargetRequest;
use Phoenixpev\Anagnosis\Http\Requests\ValidateTargetRequest;
use Phoenixpev\Anagnosis\Http\Resources\TargetCommitResource;
use Phoenixpev\Anagnosis\Http\Resources\TargetValidationResource;
use Phoenixpev\Anagnosis\Support\LogRedactor;

final class TargetController extends Controller
{
    public function schema(Request $request, string $target, GetTargetSchemaAction $action): JsonResponse
    {
        try {
            $schema = $action->execute($target, $request->user());
        } catch (OcrException $e) {
            return $this->respondWithOcrException($e);
        }

        return response()->json($schema);
    }

    public function searchRelation(
        Request $request,
        string $target,
        string $relation,
        SearchTargetRelationAction $action,
    ): JsonResponse {
        $query = $request->string('q')->toString();
        $limit = $request->integer('limit', 10);

        try {
            $payload = $action->execute($target, $relation, $query, $request->user(), $limit);
        } catch (OcrException $e) {
            return $this->respondWithOcrException($e);
        }

        return response()->json($payload);
    }

    public function validateTarget(
        ValidateTargetRequest $request,
        string $target,
        ValidateTargetAction $action,
    ): JsonResponse {
        $validated = $request->validated();
        /** @var array<string, mixed> $values */
        $values = is_array($validated['values'] ?? null) ? $validated['values'] : [];
        $existingId = $validated['existing_model_id'] ?? null;
        $existingModelId = is_int($existingId) || is_string($existingId) ? $existingId : null;

        $context = array_filter([
            'scan_id' => is_string($validated['scan_id'] ?? null) ? $validated['scan_id'] : null,
            'field_confidences' => is_array($validated['field_confidences'] ?? null) ? $validated['field_confidences'] : null,
            'manually_verified_fields' => is_array($validated['manually_verified_fields'] ?? null) ? $validated['manually_verified_fields'] : null,
        ], static fn (mixed $v): bool => $v !== null);

        $isPrecognition = strtolower((string) $request->header('Precognition', '')) === 'true';
        $onlyFields = null;

        if ($isPrecognition) {
            $validateOnly = $request->header('Precognition-Validate-Only');
            if (is_string($validateOnly) && trim($validateOnly) !== '') {
                $onlyFields = array_values(array_filter(array_map('trim', explode(',', $validateOnly)), static fn (string $v): bool => $v !== ''));
            }
        }

        try {
            $result = $action->execute(
                targetKey: $target,
                values: $values,
                context: $context,
                onlyFields: $onlyFields,
                user: $request->user(),
                existingModelId: $existingModelId,
            );
        } catch (OcrException $e) {
            return $this->respondWithOcrException($e);
        }

        $status = ($isPrecognition && ! $result->valid) ? 422 : 200;
        $response = (new TargetValidationResource($result))
            ->response()
            ->setStatusCode($status);

        if ($isPrecognition) {
            $response->header('Precognition', 'true');
            if ($result->valid) {
                $response->header('Precognition-Success', 'true');
            }
        }

        return $response;
    }

    public function commit(
        CommitTargetRequest $request,
        string $target,
        CommitTargetAction $action,
    ): JsonResponse {
        return $this->handleCommit($request, $target, null, $action);
    }

    public function commitUpdate(
        CommitTargetRequest $request,
        string $target,
        string $modelId,
        CommitTargetAction $action,
    ): JsonResponse {
        return $this->handleCommit($request, $target, $modelId, $action);
    }

    public function undo(Request $request, string $undoToken, UndoCommitAction $action): JsonResponse
    {
        try {
            $payload = $action->execute($undoToken, $request->user(), $request->ip());
        } catch (OcrException $e) {
            return $this->respondWithOcrException($e);
        }

        return response()->json($payload);
    }

    private function handleCommit(
        CommitTargetRequest $request,
        string $target,
        ?string $routeModelId,
        CommitTargetAction $action,
    ): JsonResponse {
        $validated = $request->validated();
        /** @var array<string, mixed> $values */
        $values = is_array($validated['values'] ?? null) ? $validated['values'] : [];
        $bodyModelId = $validated['existing_model_id'] ?? null;
        $existingModelId = $routeModelId ?? (is_int($bodyModelId) || is_string($bodyModelId) ? $bodyModelId : null);

        try {
            $result = $action->execute(
                targetKey: $target,
                values: $values,
                options: [
                    'scan_id' => $validated['scan_id'] ?? null,
                    'field_confidences' => $validated['field_confidences'] ?? null,
                    'manually_verified_fields' => $validated['manually_verified_fields'] ?? null,
                    'acknowledge_warnings' => (bool) ($validated['acknowledge_warnings'] ?? false),
                    'provenance' => $validated['provenance'] ?? null,
                    'source_scan_ids' => $validated['source_scan_ids'] ?? null,
                    'idempotency_key' => $validated['idempotency_key'] ?? null,
                    'duplicate_resolution' => $validated['duplicate_resolution'] ?? null,
                ],
                user: $request->user(),
                existingModelId: $existingModelId,
                ipAddress: $request->ip(),
            );
        } catch (OcrException $e) {
            return $this->respondWithOcrException($e);
        }

        $httpStatus = match (true) {
            $result->status === ExtractionStatus::PendingApproval => 202,
            $result->status === ExtractionStatus::Rejected => 200,
            $existingModelId !== null => 200,
            default => 201,
        };

        return (new TargetCommitResource($result))
            ->response()
            ->setStatusCode($httpStatus);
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
