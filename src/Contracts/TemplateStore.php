<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Contracts;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Phoenixpev\Anagnosis\Data\OcrTemplateData;

/**
 * Contract for deterministic OCR template storage backends (`database`, `json_files`, custom).
 *
 * @api
 */
interface TemplateStore
{
    /**
     * Return active templates visible to the given owner (including global templates).
     *
     * @return Collection<int, OcrTemplateData>
     */
    public function activeFor(?Model $owner = null): Collection;

    public function find(string $idOrSlug, ?Model $owner = null): ?OcrTemplateData;

    public function save(OcrTemplateData $template, ?Model $owner = null): OcrTemplateData;

    public function delete(string $idOrSlug, ?Model $owner = null): void;
}
