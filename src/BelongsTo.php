<?php

declare(strict_types=1);

namespace Wispr\Quarry;

/**
 * A relation that points at another entity through a column on this table.
 *
 * The property is null until `with()` fills it. Reading it never queries: that
 * is the whole point of the package, and the reason there is no proxy here.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
final readonly class BelongsTo
{
    /** @param class-string $entity */
    public function __construct(
        public string $entity,
        public string $foreignKey,
    ) {
    }
}
