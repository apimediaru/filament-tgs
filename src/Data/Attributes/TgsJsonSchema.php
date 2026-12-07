<?php

declare(strict_types=1);

namespace ApiMedia\Tgs\Data\Attributes;

use Attribute;

/** String constraints that cannot be inferred from a DTO property type. */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class TgsJsonSchema
{
    public function __construct(public ?string $format = null, public ?string $pattern = null) {}
}
