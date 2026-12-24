<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Formats the GET /ocr/capabilities payload verbatim (§3.7A).
 *
 * @property array<string, mixed> $resource
 */
final class CapabilitiesResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return $this->resource;
    }
}
