<?php

declare(strict_types=1);

namespace App\Domains\Forms\Models;

use Fapost\Support\Concerns\HasUlidPrimaryKey;
use Fapost\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The answers of one accepted submission of a {@see Form}, read against the schema of {@see $form_version}.
 *
 * Written by {@see \App\Domains\Forms\Repositories\FormSubmissionRepository} on the submission path and read for the
 * operator's export; never updated. It goes with its contact and its form (foreign keys), which is how a contact's
 * erasure reaches it.
 *
 * @property string                     $id
 * @property string                     $tenant_id
 * @property string                     $submission_id  the form link token's id
 * @property string                     $form_id
 * @property int                        $form_version
 * @property string                     $contact_id
 * @property array<array-key, mixed>    $answers        by field id, as the validator accepted them
 * @property Carbon                     $submitted_at
 * @property-read Form                  $form
 */
final class FormSubmission extends BaseModel
{
    use HasUlidPrimaryKey;

    /** @var bool */
    public $timestamps = false;

    /** @var string */
    protected $table = 'form_submissions';

    /**
     * @return BelongsTo<Form, $this>
     */
    public function form(): BelongsTo
    {
        return $this->belongsTo(Form::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'answers'      => 'array',
            'form_version' => 'integer',
            'submitted_at' => 'datetime',
        ];
    }
}
