<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai\Actions\BuiltIn;

use Phoenixpev\Anagnosis\Data\AiActionDefinition;
use Phoenixpev\Anagnosis\Enums\ContextScope;

/**
 * Built-in AI action that translates scanned document text while preserving numeric tokens.
 *
 * @api
 */
final class TranslateAction
{
    public const string KEY = 'translate';

    public function definition(): AiActionDefinition
    {
        return new AiActionDefinition(
            key: self::KEY,
            label: 'Translate text',
            defaultScope: ContextScope::TextOnly,
            description: 'Translate the scanned text while preserving numbers, dates, codes, and layout.',
            systemPrompt: 'Translate the provided document text into the requested language while preserving numbers, dates, identifiers, currency symbols, and line structure accurately. Return only the translation.',
            expectsStructuredOutput: false,
        );
    }
}
