<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The record of one export of the workspace's data, kept in the tenant's own schema so it leaves with the schema.
 *
 * `status` is `queued`, `building`, `ready` or `failed`. `failure` holds only an exception's class or a code such as
 * `size_limit`, never a message (a message may quote a value). `lease_until` is held by the worker that builds the
 * archive, so two workers never build one; `deadline_at` is when a queued or building export counts as stalled.
 *
 * At most one export per tenant is active (`queued`, `building` or `ready`): a partial unique index, which both
 * PostgreSQL and SQLite support, so two clicks never leave two archives.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('workspace_exports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('requested_by')->nullable();
            $table->string('requested_by_email');
            $table->string('status', 16)->default('queued');
            $table->timestamp('requested_at');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('deadline_at');
            $table->string('path')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->jsonb('counts')->nullable();
            $table->string('failure')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('lease_until')->nullable();
            $table->timestamps();

            $table->index(['status', 'deadline_at'], 'workspace_exports_status_deadline_idx');
        });

        DB::statement(
            "CREATE UNIQUE INDEX workspace_exports_one_active_unique ON workspace_exports (tenant_id) WHERE status IN ('queued', 'building', 'ready')",
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_exports');
    }
};
