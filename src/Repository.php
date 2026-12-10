<?php

declare(strict_types=1);

namespace Wispr\Quarry;

/**
 * Where you go to get rows. It never guesses: reads map to entities, writes take
 * an explicit array, and nothing is saved behind your back.
 */
final class Repository
{
    /** Depth of nested transactions, so a nested call becomes a savepoint. */
    private int $depth = 0;

    /** @param class-string $class */
    public function __construct(
        private readonly \PDO $pdo,
        private readonly string $class,
    ) {
    }

    public function query(): Query
    {
        return new Query($this->pdo, Metadata::of($this->class));
    }

    public function all(): Query
    {
        return $this->query();
    }

    public function find(int|string $id): ?object
    {
        return $this->query()->where('id', $id)->first();
    }

    /**
     * Atomic work, with the writes you actually wrote.
     *
     * This is the answer to "why no cascade": a graph is saved by naming each
     * row, inside one transaction, with the order you chose. A nested call
     * becomes a savepoint, so a failing step does not lose the outer work.
     */
    public function transaction(callable $work): mixed
    {
        $nested = $this->pdo->inTransaction();
        $savepoint = 'quarry_' . ++$this->depth;

        if ($nested) {
            $this->pdo->exec("SAVEPOINT {$savepoint}");
        } else {
            $this->pdo->beginTransaction();
        }

        try {
            $result = $work();

            if ($nested) {
                $this->pdo->exec("RELEASE SAVEPOINT {$savepoint}");
            } else {
                $this->pdo->commit();
            }

            return $result;
        } catch (\Throwable $e) {
            if ($nested) {
                $this->pdo->exec("ROLLBACK TO SAVEPOINT {$savepoint}");
            } else {
                $this->pdo->rollBack();
            }

            throw $e;
        } finally {
            $this->depth--;
        }
    }

    /**
     * One INSERT for many rows that share the same columns.
     *
     * @param list<array<string, mixed>> $rows
     * @return int the number of rows written
     */
    public function insertMany(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        $metadata = Metadata::of($this->class);
        $properties = array_keys($rows[0]);
        $columns = [];

        foreach ($properties as $property) {
            $columns[] = $metadata->column((string) $property);
        }

        $groups = [];
        $parameters = [];

        foreach ($rows as $index => $row) {
            if (array_keys($row) !== $properties) {
                throw new OrmError(
                    'E_ORM_UNEVEN_ROWS',
                    'Every row of insertMany() must have the same columns.',
                    'Fill the missing keys with null rather than leaving them out.',
                );
            }

            $placeholders = [];

            foreach ($properties as $property) {
                $name = 'v' . $index . '_' . $property;
                $placeholders[] = ':' . $name;
                $parameters[$name] = $row[$property];
            }

            $groups[] = '(' . implode(', ', $placeholders) . ')';
        }

        $statement = $this->pdo->prepare(sprintf(
            'INSERT INTO %s (%s) VALUES %s',
            $metadata->table,
            implode(', ', $columns),
            implode(', ', $groups),
        ));

        if ($statement === false || !$statement->execute($parameters)) {
            throw new OrmError('E_ORM_INSERT', 'The insert failed: ' . implode(' ', $this->pdo->errorInfo()));
        }

        return count($rows);
    }

    /**
     * A parent and its children, in one transaction you declared.
     *
     * The relation name in `$children` is the declaration: the package fills the
     * foreign key because you named the relation, not because it guessed one.
     * Every relation is checked before anything is written. Anything more
     * complex goes back to transaction().
     *
     * @param array<string, mixed> $values property => value
     * @param array<string, list<array<string, mixed>>> $children relation => rows
     */
    public function insertWith(array $values, array $children = []): int
    {
        $metadata = Metadata::of($this->class);
        $resolved = [];

        foreach ($children as $relation => $rows) {
            $definition = $metadata->relation((string) $relation);

            if ($definition === null || $definition['kind'] !== 'hasMany') {
                throw new OrmError(
                    'E_ORM_UNKNOWN_RELATION',
                    "{$metadata->class} has no HasMany relation {$relation}.",
                    "Declare it with #[HasMany(Target::class, 'foreign_key')] on the parent.",
                );
            }

            $resolved[(string) $relation] = [
                'entity' => $definition['entity'],
                'property' => $this->fkProperty($definition['entity'], $definition['foreignKey']),
            ];
        }

        return $this->transaction(function () use ($children, $resolved, $values): int {
            $id = $this->insert($values);

            foreach ($resolved as $relation => $definition) {
                $prepared = [];

                foreach ($children[$relation] as $row) {
                    // The foreign key is ours to fill: naming the relation is
                    // what asked for it, so a stale value is replaced.
                    $row[$definition['property']] = $id;
                    $prepared[] = $row;
                }

                (new self($this->pdo, $definition['entity']))->insertMany($prepared);
            }

            return $id;
        });
    }

    /**
     * The property on the child that holds the foreign key, for the caller.
     *
     * @param class-string $class
     */
    private function fkProperty(string $class, string $column): string
    {
        $property = array_search($column, Metadata::of($class)->columns, true);

        if ($property === false) {
            throw new OrmError(
                'E_ORM_FK_PROPERTY',
                "{$class} does not expose {$column} as a property.",
                'Add the foreign key as a property of the target entity.',
            );
        }

        return (string) $property;
    }

    /** @param array<string, mixed> $values property => value */
    public function insert(array $values): int
    {
        $metadata = Metadata::of($this->class);

        if ($values === []) {
            throw new OrmError('E_ORM_EMPTY_INSERT', 'Nothing to insert.');
        }

        $columns = [];
        $placeholders = [];
        $parameters = [];

        foreach ($values as $property => $value) {
            $column = $metadata->column((string) $property);
            $columns[] = $column;
            $placeholders[] = ':' . $column;
            $parameters[$column] = $value;
        }

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $metadata->table,
            implode(', ', $columns),
            implode(', ', $placeholders),
        );

        $statement = $this->pdo->prepare($sql);

        if ($statement === false || !$statement->execute($parameters)) {
            throw new OrmError('E_ORM_INSERT', 'The insert failed: ' . implode(' ', $this->pdo->errorInfo()));
        }

        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string, mixed> $values property => value */
    public function update(int|string $id, array $values): int
    {
        $metadata = Metadata::of($this->class);

        if ($values === []) {
            return 0;
        }

        $assignments = [];
        $parameters = ['id' => $id];

        foreach ($values as $property => $value) {
            $column = $metadata->column((string) $property);
            $assignments[] = "{$column} = :{$column}";
            $parameters[$column] = $value;
        }

        $statement = $this->pdo->prepare(sprintf(
            'UPDATE %s SET %s WHERE %s = :id',
            $metadata->table,
            implode(', ', $assignments),
            $metadata->idColumn,
        ));

        if ($statement === false || !$statement->execute($parameters)) {
            throw new OrmError('E_ORM_UPDATE', 'The update failed: ' . implode(' ', $this->pdo->errorInfo()));
        }

        return $statement->rowCount();
    }

    public function delete(int|string $id): int
    {
        $metadata = Metadata::of($this->class);
        $statement = $this->pdo->prepare(
            "DELETE FROM {$metadata->table} WHERE {$metadata->idColumn} = :id",
        );

        if ($statement === false || !$statement->execute(['id' => $id])) {
            throw new OrmError('E_ORM_DELETE', 'The delete failed: ' . implode(' ', $this->pdo->errorInfo()));
        }

        return $statement->rowCount();
    }
}
