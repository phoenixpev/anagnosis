<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Phoenixpev\Anagnosis\Data\TargetCommitResult;

/**
 * Formats TargetCommitResult payloads verbatim to match spec §3.7E.
 */
final class TargetCommitResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var TargetCommitResult $result */
        $result = $this->resource;

        return $result->toArray();
    }
}
