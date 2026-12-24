<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Formats scan payloads verbatim to match spec §3.7B.
 *
 * @property array<string, mixed> $resource
 */
final class ScanResource extends JsonResource
{
    public static $wrap = null;

    // Prevent JsonResource::removeMissingValues() from re-indexing numeric page keys (e.g. preview_urls["1"]).
    public bool $preserveKeys = true;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return $this->resource;
    }
}
