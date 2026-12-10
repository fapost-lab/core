<?php

declare(strict_types=1);

namespace App\Infrastructure\DataExport\Sections;

use Closure;
use Generator;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;

/**
 * A section over one plain table of the tenant's schema, read in batches by its key (a keyset, never an offset, and no
 * long transaction), with an optional row filter. The exported columns are an allow-list: a column added to the table
 * is not exported until the catalog says so.
 */
final readonly class TableSection implements ExportSectionInterface
{
    /**
     * @param  list<string>                  $columns
     * @param  list<string>                  $keys           the columns that order the table and identify a row
     * @param  array<string, string>         $excludedColumns
     * @param  list<string>                  $jsonColumns
     * @param  (Closure(Builder): void)|null $filter
     */
    public function __construct(
        private ConnectionResolverInterface $database,
        private string $entity,
        private string $table,
        private array $columns,
        private array $keys,
        private array $excludedColumns = [],
        private array $jsonColumns = [],
        private ?Closure $filter = null,
    ) {
    }

    public function entity(): string
    {
        return $this->entity;
    }

    public function table(): string
    {
        return $this->table;
    }

    public function columns(): array
    {
        return $this->columns;
    }

    public function excludedColumns(): array
    {
        return $this->excludedColumns;
    }

    public function batches(int $chunk): Generator
    {
        $after  = null;
        $select = array_values(array_unique([...$this->columns, ...$this->keys]));

        do {
            $query = $this->database->connection()->table($this->table)->select($select);

            if (null !== $this->filter) {
                ($this->filter)($query);
            }

            foreach ($this->keys as $key) {
                $query->orderBy($key);
            }

            if (null !== $after) {
                $this->whereAfter($query, $after);
            }

            $rows = $query->limit($chunk)->get()->map(static fn (object $row): array => (array) $row)->all();

            if ([] === $rows) {
                return;
            }

            $last  = end($rows);
            $after = array_map(static fn (string $key): mixed => $last[$key], $this->keys);

            yield array_map(fn (array $row): array => RowNormalizer::normalize($row, $this->columns, $this->jsonColumns), $rows);
        } while (count($rows) === $chunk);
    }

    /**
     * Rows strictly after the cursor in key order: `(a > x) OR (a = x AND b > y) OR …`.
     *
     * @param  list<mixed>  $after
     */
    private function whereAfter(Builder $query, array $after): void
    {
        $query->where(function (Builder $outer) use ($after): void {
            foreach ($this->keys as $index => $key) {
                $outer->orWhere(function (Builder $branch) use ($after, $index, $key): void {
                    for ($i = 0; $i < $index; ++$i) {
                        $branch->where($this->keys[$i], '=', $after[$i]);
                    }

                    $branch->where($key, '>', $after[$index]);
                });
            }
        });
    }
}
