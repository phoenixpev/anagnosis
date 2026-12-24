<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Controller;
use Phoenixpev\Anagnosis\Actions\ListAuditLogsAction;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Resources\AuditLogResource;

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
                ],
                perPage: $request->integer('per_page', 25),
                page: $request->integer('page', 1),
            );
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return AuditLogResource::collection($paginator);
    }
}
