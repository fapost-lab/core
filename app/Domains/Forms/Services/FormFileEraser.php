<?php

declare(strict_types=1);

namespace App\Domains\Forms\Services;

use App\Domains\Media\Contracts\MediaServiceInterface;
use App\Domains\Media\Enums\MediaSource;
use App\Domains\Media\Models\MediaFile;

/**
 * Force-deletes the media files a contact uploaded to forms, by their ids: the one place the prune, a deleted form's
 * cleanup and a failed upload remove them. Only `form` files of the given tenant are touched (an id of any other
 * file is left alone), the trash is looked in too, and the stored object goes with the last file that shares it
 * ({@see MediaServiceInterface::forceDelete()}). Runs in the tenant's schema: the caller has switched to it.
 */
final readonly class FormFileEraser
{
    private const int CHUNK = 200;

    public function __construct(private MediaServiceInterface $media)
    {
    }

    /**
     * @param  list<string>  $mediaFileIds
     */
    public function deleteByMediaIds(string $tenantId, array $mediaFileIds): void
    {
        foreach (array_chunk($mediaFileIds, self::CHUNK) as $ids) {
            $files = MediaFile::query()
                ->withTrashed()
                ->where('tenant_id', $tenantId)
                ->where('source', MediaSource::Form->value)
                ->whereIn('id', $ids)
                ->get();

            foreach ($files as $file) {
                $this->media->forceDelete($file);
            }
        }
    }
}
