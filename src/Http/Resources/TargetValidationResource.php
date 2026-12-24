<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Phoenixpev\Anagnosis\Data\TargetValidationResult;

/**
 * Formats TargetValidationResult payloads verbatim to match spec §3.7D.
 */
final class TargetValidationResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var TargetValidationResult $result */
        $result = $this->resource;

        return $result->toArray();
    }
}
