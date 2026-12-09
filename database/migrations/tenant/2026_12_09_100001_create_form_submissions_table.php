<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The answers of every accepted form submission, one row each, so an operator can export them.
 *
 * `submission_id` is the form link token's own id: a repeat of an accepted submission inserts nothing. The row goes
 * with its contact (`contact_id` cascades, as `flow_sessions.contact_id` does), so erasing a contact erases what the
 * contact submitted, and with its form. It names no session: Forms does not depend on Flow, and a foreign key to
 * `flow_sessions` would make Flow's session deletes write into this table.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('form_submissions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('submission_id')->unique();
            $table->foreignUuid('form_id')->constrained('forms')->cascadeOnDelete();
            $table->unsignedInteger('form_version');
            $table->foreignUuid('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->jsonb('answers');
            $table->timestampTz('submitted_at');

            $table->index(['form_id', 'submitted_at', 'id'], 'form_submissions_form_submitted_idx');
            $table->index('contact_id', 'form_submissions_contact_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('form_submissions');
    }
};
