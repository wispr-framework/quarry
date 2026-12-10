<?php

declare(strict_types=1);

namespace Wispr\Quarry;

/**
 * What a class says about its table, read once from reflection.
 *
 * There is no discovery at runtime and no configuration file: the attributes on
 * the class are the mapping, and a property without an attribute is a column
 * named in snake_case.
 */
final class Metadata
{
    /** @var array<class-string, self> */
    private static array $cache = [];

    /**
     * @param array<string, string>             $columns   property => column
     * @param array<string, array{entity: class-string, foreignKey: string, kind: 'belongsTo'|'hasMany', fkProperty?: string}> $relations
     * @param array<string, string>             $types     property => scalar type
     */
    private function __construct(
        public readonly string $class,
        public readonly string $table,
        public readonly string $idColumn,
        public readonly string $idProperty,
        public readonly array $columns,
        public readonly array $relations,
        public readonly array $types,
    ) {
    }

    /** @param class-string $class */
    public static function of(string $class): self
    {
        if (isset(self::$cache[$class])) {
            return self::$cache[$class];
        }

        $reflection = new \ReflectionClass($class);
        $attributes = $reflection->getAttributes(Entity::class);

        if ($attributes === []) {
            throw new OrmError(
                'E_ORM_NOT_ENTITY',
                "{$class} is not an entity.",
                'Add #[Entity("table_name")] to the class.',
            );
        }

        $table = self::identifier($attributes[0]->newInstance()->table);
        $columns = [];
        $relations = [];
        $types = [];
        $idColumn = null;
        $idProperty = '';

        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            $property = $parameter->getName();
            $type = $parameter->getType();
            $types[$property] = $type instanceof \ReflectionNamedType ? $type->getName() : 'mixed';

            foreach ($parameter->getAttributes(BelongsTo::class) as $attribute) {
                $relation = $attribute->newInstance();
                $relations[$property] = [
                    'entity' => $relation->entity,
                    'foreignKey' => self::identifier($relation->foreignKey),
                    'kind' => 'belongsTo',
                ];

                continue 2;
            }

            foreach ($parameter->getAttributes(HasMany::class) as $attribute) {
                $relation = $attribute->newInstance();
                $relations[$property] = [
                    'entity' => $relation->entity,
                    'foreignKey' => self::identifier($relation->foreignKey),
                    'kind' => 'hasMany',
                ];

                continue 2;
            }

            foreach ($parameter->getAttributes(Id::class) as $attribute) {
                $idColumn = self::identifier($attribute->newInstance()->column ?? self::snake($property));
                // The id is also a column: find(), where('id') and orderBy('id')
                // must resolve it like any other property.
                $columns[$property] = $idColumn;
                $idProperty = $property;

                continue 2;
            }

            foreach ($parameter->getAttributes(Column::class) as $attribute) {
                $columns[$property] = self::identifier($attribute->newInstance()->name ?? self::snake($property));

                continue 2;
            }

            $columns[$property] = self::snake($property);
        }

        if ($idColumn === null) {
            throw new OrmError(
                'E_ORM_NO_ID',
                "{$class} has no #[Id] property.",
                'Mark the primary key with #[Id].',
            );
        }

        // A relation property holds the object (or null until `with()`); the
        // foreign key lives in its own column property, so the value is visible
        // even when the relation is not loaded.
        foreach ($relations as $property => $relation) {
            if ($relation['kind'] !== 'belongsTo') {
                continue;
            }

            $fkProperty = array_search($relation['foreignKey'], $columns, true);

            if ($fkProperty === false) {
                throw new OrmError(
                    'E_ORM_FK_PROPERTY',
                    "{$class} declares #[BelongsTo(..., '{$relation['foreignKey']}')] on {$property} "
                    . 'but no property maps to that column.',
                    'Add the foreign key as its own property, for example #[Column(\'event_id\')] public ?int $eventId.',
                );
            }

            $relations[$property]['fkProperty'] = (string) $fkProperty;
        }

        return self::$cache[$class] = new self($class, $table, $idColumn, $idProperty, $columns, $relations, $types);
    }

    /**
     * The property backing a relation, or null when the name is not a relation.
     *
     * @return array{entity: class-string, foreignKey: string, kind: 'belongsTo'|'hasMany', fkProperty?: string}|null
     */
    public function relation(string $name): ?array
    {
        return $this->relations[$name] ?? null;
    }

    /** The column behind a property, for an equality filter. */
    public function column(string $property): string
    {
        if (isset($this->columns[$property])) {
            return $this->columns[$property];
        }

        if (isset($this->relations[$property])) {
            return $this->relations[$property]['foreignKey'];
        }

        throw new OrmError(
            'E_ORM_UNKNOWN_COLUMN',
            "{$this->class} has no property {$property}.",
            'Use a property name from the entity, not a column name.',
        );
    }

    /** Table and column names come from code, but a typo must not become SQL. */
    public static function identifier(string $name): string
    {
        if (preg_match('/^[a-z_][a-z0-9_]*$/i', $name) !== 1) {
            throw new OrmError(
                'E_ORM_BAD_IDENTIFIER',
                "Invalid SQL identifier: {$name}.",
                'Use letters, digits and underscores only.',
            );
        }

        return $name;
    }

    public static function snake(string $name): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
    }
}
