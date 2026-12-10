<?php

declare(strict_types=1);

namespace Wispr\Quarry;

/** Turns rows into objects and back into objects. No state, no cache. */
final class Mapper
{
    /** @param array<string, mixed> $row a row keyed by column name */
    public static function hydrate(Metadata $metadata, array $row): object
    {
        $arguments = [];

        foreach ($metadata->columns as $property => $column) {
            $arguments[$property] = self::cast($metadata->types[$property], $row[$column] ?? null);
        }

        foreach ($metadata->relations as $property => $relation) {
            // Not loaded yet: a to-one relation is null, a to-many is empty.
            // Neither is a lazy handle that queries later.
            $arguments[$property] = $relation['kind'] === 'hasMany' ? [] : null;
        }

        try {
            return new ($metadata->class)(...$arguments);
        } catch (\TypeError $e) {
            throw new OrmError(
                'E_ORM_HYDRATE',
                'A row cannot be mapped onto ' . $metadata->class . ': ' . $e->getMessage(),
                'Check that the column types match the property types.',
            );
        }
    }

    /**
     * A readonly entity cannot be mutated: attaching a relation means building a
     * new object with the same values and one property changed.
     *
     * @param array<string, mixed> $changes
     */
    public static function rehydrate(Metadata $metadata, object $entity, array $changes): object
    {
        $arguments = [];

        foreach ($metadata->columns as $property => $_) {
            $arguments[$property] = $entity->{$property};
        }

        foreach ($metadata->relations as $property => $_) {
            $arguments[$property] = $changes[$property] ?? $entity->{$property};
        }

        return new ($metadata->class)(...$arguments);
    }

    private static function cast(string $type, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'int' => (int) $value,
            'float' => (float) $value,
            'bool' => (bool) $value,
            'string' => (string) $value,
            default => $value,
        };
    }
}
