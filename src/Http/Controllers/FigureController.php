<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Phoenixpev\Anagnosis\Actions\StreamFigureAction;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class FigureController extends Controller
{
    public function show(
        Request $request,
        string $scan,
        string $figure,
        StreamFigureAction $action,
    ): StreamedResponse|JsonResponse {
        $rawMeta = $request->attributes->get('ocr_scan_meta');
        /** @var array<string, mixed>|null $meta */
        $meta = is_array($rawMeta) ? $this->stringKeyedArray($rawMeta) : null;

        try {
            return $action->execute(
                scanId: $scan,
                figureId: $figure,
                preloadedMeta: $meta,
            );
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }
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
