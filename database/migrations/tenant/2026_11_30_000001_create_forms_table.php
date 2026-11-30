<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A form an assistant owns, and an immutable snapshot of every version of its schema.
 *
 * `forms` holds the current schema and its version number; every change of the schema raises the version and adds
 * a `form_versions` row that is never updated, so a link sent under an older version can still be rendered and its
 * answers interpreted against the schema the contact saw. Forms go with their assistant, snapshots with their form.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('forms', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->foreignUuid('assistant_id')->constrained('assistants')->cascadeOnDelete();
            $table->string('name');
            $table->jsonb('schema');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['tenant_id', 'assistant_id'], 'forms_tenant_assistant_idx');
        });

        Schema::create('form_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->foreignUuid('form_id')->constrained('forms')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->jsonb('schema');
            $table->timestamp('created_at')->nullable();

            $table->unique(['form_id', 'version'], 'form_versions_form_version_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('form_versions');
        Schema::dropIfExists('forms');
    }
};
