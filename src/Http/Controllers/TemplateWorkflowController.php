<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Phoenixpev\Anagnosis\Actions\DraftTemplateWithAiAction;
use Phoenixpev\Anagnosis\Actions\SimulateTemplateAction;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Requests\DraftTemplateRequest;
use Phoenixpev\Anagnosis\Http\Requests\SimulateTemplateRequest;

final class TemplateWorkflowController extends Controller
{
    public function simulate(
        SimulateTemplateRequest $request,
        string $template,
        SimulateTemplateAction $action,
    ): JsonResponse {
        $validated = $request->validated();
        $rawSnapshots = $validated['snapshots'] ?? [];
        /** @var list<array<string, mixed>> $snapshots */
        $snapshots = is_array($rawSnapshots) ? array_values(array_filter($rawSnapshots, 'is_array')) : [];
        $rawCandidate = $validated['candidate'] ?? null;
        $candidate = is_array($rawCandidate) ? $this->stringKeyedArray($rawCandidate) : null;

        try {
            $payload = $action->simulate($template, $snapshots, $candidate, $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($payload);
    }

    public function drift(
        Request $request,
        string $template,
        SimulateTemplateAction $action,
    ): JsonResponse {
        $rawRecords = $request->input('records', []);
        $records = $this->normalizeDriftRecords($rawRecords);

        try {
            $payload = $action->drift($template, $records, false, $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($payload);
    }

    public function draft(
        DraftTemplateRequest $request,
        DraftTemplateWithAiAction $action,
    ): JsonResponse {
        $sessionId = $request->hasSession() ? $request->session()->getId() : null;

        try {
            $payload = $action->execute(
                params: $request->validated(),
                user: $request->user(),
                sessionId: $sessionId,
                ipAddress: $request->ip(),
            );
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($payload);
    }

    /**
     * @return list<array{
     *     zone_id?: string,
     *     field_key?: string,
     *     page?: int,
     *     overridden?: bool,
     *     original_bbox?: array{x: float|int, y: float|int, w: float|int, h: float|int}|null,
     *     corrected_bbox?: array{x: float|int, y: float|int, w: float|int, h: float|int}|null
     * }>
     */
    private function normalizeDriftRecords(mixed $rawRecords): array
    {
        if (! is_array($rawRecords)) {
            return [];
        }

        $records = [];
        foreach ($rawRecords as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $record = [];
            if (is_string($entry['zone_id'] ?? null) && $entry['zone_id'] !== '') {
                $record['zone_id'] = $entry['zone_id'];
            }
            if (is_string($entry['field_key'] ?? null) && $entry['field_key'] !== '') {
                $record['field_key'] = $entry['field_key'];
            }
            $rawPage = $entry['page'] ?? null;
            if (is_int($rawPage) && $rawPage > 0) {
                $record['page'] = $rawPage;
            } elseif (is_string($rawPage) && ctype_digit($rawPage) && (int) $rawPage > 0) {
                $record['page'] = (int) $rawPage;
            }
            if (array_key_exists('overridden', $entry)) {
                $record['overridden'] = filter_var($entry['overridden'], FILTER_VALIDATE_BOOLEAN);
            }
            if (array_key_exists('original_bbox', $entry)) {
                $record['original_bbox'] = $this->normalizeBbox($entry['original_bbox']);
            }
            if (array_key_exists('corrected_bbox', $entry)) {
                $record['corrected_bbox'] = $this->normalizeBbox($entry['corrected_bbox']);
            }

            $records[] = $record;
        }

        return $records;
    }

    /**
     * @return array{x: float|int, y: float|int, w: float|int, h: float|int}|null
     */
    private function normalizeBbox(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        foreach (['x', 'y', 'w', 'h'] as $coord) {
            if (! isset($raw[$coord]) || (! is_int($raw[$coord]) && ! is_float($raw[$coord]) && ! is_numeric($raw[$coord]))) {
                return null;
            }
        }

        return [
            'x' => (float) $raw['x'],
            'y' => (float) $raw['y'],
            'w' => (float) $raw['w'],
            'h' => (float) $raw['h'],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private function stringKeyedArray(array $input): array
    {
        $result = [];
        foreach ($input as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
