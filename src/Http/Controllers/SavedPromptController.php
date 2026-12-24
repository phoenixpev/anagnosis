<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Phoenixpev\Anagnosis\Actions\SavedPromptCrudActions;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Requests\SavedPromptRequest;

final class SavedPromptController extends Controller
{
    public function index(Request $request, SavedPromptCrudActions $actions): JsonResponse
    {
        try {
            $prompts = $actions->index($request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json(['data' => $prompts->values()->all()]);
    }

    public function store(SavedPromptRequest $request, SavedPromptCrudActions $actions): JsonResponse
    {
        try {
            $prompt = $actions->store($request->validated(), $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($prompt->toArray(), 201);
    }

    public function update(
        SavedPromptRequest $request,
        string $prompt,
        SavedPromptCrudActions $actions,
    ): JsonResponse {
        try {
            $updated = $actions->update($prompt, $request->validated(), $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($updated->toArray());
    }

    public function destroy(Request $request, string $prompt, SavedPromptCrudActions $actions): JsonResponse
    {
        try {
            $actions->destroy($prompt, $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json(['deleted' => true]);
    }
}
