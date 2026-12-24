<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Phoenixpev\Anagnosis\Actions\TemplateVariantCrudActions;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Requests\StoreTemplateVariantRequest;

final class TemplateVariantController extends Controller
{
    public function index(Request $request, string $template, TemplateVariantCrudActions $actions): JsonResponse
    {
        try {
            $variants = $actions->index($template, $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json(['data' => $variants->values()->all()]);
    }

    public function store(
        StoreTemplateVariantRequest $request,
        string $template,
        TemplateVariantCrudActions $actions,
    ): JsonResponse {
        try {
            $variant = $actions->store($template, $request->validated(), $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($variant->toArray(), 201);
    }

    public function update(
        Request $request,
        string $template,
        string $variant,
        TemplateVariantCrudActions $actions,
    ): JsonResponse {
        $validated = $request->validate([
            'label' => ['sometimes', 'string', 'max:191'],
            'definition' => ['sometimes', 'array'],
            'visual_hashes' => ['nullable', 'array'],
            'regression_snapshots' => ['nullable', 'array', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $updated = $actions->update($template, $variant, $validated, $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($updated->toArray());
    }

    public function destroy(
        Request $request,
        string $template,
        string $variant,
        TemplateVariantCrudActions $actions,
    ): JsonResponse {
        try {
            $actions->destroy($template, $variant, $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json(['deleted' => true]);
    }
}
