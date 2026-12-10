<?php

declare(strict_types=1);

namespace App\Infrastructure\DataExport\Sections;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Turns a database row into the shape the archive documents: JSON columns as objects rather than strings, columns
 * named `*_at` as ISO 8601 UTC, flags named `is_*` as booleans. Everything else is written as the database holds it.
 */
final class RowNormalizer
{
    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>          $columns      the columns to keep, in order
     * @param  list<string>          $jsonColumns
     *
     * @return array<string, mixed>
     */
    public static function normalize(array $row, array $columns, array $jsonColumns): array
    {
        $out = [];

        foreach ($columns as $column) {
            $value = $row[$column] ?? null;

            if (in_array($column, $jsonColumns, true) && is_string($value)) {
                $decoded = json_decode($value, false);
                $value   = null === $decoded && 'null' !== mb_strtolower(mb_trim($value)) ? $value : $decoded;
            } elseif (is_string($value) && str_ends_with($column, '_at')) {
                $value = self::time($value);
            } elseif (is_int($value) && str_starts_with($column, 'is_') && (0 === $value || 1 === $value)) {
                $value = 1 === $value;
            }

            $out[$column] = $value;
        }

        return $out;
    }

    private static function time(string $value): string
    {
        if (1 !== preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/', $value)) {
            return $value;
        }

        try {
            return CarbonImmutable::parse($value, 'UTC')->utc()->toIso8601ZuluString();
        } catch (Throwable) {
            return $value;
        }
    }
}
