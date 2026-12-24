<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use Phoenixpev\Anagnosis\Actions\ChunkedUploadAction;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Resources\ScanResource;

final class ChunkedUploadController extends Controller
{
    private const int DEFAULT_CHUNK_SIZE_BYTES = 2 * 1024 * 1024;

    public function initiate(Request $request, ChunkedUploadAction $action): JsonResponse
    {
        $validated = $request->validate([
            'expected_total_bytes' => ['nullable', 'integer', 'min:1'],
            'total_size' => ['nullable', 'integer', 'min:0'],
            'original_filename' => ['required_without:filename', 'nullable', 'string', 'max:255'],
            'filename' => ['required_without:original_filename', 'nullable', 'string', 'max:255'],
            'mime_type' => ['nullable', 'string', 'max:255'],
            'chunk_size' => ['nullable', 'integer', 'min:1'],
            'total_chunks' => ['nullable', 'integer', 'min:1'],
        ]);

        $expectedBytes = $this->toNonNegativeInt($validated['expected_total_bytes'] ?? $validated['total_size'] ?? null);
        $rawOriginalFilename = $validated['original_filename'] ?? null;
        $rawFilenameAlias = $validated['filename'] ?? null;
        $originalFilename = is_string($rawOriginalFilename) && trim($rawOriginalFilename) !== '' ? $rawOriginalFilename : null;
        $filenameAlias = is_string($rawFilenameAlias) && trim($rawFilenameAlias) !== '' ? $rawFilenameAlias : null;
        $filename = $originalFilename ?? $filenameAlias;

        $parsedChunkSize = $this->toNonNegativeInt($validated['chunk_size'] ?? null);
        $chunkSize = $parsedChunkSize !== null && $parsedChunkSize > 0
            ? $parsedChunkSize
            : self::DEFAULT_CHUNK_SIZE_BYTES;

        $parsedTotalChunks = $this->toNonNegativeInt($validated['total_chunks'] ?? null);
        $totalChunks = $parsedTotalChunks !== null && $parsedTotalChunks > 0
            ? $parsedTotalChunks
            : ($expectedBytes !== null && $expectedBytes > 0
                ? max(1, (int) ceil($expectedBytes / $chunkSize))
                : 1);

        $sessionId = $request->hasSession() ? $request->session()->getId() : null;

        try {
            $payload = $action->initiate($expectedBytes, $filename, $request->user(), $sessionId);
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json([
            ...$payload,
            'chunk_size' => $chunkSize,
            'total_chunks' => $totalChunks,
            'uploaded_chunks' => [],
        ], 201);
    }

    public function append(Request $request, string $uploadId, ChunkedUploadAction $action): JsonResponse
    {
        $rawIndex = $request->input('chunk_index', $request->header('X-Chunk-Index'));
        if (! is_int($rawIndex) && (! is_string($rawIndex) || ! ctype_digit($rawIndex))) {
            return response()->json([
                'code' => 'invalid_chunk_index',
                'message' => 'A non-negative integer chunk_index is required.',
            ], 422);
        }

        $chunkIndex = (int) $rawIndex;
        $chunkFile = $request->file('chunk') ?? $request->file('file');

        if ($chunkFile instanceof UploadedFile) {
            $realPath = $chunkFile->getRealPath();
            $chunkBytes = is_string($realPath) && $realPath !== '' ? @file_get_contents($realPath) : false;
        } else {
            $chunkBytes = $request->getContent();
        }

        if (! is_string($chunkBytes)) {
            return response()->json([
                'code' => 'chunk_read_failed',
                'message' => 'Chunk payload could not be read.',
            ], 422);
        }

        $sessionId = $request->hasSession() ? $request->session()->getId() : null;

        try {
            $payload = $action->append($uploadId, $chunkIndex, $chunkBytes, $request->user(), $sessionId);
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($payload);
    }

    public function complete(Request $request, string $uploadId, ChunkedUploadAction $action): JsonResponse
    {
        $validated = $request->validate([
            'driver' => ['nullable', 'string', 'max:64'],
            'profile' => ['nullable', 'string', 'max:64'],
            'languages' => ['nullable', 'array', 'max:10'],
            'languages.*' => ['string', 'max:16'],
            'pdf_text_layer_mode' => ['nullable', 'string', 'max:32'],
            'pdf_password' => ['nullable', 'string', 'max:256'],
            'target_key' => ['nullable', 'string', 'max:120'],
            'template_id' => ['nullable', 'string', 'max:120'],
            'async' => ['nullable', 'boolean'],
            'deferred' => ['nullable', 'boolean'],
            'fixture_key' => ['nullable', 'string', 'max:191'],
            'preprocess_overrides' => ['nullable', 'array'],
            'original_filename' => ['nullable', 'string', 'max:255'],
            'filename' => ['nullable', 'string', 'max:255'],
        ]);

        $rawOriginalFilename = $validated['original_filename'] ?? null;
        $rawFilenameAlias = $validated['filename'] ?? null;
        if ((! is_string($rawOriginalFilename) || trim($rawOriginalFilename) === '') && is_string($rawFilenameAlias) && trim($rawFilenameAlias) !== '') {
            $validated['original_filename'] = $rawFilenameAlias;
        }
        unset($validated['filename']);

        $sessionId = $request->hasSession() ? $request->session()->getId() : null;

        try {
            $outcome = $action->assemble(
                uploadId: $uploadId,
                scanParams: $validated,
                user: $request->user(),
                sessionId: $sessionId,
                ipAddress: $request->ip(),
            );
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return (new ScanResource($outcome['payload']))
            ->response()
            ->setStatusCode($outcome['http_status']);
    }

    public function abort(Request $request, string $uploadId, ChunkedUploadAction $action): JsonResponse
    {
        $sessionId = $request->hasSession() ? $request->session()->getId() : null;

        try {
            $payload = $action->abort($uploadId, $request->user(), $sessionId);
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($payload);
    }

    private function toNonNegativeInt(mixed $value): ?int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return null;
    }
}
