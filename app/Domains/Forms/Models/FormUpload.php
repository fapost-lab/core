<?php

declare(strict_types=1);

namespace App\Domains\Forms\Models;

use Fapost\Support\Concerns\HasUlidPrimaryKey;
use Fapost\Support\Models\BaseModel;
use Illuminate\Support\Carbon;

/**
 * A file a contact uploaded for a form's file field, held until the submission that names its handle claims it. Its
 * key is that handle. It is the one anchor of the stored media file (`source = form`): the file lives while this row
 * does, so a form's deletion, a contact's erasure and the hourly prune all find the file here.
 *
 * Written by {@see \App\Domains\Forms\Repositories\FormUploadRepository}; goes with its contact and its form
 * (foreign keys).
 *
 * @property string       $id             the handle
 * @property string       $tenant_id
 * @property string       $token_id       the form link token's id, which is the submission's id
 * @property string       $form_id
 * @property string       $contact_id
 * @property string       $field_id
 * @property string       $media_file_id
 * @property int          $size
 * @property Carbon|null  $claimed_at
 * @property Carbon       $expires_at
 * @property Carbon       $created_at
 */
final class FormUpload extends BaseModel
{
    use HasUlidPrimaryKey;

    /** @var bool */
    public $timestamps = false;

    /** @var string */
    protected $table = 'form_uploads';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size'       => 'integer',
            'claimed_at' => 'datetime',
            'expires_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
