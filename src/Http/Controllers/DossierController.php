<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Phoenixpev\Anagnosis\Actions\DossierCrudActions;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Http\Requests\StoreDossierRequest;

final class DossierController extends Controller
{
    public function index(Request $request, DossierCrudActions $actions): JsonResponse
    {
        try {
            $dossiers = $actions->index($request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json(['data' => $dossiers->values()->all()]);
    }

    public function store(StoreDossierRequest $request, DossierCrudActions $actions): JsonResponse
    {
        try {
            $dossier = $actions->store($request->validated(), $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($dossier->toArray(), 201);
    }

    public function show(Request $request, string $dossier, DossierCrudActions $actions): JsonResponse
    {
        try {
            $model = $actions->show($dossier, $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($model->toArray());
    }

    public function attachDocument(Request $request, string $dossier, DossierCrudActions $actions): JsonResponse
    {
        $validated = $request->validate([
            'document_id' => ['required', 'string', 'max:128'],
        ]);

        $documentId = is_string($validated['document_id'] ?? null) ? $validated['document_id'] : '';

        try {
            $document = $actions->attachDocument($dossier, $documentId, $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json($document->toArray());
    }

    public function destroy(Request $request, string $dossier, DossierCrudActions $actions): JsonResponse
    {
        try {
            $actions->destroy($dossier, $request->user());
        } catch (OcrException $e) {
            return response()->json($e->toArray(), $e->httpStatus);
        }

        return response()->json(['deleted' => true]);
    }
}
