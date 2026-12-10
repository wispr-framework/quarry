<?php

declare(strict_types=1);

namespace Wispr\Quarry;

/** The primary key. Defaults to the property name, snake_cased. */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
final readonly class Id
{
    public function __construct(public ?string $column = null)
    {
    }
}
