<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The record of erasing a deleted owner's data — a contact, an assistant or a channel — and the snapshot the erasure
 * works from.
 *
 * `data_erasures` is created in the transaction that deletes the owner and kept afterwards as a trace: it holds the
 * owner's type and bare id, who asked, when, the position of the job (`step`, `cursor`), how much was erased
 * (`counts`) and the last failure's class — never a name, a number or a text. `lease_until` is held by the worker that
 * leads the erasure, so two workers never lead one. `settle_after` is when the closing pass runs again.
 *
 * `data_erasure_targets` is the snapshot taken in the same transaction: the ids of the owner's threads and sessions,
 * and the media files found while erasing. A row belongs to its erasure and goes with it; the table is emptied when
 * the erasure is done.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('data_erasures', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('owner_type', 16);
            $table->uuid('owner_id');
            $table->uuid('requested_by')->nullable();
            $table->timestamp('requested_at');
            $table->string('status', 16)->default('pending');
            $table->string('step', 32)->nullable();
            $table->jsonb('cursor')->nullable();
            $table->jsonb('counts')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('lease_until')->nullable();
            $table->string('last_error')->nullable();
            $table->timestamp('settle_after')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'updated_at'], 'data_erasures_status_updated_idx');
        });

        Schema::create('data_erasure_targets', function (Blueprint $table): void {
            $table->foreignUuid('erasure_id')->constrained('data_erasures')->cascadeOnDelete();
            $table->string('kind', 16);
            $table->uuid('target_id');

            $table->primary(['erasure_id', 'kind', 'target_id'], 'data_erasure_targets_primary');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_erasure_targets');
        Schema::dropIfExists('data_erasures');
    }
};
