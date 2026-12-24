<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;
use Phoenixpev\Anagnosis\Data\OcrWarning;

/**
 * Formats OcrTemplateData payloads cleanly without envelope wrapping.
 */
final class TemplateResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @param  list<OcrWarning>  $warnings
     */
    public function __construct(
        OcrTemplateData $resource,
        private readonly array $warnings = [],
    ) {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var OcrTemplateData $template */
        $template = $this->resource;
        $payload = $template->toArray();

        if ($this->warnings !== []) {
            $payload['warnings'] = array_map(
                static fn (OcrWarning $warning): array => $warning->toArray(),
                $this->warnings,
            );
        }

        return $payload;
    }
}
