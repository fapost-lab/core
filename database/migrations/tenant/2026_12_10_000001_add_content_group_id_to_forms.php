<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Forms can be filed in a content group, like flows and templates: a nullable `content_group_id` and the index the
 * group's counter and the list's filter read.
 *
 * No foreign key, on purpose: the Grouping domain takes no foreign keys from the domains whose records go into
 * groups. A group that still holds forms is kept from deletion by the member registry, and a dangling id reads as "no
 * group". The index is named explicitly so `down()` does not depend on a computed name.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('forms', function (Blueprint $table): void {
            $table->uuid('content_group_id')->nullable();
            $table->index(['tenant_id', 'content_group_id'], 'forms_tenant_id_content_group_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('forms', function (Blueprint $table): void {
            $table->dropIndex('forms_tenant_id_content_group_id_index');
        });

        Schema::table('forms', function (Blueprint $table): void {
            $table->dropColumn('content_group_id');
        });
    }
};
