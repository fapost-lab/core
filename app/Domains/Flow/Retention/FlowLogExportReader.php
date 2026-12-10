<?php

declare(strict_types=1);

namespace App\Domains\Flow\Retention;

use App\Domains\Flow\Contracts\FlowLogExportReaderInterface;
use Illuminate\Database\ConnectionResolverInterface;
use InvalidArgumentException;

/**
 * Reads `flow_logs` for the workspace export: one query over the partitioned root by the log id, a page at a time. The
 * export is not a snapshot, so no transaction is held between pages and the retention's partition drops are not held
 * back.
 */
final readonly class FlowLogExportReader implements FlowLogExportReaderInterface
{
    /** @var list<string> */
    private const array COLUMNS = [
        'id', 'session_id', 'node_id', 'node_type', 'node_version', 'status', 'source_handle', 'state_changes',
        'resolved', 'error', 'created_at',
    ];

    public function __construct(private ConnectionResolverInterface $database)
    {
    }

    public function logsAfter(array $columns, ?string $afterId, int $limit): array
    {
        $unknown = array_diff($columns, self::COLUMNS);

        if ([] !== $unknown) {
            throw new InvalidArgumentException('Unknown flow log column: ' . implode(', ', $unknown));
        }

        $query = $this->database->connection()->table('flow_logs')->select($columns)->orderBy('id')->limit($limit);

        if (null !== $afterId) {
            $query->where('id', '>', $afterId);
        }

        return $query->get()->map(static fn (object $row): array => (array) $row)->all();
    }
}
