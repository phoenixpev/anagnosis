<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Phoenixpev\Anagnosis\Actions\GdprAction;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Requests\GdprEraseRequest;

final class GdprController extends Controller
{
    public function export(Request $request, GdprAction $action): JsonResponse
    {
        try {
            $payload = $action->exportUserData($request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($payload, 200, [
            'Content-Disposition' => 'attachment; filename="anagnosis-gdpr-export.json"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    public function erase(GdprEraseRequest $request, GdprAction $action): JsonResponse
    {
        $validated = $request->validated();
        $confirmed = ($validated['confirm'] ?? false) === true;
        $anonymizeAuditLogs = array_key_exists('anonymize_audit_logs', $validated)
            ? (bool) $validated['anonymize_audit_logs']
            : true;

        try {
            $payload = $action->eraseUserData($request->user(), $confirmed, $anonymizeAuditLogs);
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($payload);
    }
}
