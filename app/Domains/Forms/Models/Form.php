<?php

declare(strict_types=1);

namespace App\Domains\Forms\Models;

use App\Domains\Assistant\Models\Assistant;
use Fapost\Support\Concerns\HasUlidPrimaryKey;
use Fapost\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A form an assistant owns: its current schema and that schema's version number. Every version, the current one
 * included, also has an immutable snapshot in {@see FormVersion}. One form may be sent from several flows.
 *
 * Read and written through {@see \App\Domains\Forms\Repositories\FormRepository}; the schema is stored as given, and
 * answers are checked against a version's schema by {@see \App\Domains\Forms\Validation\FormAnswerValidator}.
 *
 * @property string                         $id
 * @property string                         $tenant_id
 * @property string                         $assistant_id
 * @property string                         $name
 * @property string|null                    $content_group_id
 * @property array<array-key, mixed>        $schema
 * @property int                            $version
 * @property Carbon|null                    $created_at
 * @property Carbon|null                    $updated_at
 * @property-read Assistant                 $assistant
 */
final class Form extends BaseModel
{
    use HasUlidPrimaryKey;

    /** @var string */
    protected $table = 'forms';

    /**
     * The database default, so a form created without it reads the same before and after a refresh.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'version' => 1,
    ];

    /**
     * `schema` and `version` are not fillable: they change only together with a new snapshot, which
     * {@see \App\Domains\Forms\Repositories\FormRepository} writes in the same transaction.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'assistant_id',
        'name',
    ];

    /**
     * @return BelongsTo<Assistant, $this>
     */
    public function assistant(): BelongsTo
    {
        return $this->belongsTo(Assistant::class);
    }

    /**
     * @return HasMany<FormVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(FormVersion::class);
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
