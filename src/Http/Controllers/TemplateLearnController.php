<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Phoenixpev\Anagnosis\Actions\LearnTemplateCorrectionsAction;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Requests\LearnTemplateCorrectionsRequest;

final class TemplateLearnController extends Controller
{
    public function learn(
        LearnTemplateCorrectionsRequest $request,
        string $template,
        LearnTemplateCorrectionsAction $action,
    ): JsonResponse {
        $validated = $request->validated();
        $rawCorrections = $validated['corrections'] ?? [];
        $corrections = [];

        if (is_array($rawCorrections)) {
            foreach ($rawCorrections as $entry) {
                if (is_array($entry)) {
                    $corrections[] = $this->stringKeyedArray($entry);
                }
            }
        }

        $apply = (bool) ($validated['apply'] ?? false);
        $incrementVersion = array_key_exists('increment_version', $validated)
            ? (bool) $validated['increment_version']
            : true;

        try {
            $payload = $action->execute(
                idOrSlug: $template,
                corrections: $corrections,
                apply: $apply,
                incrementVersion: $incrementVersion,
                user: $request->user(),
            );
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($payload);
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
