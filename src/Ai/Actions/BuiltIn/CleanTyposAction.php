<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai\Actions\BuiltIn;

use Phoenixpev\Anagnosis\Data\AiActionDefinition;
use Phoenixpev\Anagnosis\Enums\ContextScope;

/**
 * Built-in AI action that fixes obvious OCR character misreads without altering factual values.
 *
 * @api
 */
final class CleanTyposAction
{
    public const string KEY = 'clean_typos';

    public function definition(): AiActionDefinition
    {
        return new AiActionDefinition(
            key: self::KEY,
            label: 'Clean OCR typos',
            defaultScope: ContextScope::TextOnly,
            description: 'Fix obvious OCR misreads while preserving original structure and factual values.',
            systemPrompt: 'Fix only obvious OCR recognition typos and spacing errors. Do not invent missing words, alter numbers, dates, or identifiers, or add commentary. Return only the cleaned text.',
            expectsStructuredOutput: false,
        );
    }
}
