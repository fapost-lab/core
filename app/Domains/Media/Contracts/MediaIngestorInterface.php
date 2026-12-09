<?php

declare(strict_types=1);

namespace App\Domains\Media\Contracts;

use App\Domains\Channels\Models\Channel;
use App\Domains\Media\Enums\MediaSource;
use App\Domains\Media\Models\MediaFile;
use App\Domains\Media\Models\MediaFolder;
use Illuminate\Http\UploadedFile;

/**
 * Pulls a file from a channel provider and persists it as a tenant-owned MediaFile.
 *
 * Used by input nodes that accept user-supplied attachments. The provider's file id is
 * cached in media_channel_refs immediately so subsequent forwards skip a re-upload.
 */
interface MediaIngestorInterface
{
    /**
     * @throws \App\Domains\Media\Exceptions\ChannelMediaUploaderNotRegisteredException
     * @throws \App\Domains\Media\Exceptions\MediaIngestException
     */
    public function ingestFromChannel(
        Channel $channel,
        string $providerFileId,
        ?MediaFolder $folder = null,
        ?string $uploadedBy = null,
        MediaSource $source = MediaSource::InputNode,
        ?string $providerKind = null,
    ): MediaFile;

    /**
     * Persists a file a person sent over HTTP — a contact's upload, not an operator's — as a tenant-owned MediaFile,
     * named by its client file name cleaned of everything that is not a plain file name (a path, control characters,
     * more than 255 characters). The type is read from the content, never from the name or the client's header.
     *
     * @throws \App\Domains\Media\Exceptions\StorageLimitReachedException when the content is new and does not fit the tenant's storage limit
     */
    public function ingestUpload(UploadedFile $file, MediaSource $source, ?MediaFolder $folder = null): MediaFile;
}
