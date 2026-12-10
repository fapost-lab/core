<?php

declare(strict_types=1);

namespace App\Domains\Flow\Contracts;

/**
 * Reads a tenant's flow execution log for the workspace data export, a keyset page at a time.
 *
 * MAY:      be called inside the tenant's switch, by the export job.
 * MUST:     read by the log id as a keyset (no offset, no long transaction) and answer only columns the log has.
 * MUST NOT: write, or hold a lock on a partition beyond one page. The log is partitioned by month and retention drops
 *           old partitions; an export keeps no lock that would stall that.
 * Why:      `flow_logs` is partitioned and its layout is the Flow domain's business.
 */
interface FlowLogExportReaderInterface
{
    /**
     * The next log rows after `$afterId` (`null` at the start), ordered by id, at most `$limit` of them.
     *
     * @param  list<string>  $columns  columns of the log; an unknown one is refused with InvalidArgumentException
     *
     * @return list<array<string, mixed>>
     */
    public function logsAfter(array $columns, ?string $afterId, int $limit): array;
}
