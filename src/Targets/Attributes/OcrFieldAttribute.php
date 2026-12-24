<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\Attributes;

use Attribute;

/**
 * Property-level PHP 8 attribute declaring OCR mapping metadata for an Eloquent model field.
 *
 * May be imported with an alias as `#[OcrField(...)]`:
 * `use Phoenixpev\Anagnosis\Targets\Attributes\OcrFieldAttribute as OcrField;`
 *
 * @api
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class OcrFieldAttribute
{
    /**
     * @param  list<mixed>  $rules
     */
    public function __construct(
        public string $type = 'string',
        public ?string $label = null,
        public ?bool $nullable = null,
        public bool $required = false,
        public bool $sensitive = false,
        public bool $pii = false,
        public array $rules = [],
        public mixed $default = null,
        public ?string $format = null,
    ) {}
}
