<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Ai;

use Phoenixpev\Anagnosis\Contracts\AiProvider;
use Phoenixpev\Anagnosis\Data\AiRequest;
use Phoenixpev\Anagnosis\Data\AiResponse;
use Phoenixpev\Anagnosis\Exceptions\OcrException;

/**
 * Negotiates strict JSON structured output across heterogeneous AI providers.
 *
 * Configures native JSON Schema payloads when `AiProvider::supportsStructuredOutput()`
 * returns true, and otherwise injects explicit fenced-JSON instructions and validates
 * responses strictly with `JSON_THROW_ON_ERROR` plus recursive key/type checks so
 * malformed payloads never cause silent partial corruption.
 *
 * @api
 */
final class StructuredOutputNegotiator
{
    private const int MAX_VALIDATION_DEPTH = 16;

    private const int MAX_JSON_DEPTH = 64;

    /**
     * Prepare an `AiRequest` with provider-appropriate structured output negotiation.
     *
     * @param  array<string, mixed>|null  $schema
     */
    public function negotiateRequest(
        AiRequest $request,
        AiProvider $provider,
        ?array $schema = null,
        string $schemaName = 'structured_output',
        bool $strictAdditionalProperties = true,
        bool $requireAllProperties = false,
    ): AiRequest {
        $resolvedSchema = $schema ?? $request->responseSchema;
        if ($resolvedSchema === null) {
            return $request;
        }

        $normalizedSchema = $this->buildStrictSchema(
            schema: $resolvedSchema,
            strictAdditionalProperties: $strictAdditionalProperties,
            requireAllProperties: $requireAllProperties,
        );

        if ($provider->supportsStructuredOutput()) {
            return new AiRequest(
                prompt: $request->prompt,
                systemPrompt: $request->systemPrompt,
                actionKey: $request->actionKey,
                scope: $request->scope,
                documentText: $request->documentText,
                imagePaths: $request->imagePaths,
                responseSchema: $normalizedSchema,
                temperature: $request->temperature,
                maxOutputTokens: $request->maxOutputTokens,
                stream: $request->stream,
                strippedSensitiveFields: $request->strippedSensitiveFields,
                pseudonymizedCount: $request->pseudonymizedCount,
                metadata: [
                    ...$request->metadata,
                    'structured_output_mode' => 'json_schema',
                    'structured_output_schema_name' => $schemaName,
                ],
            );
        }

        $encodedSchema = json_encode(
            $normalizedSchema,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        $instruction = "Respond with ONLY a single valid JSON object inside a ```json code fence matching this JSON Schema (no prose before or after):\n{$encodedSchema}";
        $systemPrompt = $request->systemPrompt !== null && trim($request->systemPrompt) !== ''
            ? trim($request->systemPrompt)."\n\n".$instruction
            : $instruction;

        return new AiRequest(
            prompt: $request->prompt,
            systemPrompt: $systemPrompt,
            actionKey: $request->actionKey,
            scope: $request->scope,
            documentText: $request->documentText,
            imagePaths: $request->imagePaths,
            responseSchema: null,
            temperature: $request->temperature,
            maxOutputTokens: $request->maxOutputTokens,
            stream: $request->stream,
            strippedSensitiveFields: $request->strippedSensitiveFields,
            pseudonymizedCount: $request->pseudonymizedCount,
            metadata: [
                ...$request->metadata,
                'structured_output_mode' => 'prompt_fence',
                'structured_output_schema_name' => $schemaName,
            ],
        );
    }

    /**
     * Normalize a schema definition into a strict root JSON Schema object.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public function buildStrictSchema(
        array $schema,
        bool $strictAdditionalProperties = true,
        bool $requireAllProperties = false,
    ): array {
        $normalized = $schema;
        $normalized['type'] = 'object';

        $properties = isset($normalized['properties']) && is_array($normalized['properties'])
            ? $this->stringKeyedArray($normalized['properties'])
            : [];
        $normalized['properties'] = $properties;

        if ($strictAdditionalProperties && ! array_key_exists('additionalProperties', $normalized)) {
            $normalized['additionalProperties'] = false;
        }

        if ($requireAllProperties) {
            $normalized['required'] = array_values(array_keys($properties));
        } elseif (isset($normalized['required']) && is_array($normalized['required'])) {
            $required = [];
            foreach ($normalized['required'] as $key) {
                if (is_string($key) && $key !== '') {
                    $required[] = $key;
                }
            }
            $normalized['required'] = array_values(array_unique($required));
        }

        return $normalized;
    }

    /**
     * Parse and strictly validate an AI response or raw text against a JSON Schema.
     *
     * Never returns partial or unvalidated objects; throws `OcrException` (502) on any
     * JSON syntax, root-type, required-key, additional-property, enum, or type mismatch.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     *
     * @throws OcrException
     */
    public function parseAndValidate(AiResponse|string $response, array $schema): array
    {
        if ($response instanceof AiResponse && $response->structuredData !== null) {
            $errors = [];
            $this->validateAssocNode($response->structuredData, $schema, '$', 0, $errors);

            if ($errors !== []) {
                throw new OcrException(
                    message: 'AI response failed structured output schema validation.',
                    errorCode: 'ai_structured_output_invalid',
                    httpStatus: 502,
                    context: ['errors' => $errors],
                );
            }

            return $response->structuredData;
        }

        $rawContent = $response instanceof AiResponse ? $response->content : $response;
        $candidate = $this->extractJsonCandidate($rawContent);

        if ($candidate === '') {
            throw new OcrException(
                message: 'AI response did not contain a JSON payload.',
                errorCode: 'ai_structured_output_invalid',
                httpStatus: 502,
                context: ['reason' => 'empty_payload'],
            );
        }

        try {
            $objectDecoded = json_decode($candidate, false, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
            $assocDecoded = json_decode($candidate, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new OcrException(
                message: 'AI response contained invalid JSON.',
                errorCode: 'ai_structured_output_invalid',
                httpStatus: 502,
                context: ['reason' => 'invalid_json'],
            );
        }

        if (! $objectDecoded instanceof \stdClass || ! is_array($assocDecoded)) {
            throw new OcrException(
                message: 'AI response JSON root must be an object.',
                errorCode: 'ai_structured_output_invalid',
                httpStatus: 502,
                context: ['reason' => 'root_not_object'],
            );
        }

        $errors = [];
        $this->validateRawNode($objectDecoded, $schema, '$', 0, $errors);

        if ($errors !== []) {
            throw new OcrException(
                message: 'AI response failed structured output schema validation.',
                errorCode: 'ai_structured_output_invalid',
                httpStatus: 502,
                context: ['errors' => $errors],
            );
        }

        return $this->stringKeyedArray($assocDecoded);
    }

    /**
     * Validate an already-decoded associative array against a JSON Schema.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    public function validate(array $data, array $schema): array
    {
        $errors = [];
        $this->validateAssocNode($data, $schema, '$', 0, $errors);

        return $errors;
    }

    private function extractJsonCandidate(string $content): string
    {
        $trimmed = trim($content);
        if ($trimmed === '') {
            return '';
        }

        if (preg_match('/```json\s*(.*?)\s*```/is', $trimmed, $matches) === 1) {
            return trim($matches[1]);
        }

        if (preg_match('/```\s*(.*?)\s*```/s', $trimmed, $matches) === 1) {
            return trim($matches[1]);
        }

        return $trimmed;
    }

    /**
     * Validate a `stdClass`-preserving decoded JSON node so `{}` and `[]` remain distinct.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $errors
     */
    private function validateRawNode(mixed $value, array $schema, string $path, int $depth, array &$errors): void
    {
        if ($depth > self::MAX_VALIDATION_DEPTH) {
            $errors[] = "{$path} exceeds maximum nesting depth.";

            return;
        }

        if (! $this->matchesDeclaredTypes($value, $schema['type'] ?? null, preserveObjects: true)) {
            $errors[] = "{$path} has an unexpected type.";

            return;
        }

        if (isset($schema['enum']) && is_array($schema['enum']) && ! $this->inEnum($value, $schema['enum'])) {
            $errors[] = "{$path} is not in the allowed enum values.";
        }

        if ($value instanceof \stdClass) {
            $props = get_object_vars($value);
            $this->validateObjectMembers($props, $schema, $path, $depth, preserveObjects: true, errors: $errors);

            return;
        }

        if (is_array($value) && isset($schema['items']) && is_array($schema['items'])) {
            $itemSchema = $this->stringKeyedArray($schema['items']);
            foreach ($value as $index => $item) {
                $this->validateRawNode($item, $itemSchema, "{$path}[{$index}]", $depth + 1, $errors);
            }
        }
    }

    /**
     * Validate an associative-array node (e.g. `AiResponse::$structuredData`).
     *
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $errors
     */
    private function validateAssocNode(mixed $value, array $schema, string $path, int $depth, array &$errors): void
    {
        if ($depth > self::MAX_VALIDATION_DEPTH) {
            $errors[] = "{$path} exceeds maximum nesting depth.";

            return;
        }

        if (! $this->matchesDeclaredTypes($value, $schema['type'] ?? null, preserveObjects: false)) {
            $errors[] = "{$path} has an unexpected type.";

            return;
        }

        if (isset($schema['enum']) && is_array($schema['enum']) && ! $this->inEnum($value, $schema['enum'])) {
            $errors[] = "{$path} is not in the allowed enum values.";
        }

        if (is_array($value)) {
            $expectsObject = $this->schemaAllowsType($schema['type'] ?? null, 'object')
                && (! array_is_list($value) || ($value === [] && ! $this->schemaAllowsType($schema['type'] ?? null, 'array')));

            if ($expectsObject) {
                $this->validateObjectMembers($this->stringKeyedArray($value), $schema, $path, $depth, preserveObjects: false, errors: $errors);

                return;
            }

            if (array_is_list($value) && isset($schema['items']) && is_array($schema['items'])) {
                $itemSchema = $this->stringKeyedArray($schema['items']);
                foreach ($value as $index => $item) {
                    $this->validateAssocNode($item, $itemSchema, "{$path}[{$index}]", $depth + 1, $errors);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $members
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $errors
     */
    private function validateObjectMembers(
        array $members,
        array $schema,
        string $path,
        int $depth,
        bool $preserveObjects,
        array &$errors,
    ): void {
        $properties = isset($schema['properties']) && is_array($schema['properties'])
            ? $this->stringKeyedArray($schema['properties'])
            : null;

        if (isset($schema['required']) && is_array($schema['required'])) {
            foreach ($schema['required'] as $requiredKey) {
                if (is_string($requiredKey) && ! array_key_exists($requiredKey, $members)) {
                    $errors[] = "{$path}.{$requiredKey} is required.";
                }
            }
        }

        $allowAdditional = $schema['additionalProperties'] ?? true;
        if ($allowAdditional === false && $properties !== null) {
            foreach (array_keys($members) as $key) {
                if (! array_key_exists($key, $properties)) {
                    $errors[] = "{$path}.{$key} is not allowed.";
                }
            }
        }

        if ($properties === null) {
            return;
        }

        foreach ($properties as $key => $rawPropertySchema) {
            if (! array_key_exists($key, $members) || ! is_array($rawPropertySchema)) {
                continue;
            }

            $propertySchema = $this->stringKeyedArray($rawPropertySchema);
            if ($preserveObjects) {
                $this->validateRawNode($members[$key], $propertySchema, "{$path}.{$key}", $depth + 1, $errors);
            } else {
                $this->validateAssocNode($members[$key], $propertySchema, "{$path}.{$key}", $depth + 1, $errors);
            }
        }
    }

    private function matchesDeclaredTypes(mixed $value, mixed $declaredType, bool $preserveObjects): bool
    {
        if ($declaredType === null) {
            return true;
        }

        $allowedTypes = [];
        if (is_string($declaredType)) {
            $allowedTypes[] = $declaredType;
        } elseif (is_array($declaredType)) {
            foreach ($declaredType as $entry) {
                if (is_string($entry)) {
                    $allowedTypes[] = $entry;
                }
            }
        }

        if ($allowedTypes === []) {
            return true;
        }

        foreach ($allowedTypes as $type) {
            if ($this->matchesSingleType($value, $type, $preserveObjects)) {
                return true;
            }
        }

        return false;
    }

    private function matchesSingleType(mixed $value, string $type, bool $preserveObjects): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => (is_int($value) || is_float($value)) && is_finite((float) $value),
            'boolean' => is_bool($value),
            'null' => $value === null,
            'array' => is_array($value) && array_is_list($value),
            'object' => $preserveObjects
                ? $value instanceof \stdClass
                : (is_array($value) && ($value === [] || ! array_is_list($value))),
            default => false,
        };
    }

    private function schemaAllowsType(mixed $declaredType, string $targetType): bool
    {
        if (is_string($declaredType)) {
            return $declaredType === $targetType;
        }

        if (is_array($declaredType)) {
            return in_array($targetType, $declaredType, true);
        }

        return true;
    }

    /**
     * @param  list<mixed>|array<array-key, mixed>  $enum
     */
    private function inEnum(mixed $value, array $enum): bool
    {
        foreach ($enum as $allowed) {
            if ($value === $allowed) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private function stringKeyedArray(array $input): array
    {
        $result = [];
        foreach ($input as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
