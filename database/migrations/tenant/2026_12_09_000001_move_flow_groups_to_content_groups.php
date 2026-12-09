<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Flow groups become content groups, shared by flows, templates and forms: the table and the drafts' column are
 * renamed, the rows and the bindings stay.
 *
 * The indexes are renamed by name. Neither engine renames them with their table or column, and a later migration that
 * names an index by its columns would compute the name from the new table and not find it. The primary key keeps its
 * engine-given name.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::rename('flow_groups', 'content_groups');

        Schema::table('content_groups', function (Blueprint $table): void {
            $table->renameIndex('flow_groups_tenant_id_assistant_id_index', 'content_groups_tenant_id_assistant_id_index');
        });

        Schema::table('flow_drafts', function (Blueprint $table): void {
            $table->renameColumn('flow_group_id', 'content_group_id');
        });

        // Its own statement: the index is read back from the table when the rename is compiled, which SQLite does
        // before the column rename of the same blueprint has run.
        Schema::table('flow_drafts', function (Blueprint $table): void {
            $table->renameIndex('flow_drafts_tenant_id_flow_group_id_index', 'flow_drafts_tenant_id_content_group_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('flow_drafts', function (Blueprint $table): void {
            $table->renameIndex('flow_drafts_tenant_id_content_group_id_index', 'flow_drafts_tenant_id_flow_group_id_index');
        });

        Schema::table('flow_drafts', function (Blueprint $table): void {
            $table->renameColumn('content_group_id', 'flow_group_id');
        });

        Schema::table('content_groups', function (Blueprint $table): void {
            $table->renameIndex('content_groups_tenant_id_assistant_id_index', 'flow_groups_tenant_id_assistant_id_index');
        });

        Schema::rename('content_groups', 'flow_groups');
    }
};
