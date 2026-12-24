<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Phoenixpev\Anagnosis\Actions\ApplyTemplateAction;
use Phoenixpev\Anagnosis\Actions\CreateScanAction;
use Phoenixpev\Anagnosis\Actions\DeleteScanAction;
use Phoenixpev\Anagnosis\Actions\ExportScanAction;
use Phoenixpev\Anagnosis\Actions\GetScanAction;
use Phoenixpev\Anagnosis\Actions\PatchTextLayerAction;
use Phoenixpev\Anagnosis\Actions\PreprocessPreviewAction;
use Phoenixpev\Anagnosis\Actions\RedactPdfAction;
use Phoenixpev\Anagnosis\Actions\RedactScanAction;
use Phoenixpev\Anagnosis\Actions\ReocrRegionAction;
use Phoenixpev\Anagnosis\Data\BoundingBox;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Requests\PatchTextLayerRequest;
use Phoenixpev\Anagnosis\Http\Requests\PreprocessPreviewRequest;
use Phoenixpev\Anagnosis\Http\Requests\RedactPdfRequest;
use Phoenixpev\Anagnosis\Http\Requests\RedactScanRequest;
use Phoenixpev\Anagnosis\Http\Requests\ReocrRegionRequest;
use Phoenixpev\Anagnosis\Http\Requests\StoreScanRequest;
use Phoenixpev\Anagnosis\Http\Resources\ScanResource;
use Phoenixpev\Anagnosis\Support\LogRedactor;

final class ScanController extends Controller
{
    public function store(StoreScanRequest $request, CreateScanAction $action): JsonResponse
    {
        try {
            $sessionId = $request->hasSession() ? $request->session()->getId() : null;
            $outcome = $action->execute(
                params: $request->validated(),
                user: $request->user(),
                sessionId: $sessionId,
                ipAddress: $request->ip(),
            );
        } catch (OcrException $e) {
            return $this->respondWithOcrException($e);
        }

        return (new ScanResource($outcome['payload']))
            ->response()
            ->setStatusCode($outcome['http_status']);
    }

    public function show(Request $request, string $scan, GetScanAction $action): JsonResponse
    {
        /** @var array<string, mixed>|null $meta */
        $meta = $request->attributes->get('ocr_scan_meta');

        try {
            $payload = $action->execute($scan, is_array($meta) ? $meta : null);
        } catch (OcrException $e) {
            return $this->respondWithOcrException($e);
        }

        return (new ScanResource($payload))->response();
    }

    public function destroy(string $scan, DeleteScanAction $action): JsonResponse
    {
        $action->execute($scan);

        return response()->json(['deleted' => true, 'scan_id' => $scan]);
    }

    public function preprocessPreview(
        PreprocessPreviewRequest $request,
        string $scan,
        PreprocessPreviewAction $action,
    ): JsonResponse {
        $validated = $request->validated();
        $page = is_int($validated['page'] ?? null) ? $validated['page'] : 1;
        $profile = is_string($validated['profile'] ?? null) ? $validated['profile'] : null;

        /** @var array<string, mixed> $overrides */
        $overrides = is_array($validated['overrides'] ?? null) ? $validated['overrides'] : [];
        foreach (['rotate', 'rotation', 'crop', 'corners', 'quad', 'deskew', 'deskew_angle', 'contrast', 'grayscale', 'sharpen', 'dpi'] as $key) {
            if (array_key_exists($key, $validated)) {
                $overrides[$key] = $validated[$key];
            }
        }

        try {
            $payload = $action->execute($scan, $page, $profile, $overrides);
        } catch (OcrException $e) {
            return $this->respondWithOcrException($e);
        }

        return response()->json($payload);
    }

    public function redact(
        RedactScanRequest $request,
        string $scan,
        RedactScanAction $action,
    ): JsonResponse {
        $rawBoxes = $request->validated('boxes');
        /** @var list<array<string, mixed>> $boxes */
        $boxes = is_array($rawBoxes) ? array_values(array_filter($rawBoxes, 'is_array')) : [];

        try {
            $payload = $action->execute(
                scanId: $scan,
                boxes: $boxes,
                user: $request->user(),
                ipAddress: $request->ip(),
            );
        } catch (OcrException $e) {
            return $this->respondWithOcrException($e);
        }

        return response()->json($payload);
    }

