<?php

declare(strict_types=1);

namespace App\Infrastructure\Erasure;

use App\Infrastructure\Erasure\Enums\ErasureOwnerType;
use App\Infrastructure\Erasure\Enums\ErasureStatus;
use Fapost\Support\Concerns\HasUlidPrimaryKey;
use Fapost\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The record of erasing one deleted owner's data. It holds the owner's type and bare id, the position of the job and
 * how much was erased — no name, number or text — and stays as a trace after the erasure is done.
 *
 * @property string                     $id
 * @property string                     $tenant_id
 * @property ErasureOwnerType           $owner_type
 * @property string                     $owner_id
 * @property string|null                $requested_by
 * @property \Illuminate\Support\Carbon $requested_at
 * @property ErasureStatus              $status
 * @property string|null                $step
 * @property array<string, mixed>|null  $cursor
 * @property array<string, int>|null    $counts
 * @property int                        $attempts
 * @property \Illuminate\Support\Carbon|null $lease_until
 * @property string|null                $last_error
 * @property \Illuminate\Support\Carbon|null $settle_after
 * @property \Illuminate\Support\Carbon|null $finished_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
final class DataErasure extends BaseModel
{
    use HasUlidPrimaryKey;

    /** @var string */
    protected $table = 'data_erasures';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'owner_type',
        'owner_id',
        'requested_by',
        'requested_at',
        'status',
        'step',
        'cursor',
        'counts',
        'attempts',
        'lease_until',
        'last_error',
        'settle_after',
        'finished_at',
    ];

    /**
     * @return HasMany<DataErasureTarget, $this>
     */
    public function targets(): HasMany
    {
        return $this->hasMany(DataErasureTarget::class, 'erasure_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'owner_type'   => ErasureOwnerType::class,
            'status'       => ErasureStatus::class,
            'cursor'       => 'array',
            'counts'       => 'array',
            'attempts'     => 'integer',
            'requested_at' => 'datetime',
            'lease_until'  => 'datetime',
            'settle_after' => 'datetime',
            'finished_at'  => 'datetime',
        ];
    }
}
