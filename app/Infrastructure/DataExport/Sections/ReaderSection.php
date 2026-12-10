<?php

declare(strict_types=1);

namespace App\Infrastructure\DataExport\Sections;

use Closure;
use Generator;

/**
 * A section over a table the export must not query itself (the partitioned `conversation_messages` and `flow_logs`):
 * the owning domain reads it through a port, by the table's `id` as a keyset.
 */
final readonly class ReaderSection implements ExportSectionInterface
{
    /**
     * @param  list<string>                                                             $columns
     * @param  array<string, string>                                                    $excludedColumns
     * @param  list<string>                                                             $jsonColumns
     * @param  Closure(list<string>, string|null, int): list<array<string, mixed>>      $read             the port: columns, id after, limit
     */
    public function __construct(
        private string $entity,
        private string $table,
        private array $columns,
        private array $excludedColumns,
        private array $jsonColumns,
        private Closure $read,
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
        $after   = null;
        $columns = array_values(array_unique(['id', ...$this->columns]));

        do {
            $rows = ($this->read)($columns, $after, $chunk);

            if ([] === $rows) {
                return;
            }

            $after = (string) end($rows)['id'];

            yield array_map(fn (array $row): array => RowNormalizer::normalize($row, $this->columns, $this->jsonColumns), $rows);
        } while (count($rows) === $chunk);
    }
}
