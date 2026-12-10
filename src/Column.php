<?php

declare(strict_types=1);

namespace Wispr\Quarry;

/** A column whose name differs from the property. Defaults to snake_case. */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
final readonly class Column
{
    public function __construct(public ?string $name = null)
    {
    }
}
