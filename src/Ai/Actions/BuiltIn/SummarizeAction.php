<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai\Actions\BuiltIn;

use Phoenixpev\Anagnosis\Data\AiActionDefinition;
use Phoenixpev\Anagnosis\Enums\ContextScope;

/**
 * Built-in AI action that summarizes scanned document text concisely.
 *
 * @api
 */
final class SummarizeAction
{
    public const string KEY = 'summarize';

    public function definition(): AiActionDefinition
    {
        return new AiActionDefinition(
            key: self::KEY,
            label: 'Summarize document',
            defaultScope: ContextScope::TextOnly,
            description: 'Produce a concise factual summary using only text present in the scanned document.',
            systemPrompt: 'Summarize the provided document text concisely in plain bullet points using only facts present in the text. Do not speculate or invent details.',
            expectsStructuredOutput: false,
        );
    }
}
