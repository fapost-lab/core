<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks of single-use form link tokens that were used.
 *
 * The key is the token's own id, so of two requests that use the same token at once only one inserts its mark
 * (`INSERT ... ON CONFLICT DO NOTHING`). `expires_at` is the token's expiry: an expired token is refused anyway, so
 * a mark whose token expired more than an hour ago (a grace for clock skew between workers) is removed when the next
 * token is used.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('form_link_token_uses', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->timestamp('expires_at');
            $table->timestamp('used_at');

            $table->index('expires_at', 'form_link_token_uses_expires_at_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('form_link_token_uses');
    }
};
