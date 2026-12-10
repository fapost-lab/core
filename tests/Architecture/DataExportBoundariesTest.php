<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPat\Selector\Selector;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;

/**
 * The export of a workspace's data sits above the domains it reads, like the erasure seam: it depends on them, they
 * never on it. The two partitioned tables are reached only through their domains' ports.
 */
final class DataExportBoundariesTest
{
    public function test_domains_do_not_depend_on_the_data_export(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\\Domains'))
            ->shouldNotDependOn()
            ->classes(Selector::inNamespace('App\\Infrastructure\\DataExport'))
            ->because('The export reads many domains and belongs to none: a domain that called it would make the seam a cycle. The seam is reached from the console and the schedule, and domains get the page address through Foundation\'s TenantDataExportInterface.');
    }

    public function test_the_data_export_reads_the_partitioned_tables_only_through_their_ports(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\\Infrastructure\\DataExport'))
            ->shouldNotDependOn()
            ->classes(
                Selector::classname('App\\Domains\\Conversation\\Models\\ConversationMessage'),
                Selector::inNamespace('App\\Domains\\Conversation\\Store'),
                Selector::classname('App\\Domains\\Flow\\Models\\FlowLog'),
                Selector::classname('App\\Domains\\Flow\\Retention\\FlowLogExportReader'),
                Selector::inNamespace('App\\Domains\\Flow\\Logging'),
            )
            ->because('conversation_messages and flow_logs are partitioned and their layout (and, for the transcript, the storage driver) is their domain\'s business: the export asks ConversationExportReaderInterface and FlowLogExportReaderInterface. See: .ai/knowledge/ARCHITECTURE.md');
    }
}
