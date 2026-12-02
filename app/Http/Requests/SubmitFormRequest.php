<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A contact's form submission, from the Mini App or the hosted page: the link's token and the answers by field id.
 *
 * Only the shape is checked here; whether the token is good and the answers fit the form is the submission path's
 * ({@see \App\Domains\Flow\Services\FormSubmissionService}), which answers in the contact's language.
 */
final class SubmitFormRequest extends FormRequest
{
    /** No more answers than a form may have fields (`SaveFormRequest::MAX_FIELDS`), with room to spare. */
    public const int MAX_ANSWERS = 100;

    /** The token, as long as `FormLinkTokenService` reads one. */
    public const int MAX_TOKEN_LENGTH = 2048;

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
            'token'   => ['required', 'string', 'max:' . self::MAX_TOKEN_LENGTH],
            'answers' => ['present', 'array', 'max:' . self::MAX_ANSWERS],
        ];
    }

    public function token(): string
    {
        return (string) $this->validated('token');
    }

    /**
     * @return array<array-key, mixed>
     */
    public function answers(): array
    {
        $answers = $this->validated('answers');

        return is_array($answers) ? $answers : [];
    }
}
