<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use Phoenixpev\Anagnosis\Actions\HandoffAction;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Requests\GuestUploadRequest;
use Phoenixpev\Anagnosis\Http\Requests\StoreHandoffRequest;

final class HandoffController extends Controller
{
    public function store(
        StoreHandoffRequest $request,
        HandoffAction $action,
    ): JsonResponse {
        try {
            $payload = $action->create(
                params: $request->validated(),
                user: $request->user(),
            );
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($payload, 201);
    }

    public function show(
        string $token,
        HandoffAction $action,
    ): JsonResponse {
        try {
            $payload = $action->show($token);
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($payload);
    }

    public function upload(
        GuestUploadRequest $request,
        string $token,
        HandoffAction $action,
    ): JsonResponse {
        $file = $request->file('file');
        if (! $file instanceof UploadedFile) {
            return response()->json([
                'code' => 'missing_document',
                'message' => 'A single uploaded file is required.',
            ], 422);
        }

        try {
            $payload = $action->upload($token, $file);
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($payload, 202);
    }
}
