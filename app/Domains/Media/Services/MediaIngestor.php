<?php

declare(strict_types=1);

namespace App\Domains\Media\Services;

use App\Domains\Channels\Models\Channel;
use App\Domains\Media\Contracts\MediaChannelRefRepositoryInterface;
use App\Domains\Media\Contracts\MediaIngestorInterface;
use App\Domains\Media\Contracts\MediaUploaderInterface;
use App\Domains\Media\Enums\MediaSource;
use App\Domains\Media\Exceptions\MediaIngestException;
use App\Domains\Media\Models\MediaFile;
use App\Domains\Media\Models\MediaFolder;
use App\Domains\Media\Registries\ChannelMediaDownloaderRegistry;
use Illuminate\Http\UploadedFile;
use Throwable;

/**
 * Pulls a file from a channel provider and persists it as a tenant-owned MediaFile.
 *
 * Reuses the upload pipeline (and therefore the deduplication path) so an inbound copy
 * of an already-known blob does not re-upload to storage. The original provider_file_id
 * is cached so the same file can be forwarded back through the same channel without an
 * extra upload. `providerKind` is the kind the connector reported on the incoming file (Telegram: photo, voice,
 * document…), so the cached id is sent back by the matching method; null when the connector did not say.
 */
final readonly class MediaIngestor implements MediaIngestorInterface
{
    public function __construct(
        private ChannelMediaDownloaderRegistry $downloaderRegistry,
        private MediaUploaderInterface $uploader,
        private MediaChannelRefRepositoryInterface $refs,
    ) {
    }

    public function ingestFromChannel(
        Channel $channel,
        string $providerFileId,
        ?MediaFolder $folder = null,
        ?string $uploadedBy = null,
        MediaSource $source = MediaSource::InputNode,
        ?string $providerKind = null,
    ): MediaFile {
        $downloader = $this->downloaderRegistry->forChannelType($channel->type);

        try {
            $download = $downloader->download($channel, $providerFileId);
        } catch (Throwable $exception) {
            throw MediaIngestException::downloadFailed($providerFileId, $exception);
        }

        $media = $this->uploader->storeFromStream(
            stream: $download->stream,
            mimeType: $download->mimeType,
            originalFilename: $download->originalFilename,
            folder: $folder,
            source: $source,
            uploadedBy: $uploadedBy,
        );

        $this->refs->upsert(
            blobId: $media->blob_id,
            channelId: $channel->id,
            providerFileId: $providerFileId,
            expiresAt: $download->expiresAt,
            providerKind: $providerKind,
        );

        return $media;
    }

    public function ingestUpload(UploadedFile $file, MediaSource $source, ?MediaFolder $folder = null): MediaFile
    {
        // The blob's own file name decides its stored object's extension, so it is the one the content earns, not the
        // one the sender chose: an `.php` name on a PDF must not name the object.
        $sanitised = new UploadedFile($file->getPathname(), 'upload.' . ($file->guessExtension() ?? 'bin'), $file->getMimeType(), null, true);

        return $this->uploader->uploadFromUploadedFile($sanitised, $folder, self::cleanName($file->getClientOriginalName()), $source);
    }

    /**
     * A client file name is only a label (the MediaFile's name): the last path segment, without control characters, at most 255 characters,
     * and never empty. The stored path is built from the content hash, so the name cannot steer it.
     */
    private static function cleanName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name);
        $name = mb_trim(mb_substr($name, 0, 255));

        return '' === $name || '.' === $name || '..' === $name ? 'file' : $name;
    }
}
