<?php

declare(strict_types=1);

namespace Wispr\Quarry;

/**
 * The other direction: the rows that point at this one.
 *
 * `BelongsTo` answers "which event holds this gift"; `HasMany` answers "which
 * gifts are in this event". Both load by name, in one query, and both are empty
 * until `with()` fills them.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
final readonly class HasMany
{
    /** @param class-string $entity */
    public function __construct(
        public string $entity,
        public string $foreignKey,
    ) {
    }
}
