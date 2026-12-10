<?php

declare(strict_types=1);

namespace Wispr\Quarry;

/**
 * A query you can read: the SELECT is built here, and `with()` is a second
 * statement you asked for — never a lazy load.
 */
final class Query
{
    /** @var list<string> */
    private array $with = [];

    /** @var list<array{column: string, value: mixed}> */
    private array $wheres = [];

    /** @var list<array{column: string, direction: string}> */
    private array $orders = [];

    private ?int $limit = null;
    private ?int $offset = null;

    public function __construct(
        private readonly \PDO $pdo,
        private readonly Metadata $metadata,
    ) {
    }

    public function with(string ...$relations): self
    {
        foreach ($relations as $relation) {
            if ($this->metadata->relation($relation) === null) {
                throw new OrmError(
                    'E_ORM_UNKNOWN_RELATION',
                    "{$this->metadata->class} has no relation {$relation}.",
                    'Use a property marked with #[BelongsTo].',
                );
            }

            $this->with[] = $relation;
        }

        return $this;
    }

    public function where(string $property, mixed $value): self
    {
        $this->wheres[] = ['column' => $this->metadata->column($property), 'value' => $value];

        return $this;
    }

    public function orderBy(string $property, string $direction = 'asc'): self
    {
        $direction = strtolower($direction);

        if (!in_array($direction, ['asc', 'desc'], true)) {
            throw new OrmError('E_ORM_BAD_ORDER', "Unknown order direction: {$direction}.");
        }

        $this->orders[] = ['column' => $this->metadata->column($property), 'direction' => strtoupper($direction)];

        return $this;
    }

    public function limit(int $limit): self
    {
        $this->limit = max(0, $limit);

        return $this;
    }

    public function offset(int $offset): self
    {
        $this->offset = max(0, $offset);

        return $this;
    }

    /** @return list<object> */
    public function get(): array
    {
        $sql = 'SELECT * FROM ' . $this->metadata->table;
        $parameters = [];

        if ($this->wheres !== []) {
            $conditions = [];

            foreach ($this->wheres as $i => $where) {
                $conditions[] = "{$where['column']} = :w{$i}";
                $parameters["w{$i}"] = $where['value'];
            }

            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        if ($this->orders !== []) {
            $sql .= ' ORDER BY ' . implode(', ', array_map(
                static fn (array $order): string => "{$order['column']} {$order['direction']}",
                $this->orders,
            ));
        }

        if ($this->limit !== null) {
            $sql .= ' LIMIT ' . $this->limit;
        }

        if ($this->offset !== null) {
            $sql .= ' OFFSET ' . $this->offset;
        }

        $statement = $this->pdo->prepare($sql);

        if ($statement === false || !$statement->execute($parameters)) {
            throw new OrmError('E_ORM_QUERY', 'The query failed: ' . implode(' ', $this->pdo->errorInfo()));
        }

        $entities = [];

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $entities[] = Mapper::hydrate($this->metadata, $row);
        }

        foreach ($this->with as $relation) {
            $entities = $this->load($relation, $entities);
        }

        return $entities;
    }

    public function first(): ?object
    {
        return $this->limit(1)->get()[0] ?? null;
    }

    public function count(): int
    {
        $sql = 'SELECT COUNT(*) FROM ' . $this->metadata->table;

        if ($this->wheres !== []) {
            $conditions = [];

            foreach ($this->wheres as $where) {
                $conditions[] = "{$where['column']} = :w_" . $where['column'];
            }

            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $statement = $this->pdo->prepare($sql);

        if ($statement === false) {
            throw new OrmError('E_ORM_QUERY', 'The count could not be prepared.');
        }

        foreach ($this->wheres as $where) {
            $statement->bindValue('w_' . $where['column'], $where['value']);
        }

        $statement->execute();

        return (int) $statement->fetchColumn();
    }

    /**
     * One extra query for the whole page, never one per row.
     *
     * @param list<object> $entities
     * @return list<object>
     */
    private function load(string $relation, array $entities): array
    {
        $definition = $this->metadata->relation($relation);

        if ($definition === null || $entities === []) {
            return $entities;
        }

        return $definition['kind'] === 'hasMany'
            ? $this->loadMany($relation, $definition, $entities)
            : $this->loadOne($relation, $definition, $entities);
    }

    /**
     * The target rows carry the foreign key: one query for every parent, then a
     * group by, so twenty events cost two queries rather than twenty-one.
     *
     * @param array{entity: class-string, foreignKey: string, kind: 'belongsTo'|'hasMany', fkProperty?: string} $definition
     * @param list<object> $entities
     * @return list<object>
     */
    private function loadMany(string $relation, array $definition, array $entities): array
    {
        $target = Metadata::of($definition['entity']);
        $fkProperty = array_search($definition['foreignKey'], $target->columns, true);

        if ($fkProperty === false) {
            throw new OrmError(
                'E_ORM_FK_PROPERTY',
                "{$target->class} does not expose {$definition['foreignKey']} as a property, "
                . "so HasMany({$relation}) cannot group its rows.",
                'Add the foreign key as a property of the target entity.',
            );
        }

        $ids = [];

        foreach ($entities as $entity) {
            $ids[] = $entity->{$this->metadata->idProperty};
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $statement = $this->pdo->prepare(
            "SELECT * FROM {$target->table} WHERE {$definition['foreignKey']} IN ({$placeholders})",
        );

        if ($statement === false || !$statement->execute(array_values(array_unique($ids)))) {
            throw new OrmError('E_ORM_QUERY', "The {$relation} relation could not be loaded.");
        }

        $grouped = [];

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $object = Mapper::hydrate($target, $row);
            $grouped[$object->{$fkProperty}][] = $object;
        }

        $result = [];

        foreach ($entities as $entity) {
            $key = $entity->{$this->metadata->idProperty};
            $result[] = Mapper::rehydrate($this->metadata, $entity, [
                $relation => $grouped[$key] ?? [],
            ]);
        }

        return $result;
    }

    /**
     * @param array{entity: class-string, foreignKey: string, kind: 'belongsTo'|'hasMany', fkProperty?: string} $definition
     * @param list<object> $entities
     * @return list<object>
     */
    private function loadOne(string $relation, array $definition, array $entities): array
    {
        $fkProperty = $definition['fkProperty'] ?? throw new OrmError('E_ORM_FK_PROPERTY', 'A belongsTo relation has no foreign key property.');
        $ids = [];

        foreach ($entities as $entity) {
            $key = $entity->{$fkProperty};

            if ($key !== null) {
                $ids[] = $key;
            }
        }

        if ($ids === []) {
            return $entities;
        }

        $target = Metadata::of($definition['entity']);
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $statement = $this->pdo->prepare(
            "SELECT * FROM {$target->table} WHERE {$target->idColumn} IN ({$placeholders})",
        );

        if ($statement === false || !$statement->execute(array_values(array_unique($ids)))) {
            throw new OrmError('E_ORM_QUERY', "The {$relation} relation could not be loaded.");
        }

        $loaded = [];

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $object = Mapper::hydrate($target, $row);
            $loaded[$object->{$target->idProperty}] = $object;
        }

        $result = [];

        foreach ($entities as $entity) {
            $key = $entity->{$fkProperty};
            $result[] = Mapper::rehydrate($this->metadata, $entity, [
                $relation => $key === null ? null : ($loaded[$key] ?? null),
            ]);
        }

        return $result;
    }
}
