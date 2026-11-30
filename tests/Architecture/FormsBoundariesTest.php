<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPat\Selector\Selector;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;

/**
 * Forms are data the runtime reads: the `form` node, the submission path and the channels that send a form depend on
 * Forms, never the other way round.
 */
final class FormsBoundariesTest
{
    public function test_forms_domain_does_not_depend_on_the_runtime_or_the_channels(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\\Domains\\Forms'))
            ->shouldNotDependOn()
            ->classes(
                Selector::inNamespace('App\\Domains\\Flow'),
                Selector::inNamespace('App\\Infrastructure\\Flow'),
                Selector::inNamespace('App\\Jobs\\Flow'),
                Selector::inNamespace('App\\Domains\\Messaging'),
                Selector::inNamespace('App\\Domains\\Channels'),
                Selector::inNamespace('App\\Domains\\Conversation'),
            )
            ->because('The flow runtime and the channels depend on Forms, never the other way: see the forms row in .ai/knowledge/ARCHITECTURE.md.');
    }
}
