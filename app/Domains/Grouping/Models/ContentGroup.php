<?php

declare(strict_types=1);

namespace App\Domains\Grouping\Models;

use App\Domains\Assistant\Models\Assistant;
use Fapost\Support\Concerns\HasUlidPrimaryKey;
use Fapost\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A group an assistant's content is filed in (flows, templates, forms). It does not know what it holds: membership is
 * a nullable `content_group_id` column on the member's own table, kept by the member's domain and counted through
 * {@see \App\Domains\Grouping\Contracts\GroupMembersInterface}.
 *
 * @property-read Assistant|null $assistant
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ContentGroup newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ContentGroup newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ContentGroup query()
 * @mixin \Eloquent
 */
final class ContentGroup extends BaseModel
{
    use HasUlidPrimaryKey;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'assistant_id',
        'name',
    ];

    public function assistant(): BelongsTo
    {
        return $this->belongsTo(Assistant::class);
    }
}
