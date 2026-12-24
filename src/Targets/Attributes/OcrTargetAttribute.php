<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Targets\Attributes;

use Attribute;

/**
 * Class-level PHP 8 attribute declaring OCR target metadata on an Eloquent model.
 *
 * @api
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class OcrTargetAttribute
{
    public function __construct(
        public ?string $key = null,
        public ?string $label = null,
        public string|bool|null $authorize = null,
        public ?string $description = null,
    ) {}
}
