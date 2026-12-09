<?php

declare(strict_types=1);

namespace App\Domains\Flow\Services;

use App\Domains\Flow\Exceptions\FormUploadClaimException;
use App\Domains\Forms\Contracts\FormTextsInterface;
use App\Domains\Forms\Models\FormUpload;
use App\Domains\Forms\Models\FormVersion;
use App\Domains\Forms\Repositories\FormUploadRepository;
use App\Domains\Forms\Validation\FormFieldType;
use App\Domains\Forms\Validation\FormSchemaRules;
use App\Domains\Forms\Validation\FormValidationMessage;
use App\Domains\Media\Models\MediaFile;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * Turns the handles a submission's file answers list into the files themselves: checks each handle is an unclaimed
 * upload of this link for this field of this form, marks them claimed, and replaces the handles by descriptors
 * `{media_file_id, name, kind, mime_type, size}` — the shape an input node already stores, so the session's state, the
 * operator's export and the transcript hold files, never handles.
 *
 * {@see problems()} is the check before the transaction (a wrong handle is a 422 on its field and the link is not
 * burned); {@see claim()} repeats it inside the transaction that marks the link used, reading the rows `FOR UPDATE`, and
 * throws {@see FormUploadClaimException} when it no longer holds, which rolls the transaction back.
 */
final readonly class FormUploadClaimer
{
    public function __construct(private FormUploadRepository $uploads)
    {
    }

    /**
     * The messages, by field id, for each file field whose handles are not claimable by this link; empty when all are.
     *
     * @param  array<string, mixed>  $answers  the normalized answers by field id
     *
     * @return array<string, list<string>>
     */
    public function problems(string $tokenId, FormVersion $version, array $answers, FormTextsInterface $texts): array
    {
        return $this->read($tokenId, $version, $answers, $texts, false)[1];
    }

    /**
     * Claims the uploads the answers name and returns the answers with each file field's handles replaced by
     * descriptors. Must run in the transaction that records the submission.
     *
     * @param  array<string, mixed>  $answers  the normalized answers by field id
     *
     * @return array<string, mixed>
     *
     * @throws FormUploadClaimException when a handle is not claimable any more
     */
    public function claim(string $tokenId, FormVersion $version, array $answers, FormTextsInterface $texts, CarbonImmutable $at): array
    {
        [$descriptors, $errors, $handles] = $this->read($tokenId, $version, $answers, $texts, true);

        if ([] !== $errors) {
            throw new FormUploadClaimException($errors);
        }

        if ([] === $handles) {
            return $answers;
        }

        $this->uploads->claim($handles, $at);

        return [...$answers, ...$descriptors];
    }

    /**
     * @param  array<string, mixed>  $answers
     *
     * @return array{0: array<string, list<array<string, mixed>>>, 1: array<string, list<string>>, 2: list<string>}
     *         the descriptors by field id, the messages by field id and every handle named
     */
    private function read(string $tokenId, FormVersion $version, array $answers, FormTextsInterface $texts, bool $lock): array
    {
        $descriptors = [];
        $errors      = [];
        $named       = [];

        foreach (FormSchemaRules::fromSchema($version->schema)->fields as $field) {
            $handles = $answers[$field->id] ?? null;

            if (FormFieldType::File !== $field->type || ! is_array($handles) || [] === $handles) {
                continue;
            }

            $handles = array_values(array_map(static fn (mixed $handle): string => mb_strtolower((string) $handle), $handles));
            $rows    = $this->uploads->ofToken($tokenId, $handles, $lock);
            $files   = $this->files($rows->pluck('media_file_id')->all(), $rows->pluck('tenant_id')->unique()->values()->all());
            $list    = [];

            foreach ($handles as $handle) {
                $row  = $rows->get($handle);
                $file = $row instanceof FormUpload ? $files->get($row->media_file_id) : null;

                if (! $row instanceof FormUpload || ! $file instanceof MediaFile
                    || $row->field_id !== $field->id || $row->form_id !== (string) $version->form_id || null !== $row->claimed_at) {
                    $errors[$field->id] = [str_replace(':attribute', $field->attribute($texts), $texts->message(FormValidationMessage::FileNotFound))];

                    continue 2;
                }

                $list[] = [
                    'media_file_id' => (string) $file->getKey(),
                    'name'          => $file->name,
                    'kind'          => $file->kind->value,
                    'mime_type'     => $file->blob->mime_type,
                    'size'          => $file->blob->size,
                ];
                $named[] = $handle;
            }

            $descriptors[$field->id] = $list;
        }

        return [$descriptors, $errors, $named];
    }

    /**
     * @param  list<mixed>  $ids
     * @param  list<mixed>  $tenantIds  the tenants of the upload rows: a media file is found only inside them
     *
     * @return Collection<string, MediaFile>
     */
    private function files(array $ids, array $tenantIds): Collection
    {
        return MediaFile::query()->with('blob')->whereIn('tenant_id', $tenantIds)->whereIn('id', $ids)->get()->keyBy('id');
    }
}
