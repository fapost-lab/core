<?php

declare(strict_types=1);

namespace App\Infrastructure\DataExport\Sections;

use Generator;

/**
 * One entity of the archive: one table, written as one `data/<entity>.jsonl`. A section names the columns it exports
 * and those it deliberately leaves out, so a column nobody classified is a failing test, not a silent leak.
 */
interface ExportSectionInterface
{
    /**
     * The file's stem under `data/`.
     */
    public function entity(): string;

    public function table(): string;

    /**
     * The columns written, in file order.
     *
     * @return list<string>
     */
    public function columns(): array;

    /**
     * The columns of the table that are never written, each with the reason.
     *
     * @return array<string, string>
     */
    public function excludedColumns(): array;

    /**
     * The rows in batches of at most `$chunk`, read by key, each row an array of the exported columns with its JSON
     * columns decoded and its times in ISO 8601 UTC.
     *
     * @return Generator<int, list<array<string, mixed>>>
     */
    public function batches(int $chunk): Generator;
}
