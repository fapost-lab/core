<?php

declare(strict_types=1);

namespace App\Infrastructure\Grouping;

use App\Domains\Flow\Grouping\FlowGroupMembers;
use App\Domains\Forms\Grouping\FormGroupMembers;
use App\Domains\Grouping\Services\GroupMembers;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the group members: tags each domain's {@see \App\Domains\Grouping\Contracts\GroupMembersInterface} and hands the
 * tagged set to Grouping's registry.
 *
 * Here and not in the Grouping domain, which depends on no domain whose records go into groups: the members know their
 * own domain, and a new kind of member is one implementation and one line below.
 */
final class GroupingServiceProvider extends ServiceProvider
{
    /** The container tag every group member source carries. */
    public const string MEMBERS_TAG = 'grouping.members';

    public function register(): void
    {
        $this->app->tag([FlowGroupMembers::class, FormGroupMembers::class], self::MEMBERS_TAG);

        $this->app->scoped(GroupMembers::class, static fn (Application $app): GroupMembers => new GroupMembers($app->tagged(self::MEMBERS_TAG)));
    }
}
