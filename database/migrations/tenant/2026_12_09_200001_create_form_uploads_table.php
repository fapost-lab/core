<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The files a contact uploaded for a form's file field, before the submission that claims them.
 *
 * `id` is the handle the upload answered with and the form's answer lists. `token_id` is the form link token's id, which
 * is also the id of the submission the link will record, so a handle of another link is told apart without reading the
 * session. A row is claimed (`claimed_at`) when its submission is accepted and is unclaimed until then; an unclaimed
 * row is pruned once `expires_at` (the token's expiry plus an hour) has passed. The row is the one anchor of the media
 * file: it goes with its contact and its form (`cascadeOnDelete`, as `form_submissions` does), and the erasure and the
 * form's deletion collect `media_file_id` from it first. `media_file_id` has no foreign key: a media file is deleted by
 * its own pipeline, and a restrict would block that while a cascade would hide the file's loss.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('form_uploads', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('token_id');
            $table->foreignUuid('form_id')->constrained('forms')->cascadeOnDelete();
            $table->foreignUuid('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->string('field_id', 255);
            $table->uuid('media_file_id');
            $table->unsignedBigInteger('size');
            $table->timestampTz('claimed_at')->nullable();
            $table->timestampTz('expires_at');
            $table->timestampTz('created_at');

            $table->index('token_id', 'form_uploads_token_idx');
            $table->index('media_file_id', 'form_uploads_media_file_idx');
            $table->index('contact_id', 'form_uploads_contact_idx');
            $table->index('form_id', 'form_uploads_form_idx');
            $table->index(['expires_at', 'claimed_at'], 'form_uploads_expiry_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('form_uploads');
    }
};
