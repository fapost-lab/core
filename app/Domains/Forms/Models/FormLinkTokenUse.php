<?php

declare(strict_types=1);

namespace App\Domains\Forms\Models;

use Fapost\Support\Concerns\HasUlidPrimaryKey;
use Fapost\Support\Models\BaseModel;
use Illuminate\Support\Carbon;

/**
 * The mark that a single-use form link token was used. Its key is the token's own id, so a second use of the same
 * token cannot write a second mark.
 *
 * Written only by {@see \App\Domains\Forms\Services\FormLinkTokenService::consume()}, which also removes the marks of
 * tokens that expired more than an hour ago: an expired token is refused anyway, and the hour covers clock skew
 * between workers, one of which may still take a just-expired token for valid.
 *
 * @property string         $id
 * @property string         $tenant_id
 * @property Carbon         $expires_at
 * @property Carbon         $used_at
 */
final class FormLinkTokenUse extends BaseModel
{
    use HasUlidPrimaryKey;

    /** @var bool */
    public $timestamps = false;

    /** @var string */
    protected $table = 'form_link_token_uses';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at'    => 'datetime',
        ];
    }
}
