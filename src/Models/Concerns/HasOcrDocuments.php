<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Models\Concerns;

use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Phoenixpev\Anagnosis\Models\OcrDocument;

/**
 * Adds polymorphic OCR document relationships to any host Eloquent model.
 *
 * `OcrDocument::getConnectionName()` resolves `config('ocr.database.connection')`
 * automatically so cross-connection setups work without overriding relations.
 *
 * @api
 */
trait HasOcrDocuments
{
    /**
     * All OCR documents attached to this model via the `ocrable` morph relation.
     *
     * @return MorphMany<OcrDocument, $this>
     */
    public function ocrDocuments(): MorphMany
    {
        return $this->morphMany(OcrDocument::class, 'ocrable');
    }

    /**
     * Most recently created OCR document attached to this model.
     *
     * @return MorphOne<OcrDocument, $this>
     */
    public function latestOcrDocument(): MorphOne
    {
        return $this->morphOne(OcrDocument::class, 'ocrable')->latestOfMany(['created_at', 'id']);
    }
}
