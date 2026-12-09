<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPat\Selector\Selector;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;

/**
 * Grouping files an assistant's content (flows, templates, forms) in groups and knows none of it: the domains whose
 * records go into groups depend on Grouping, and register their members with it through `app/Infrastructure/Grouping`.
 */
final class GroupingBoundariesTest
{
    public function test_grouping_domain_does_not_depend_on_the_domains_whose_records_it_groups(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\\Domains\\Grouping'))
            ->shouldNotDependOn()
            ->classes(
                Selector::inNamespace('App\\Domains\\Flow'),
                Selector::inNamespace('App\\Infrastructure\\Flow'),
                Selector::inNamespace('App\\Jobs\\Flow'),
                Selector::inNamespace('App\\Domains\\Forms'),
                Selector::inNamespace('App\\Domains\\Messaging'),
                Selector::inNamespace('App\\Domains\\Channels'),
                Selector::inNamespace('App\\Domains\\Conversation'),
                Selector::inNamespace('App\\Domains\\Broadcasting'),
                Selector::inNamespace('App\\Domains\\Contact'),
                Selector::inNamespace('App\\Domains\\Media'),
                Selector::inNamespace('App\\Infrastructure\\Grouping'),
            )
            ->because('Members register with Grouping, never the other way: see the grouping row in .ai/knowledge/ARCHITECTURE.md.');
    }
}
