<?php

declare(strict_types=1);

namespace App\Domains\Forms\Models;

use Fapost\Support\Concerns\HasUlidPrimaryKey;
use Fapost\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * The schema of one version of a {@see Form}, written once when that version is created and never changed, so what
 * was sent under it can still be rendered and its answers read against the schema the contact saw.
 *
 * @property string                     $id
 * @property string                     $tenant_id
 * @property string                     $form_id
 * @property int                        $version
 * @property array<array-key, mixed>    $schema
 * @property Carbon|null                $created_at
 * @property-read Form                  $form
 */
final class FormVersion extends BaseModel
{
    use HasUlidPrimaryKey;

    /** A snapshot has no `updated_at`: it is never updated. */
    public const ?string UPDATED_AT = null;

    /** @var string */
    protected $table = 'form_versions';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'form_id',
        'version',
        'schema',
    ];

    /**
     * @return BelongsTo<Form, $this>
     */
    public function form(): BelongsTo
    {
        return $this->belongsTo(Form::class);
    }

    /**
     * A snapshot is written once: an update would change what was already sent under its version.
     */
    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('A form version snapshot is immutable.');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'schema'  => 'array',
            'version' => 'integer',
        ];
    }
}
