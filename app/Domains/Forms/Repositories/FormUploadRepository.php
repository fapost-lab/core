<?php

declare(strict_types=1);

namespace App\Domains\Forms\Repositories;

use App\Domains\Forms\Models\FormUpload;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Reads and writes {@see FormUpload}, the row that holds a contact's uploaded file until a submission claims it and
 * afterwards anchors it. It writes on the current connection, so a caller's transaction takes the rows back with the rest.
 */
final readonly class FormUploadRepository
{
    public function create(
        string $tenantId,
        string $tokenId,
        string $formId,
        string $contactId,
        string $fieldId,
        string $mediaFileId,
        int $size,
        CarbonImmutable $expiresAt,
        CarbonImmutable $now,
    ): FormUpload {
        $upload = new FormUpload();
        $upload->forceFill([
            'tenant_id'     => $tenantId,
            'token_id'      => $tokenId,
            'form_id'       => $formId,
            'contact_id'    => $contactId,
            'field_id'      => $fieldId,
            'media_file_id' => $mediaFileId,
            'size'          => $size,
            'claimed_at'    => null,
            'expires_at'    => $expiresAt,
            'created_at'    => $now,
        ]);
        $upload->save();

        return $upload;
    }

    /**
     * The bytes the link has uploaded so far, claimed or not: the budget a link may use in all.
     */
    public function bytesOfToken(string $tokenId): int
    {
        return (int) FormUpload::query()->where('token_id', $tokenId)->sum('size');
    }

    /**
     * The uploads of this link among `$handles`, by handle; a handle that is another link's is not among them.
     * `$lock` reads them `FOR UPDATE`, for the caller that claims them in the same transaction.
     *
     * @param  list<string>  $handles
     *
     * @return Collection<string, FormUpload>
     */
    public function ofToken(string $tokenId, array $handles, bool $lock = false): Collection
    {
        $query = FormUpload::query()
            ->where('token_id', $tokenId)
            ->whereIn('id', array_map(mb_strtolower(...), $handles));

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get()->keyBy('id');
    }

    /**
     * @param  list<string>  $handles
     */
    public function claim(array $handles, CarbonImmutable $at): void
    {
        FormUpload::query()->whereIn('id', $handles)->update(['claimed_at' => $at]);
    }

    /**
     * The media files of a form's uploads, claimed or not.
     *
     * @return list<string>
     */
    public function mediaFileIdsOfForm(string $formId): array
    {
        return $this->ids(FormUpload::query()->where('form_id', $formId));
    }

    /**
     * Unclaimed uploads whose link is over, oldest first, at most `$limit`: what an abandoned page left behind.
     *
     * @return Collection<int, FormUpload>
     */
    public function abandoned(CarbonImmutable $now, int $limit): Collection
    {
        return FormUpload::query()
            ->whereNull('claimed_at')
            ->where('expires_at', '<', $now)
            ->orderBy('expires_at')
            ->limit($limit)
            ->get();
    }

    /**
     * @param  list<string>  $handles
     */
    public function deleteUnclaimed(array $handles): int
    {
        return FormUpload::query()->whereIn('id', $handles)->whereNull('claimed_at')->delete();
    }

    /**
     * @param  Builder<FormUpload>  $query
     *
     * @return list<string>
     */
    private function ids(Builder $query): array
    {
        return $query->pluck('media_file_id')->map(static fn (mixed $id): string => (string) $id)->all();
    }
}
