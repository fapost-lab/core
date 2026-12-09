<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domains\Forms\Validation\FormUploadLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * A contact's file for a form's file field, from the Mini App or the hosted page: the link's token, the field the file
 * is for and the file itself, as multipart.
 *
 * Only the shape and the platform's hard ceiling are checked here; whether the token is good, the field is a file
 * field and the file passes its limits is the upload path's ({@see \App\Domains\Flow\Services\FormUploadService}), which
 * answers in the contact's language.
 */
final class UploadFormFileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:' . SubmitFormRequest::MAX_TOKEN_LENGTH],
            'field' => ['required', 'string', 'max:255'],
            // In kilobytes: the ceiling of the web server's body limit, whatever a field allows.
            'file' => ['required', 'file', 'max:' . intdiv(FormUploadLimits::HARD_MAX_FILE_BYTES, 1024)],
        ];
    }

    public function token(): string
    {
        return (string) $this->validated('token');
    }

    public function field(): string
    {
        return (string) $this->validated('field');
    }

    public function uploadedFile(): UploadedFile
    {
        $file = $this->file('file');

        assert($file instanceof UploadedFile);

        return $file;
    }
}