    public function patchTextLayer(
        PatchTextLayerRequest $request,
        string $scan,
        PatchTextLayerAction $action,
    ): JsonResponse {
        $validated = $request->validated();
        $rawPages = $validated['pages'] ?? [];
        /** @var list<array<string, mixed>> $pages */
        $pages = is_array($rawPages) ? array_values(array_filter($rawPages, 'is_array')) : [];
        $text = is_string($validated['text'] ?? null) ? $validated['text'] : null;
        $dpi = is_int($validated['dpi'] ?? null) ? $validated['dpi'] : 300;

        try {
            $payload = $action->execute($scan, $pages, $text, $dpi);
        } catch (OcrException $e) {
            return $this->respondWithOcrException($e);
        }

        return response()->json($payload);
    }

    public function export(string $scan, string $format, ExportScanAction $action): Response|JsonResponse
    {
        try {
            $artifact = $action->execute($scan, $format);
        } catch (OcrException $e) {
            return $this->respondWithOcrException($e);
        }

        $headers = [
            ...$artifact->headers,
            'Content-Type' => $artifact->mimeType,
            'Content-Disposition' => $artifact->headers['Content-Disposition'] ?? 'attachment; filename="'.$artifact->filename.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ];

        return response($artifact->contents, 200, $headers);
    }

    public function reocrRegion(
        ReocrRegionRequest $request,
        string $scan,
        ReocrRegionAction $action,
    ): JsonResponse {
        $validated = $request->validated();
        $page = is_int($validated['page'] ?? null) ? $validated['page'] : 1;
        $rawBbox = is_array($validated['bbox'] ?? null) ? $validated['bbox'] : $validated;
        /** @var array<string, mixed> $bboxData */
        $bboxData = [];
        foreach ($rawBbox as $k => $v) {
            if (is_string($k)) {
                $bboxData[$k] = $v;
            }
        }

        $overrides = [];
        if (is_array($validated['overrides'] ?? null)) {
            foreach (['driver', 'languages', 'dpi', 'oem', 'psm', 'fixture_key'] as $key) {
                if (array_key_exists($key, $validated['overrides']) && $validated['overrides'][$key] !== null) {
                    $overrides[$key] = $validated['overrides'][$key];
                }
            }
        }
        foreach (['driver', 'languages', 'dpi', 'oem', 'psm', 'fixture_key'] as $key) {
            if (array_key_exists($key, $validated) && $validated[$key] !== null) {
                $overrides[$key] = $validated[$key];
            }
        }

        try {
            $payload = $action->execute($scan, $page, BoundingBox::fromArray($bboxData), $overrides);
        } catch (OcrException $e) {
            return $this->respondWithOcrException($e);
        }

        return response()->json($payload);
    }

    public function applyTemplate(
        Request $request,
        string $scan,
        ApplyTemplateAction $action,
        ?string $template = null,
    ): JsonResponse {
        $routeTemplateId = $template !== null && trim($template) !== '' ? trim($template) : null;
        $validated = $request->validate([
            'template_id' => $routeTemplateId === null ? ['required', 'string', 'max:191'] : ['nullable', 'string', 'max:191'],
            'context' => ['nullable', 'array'],
        ]);

        $templateId = $routeTemplateId ?? (is_string($validated['template_id'] ?? null) ? trim($validated['template_id']) : '');
        if ($templateId === '' || mb_strlen($templateId) > 191) {
            throw ValidationException::withMessages([
                'template_id' => ['The template id field must be between 1 and 191 characters.'],
            ]);
        }

        /** @var array<string, mixed> $context */
        $context = [];
        if (is_array($validated['context'] ?? null)) {
            foreach ($validated['context'] as $k => $v) {
                if (is_string($k)) {
                    $context[$k] = $v;
                }
            }
        }

        try {
            $payload = $action->execute($scan, $templateId, $request->user(), $context);
        } catch (OcrException $e) {
            return $this->respondWithOcrException($e);
        }

        return (new ScanResource($payload))->response();
    }

    public function redactPdf(
        RedactPdfRequest $request,
        string $scan,
        RedactPdfAction $action,
    ): JsonResponse {
        $validated = $request->validated();
        $rawBoxes = $validated['boxes'] ?? [];
        /** @var list<array<string, mixed>> $boxes */
        $boxes = is_array($rawBoxes) ? array_values(array_filter($rawBoxes, 'is_array')) : [];
        $pdfPassword = is_string($validated['pdf_password'] ?? null) && $validated['pdf_password'] !== ''
            ? $validated['pdf_password']
            : null;

        try {
            $payload = $action->execute(
                scanId: $scan,
                boxes: $boxes,
                pdfPassword: $pdfPassword,
                user: $request->user(),
                ipAddress: $request->ip(),
            );
        } catch (OcrException $e) {
            return $this->respondWithOcrException($e);
        }

        return response()->json($payload);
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
