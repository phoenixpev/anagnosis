<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai\Actions\BuiltIn;

use Phoenixpev\Anagnosis\Data\AiActionDefinition;
use Phoenixpev\Anagnosis\Enums\ContextScope;

/**
 * Built-in AI action that extracts structured JSON fields grounded strictly in document text.
 *
 * @api
 */
final class ExtractStructuredAction
{
    public const string KEY = 'extract_structured';

    public function definition(): AiActionDefinition
    {
        return new AiActionDefinition(
            key: self::KEY,
            label: 'Extract structured fields',
            defaultScope: ContextScope::TextOnly,
            description: 'Extract requested fields as valid JSON using only facts present in the scanned document.',
            systemPrompt: 'Extract the requested fields as a valid JSON object using only values explicitly present in the provided document text. Set unavailable fields to null and do not include extra commentary.',
            expectsStructuredOutput: true,
        );
    }
}
