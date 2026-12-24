<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Phoenixpev\Anagnosis\Actions\GetCapabilitiesAction;
use Phoenixpev\Anagnosis\Http\Resources\CapabilitiesResource;

final class CapabilitiesController extends Controller
{
    public function show(Request $request, GetCapabilitiesAction $action): CapabilitiesResource
    {
        return new CapabilitiesResource($action->execute($request->user()));
    }
}
