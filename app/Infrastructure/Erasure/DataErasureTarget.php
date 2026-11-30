<?php

declare(strict_types=1);

namespace App\Infrastructure\Erasure;

use App\Infrastructure\Erasure\Enums\ErasureTargetKind;
use Fapost\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of an erasure's snapshot: a thread or a session of the deleted owner, or a media file found while erasing.
 * Its key is `(erasure_id, kind, target_id)`; rows are written with the query builder (`INSERT … ON CONFLICT DO
 * NOTHING`), this model only reads them.
 *
 * @property string            $erasure_id
 * @property ErasureTargetKind $kind
 * @property string            $target_id
 */
final class DataErasureTarget extends BaseModel
{
    /** @var bool */
    public $timestamps = false;

    /** @var bool */
    public $incrementing = false;

    /** @var string */
    protected $table = 'data_erasure_targets';

    /** @var string|null */
    protected $primaryKey = null;

    /** @var list<string> */
    protected $guarded = [];

    /**
     * @return BelongsTo<DataErasure, $this>
     */
    public function erasure(): BelongsTo
    {
        return $this->belongsTo(DataErasure::class, 'erasure_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ErasureTargetKind::class,
        ];
    }
}
