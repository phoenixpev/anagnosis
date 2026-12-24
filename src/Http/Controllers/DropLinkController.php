<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use Phoenixpev\Anagnosis\Actions\DropLinkAction;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Requests\GuestUploadRequest;
use Phoenixpev\Anagnosis\Http\Requests\StoreDropLinkRequest;

final class DropLinkController extends Controller
{
    /** @var array<string, string> */
    private const array PRIVATE_HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Referrer-Policy' => 'no-referrer',
    ];

    public function store(
        StoreDropLinkRequest $request,
        DropLinkAction $action,
    ): JsonResponse {
        try {
            $payload = $action->create(
                params: $request->validated(),
                user: $request->user(),
            );
        } catch (OcrException $e) {
            return $this->respondWithOcrException($e);
        }

        return response()->json($payload, 201)->withHeaders(self::PRIVATE_HEADERS);
    }

    public function show(
        string $token,
        DropLinkAction $action,
    ): JsonResponse {
        try {
            $payload = $action->show($token);
        } catch (OcrException $e) {
            return $this->respondWithOcrException($e);
        }

        return response()->json($payload)->withHeaders(self::PRIVATE_HEADERS);
    }

    public function upload(
        GuestUploadRequest $request,
        string $token,
        DropLinkAction $action,
    ): JsonResponse {
        $file = $request->file('file');
        if (! $file instanceof UploadedFile) {
            return response()->json([
                'code' => 'missing_document',
                'message' => 'A single uploaded file is required.',
            ], 422)->withHeaders(self::PRIVATE_HEADERS);
        }

        try {
            $payload = $action->upload($token, $file);
        } catch (OcrException $e) {
            return $this->respondWithOcrException($e);
        }

        return response()->json($payload, 202)->withHeaders(self::PRIVATE_HEADERS);
    }

    private function respondWithOcrException(OcrException $e): JsonResponse
    {
        if ($e->httpStatus >= 500) {
            report($e);
        }

        return response()->json($e->toArray(), $e->httpStatus)
            ->withHeaders(self::PRIVATE_HEADERS);
    }
}
