<?php

declare(strict_types=1);

namespace Wispr\Quarry;

/** Marks a class as a table. The class is the mapping: no base class, no magic. */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Entity
{
    public function __construct(public string $table)
    {
    }
}
