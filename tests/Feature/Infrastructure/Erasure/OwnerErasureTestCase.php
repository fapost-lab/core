<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure\Erasure;

use App\Domains\Channels\Contracts\ChannelWebhookRegistryInterface;
use App\Domains\Channels\Models\Channel;
use App\Domains\Media\Enums\MediaSource;
use App\Domains\Media\Models\MediaBlob;
use App\Domains\Media\Models\MediaFile;
use App\Domains\Tenancy\Contracts\TenantInterface;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Services\TenantSwitcher;
use App\Infrastructure\Erasure\DataErasure;
use App\Infrastructure\Erasure\Jobs\EraseOwnerDataJob;
use App\Jobs\Messaging\SyncChannelWebhookJob;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * What the owner-level erasure tests share: owners are deleted through the real domain services (the way the console
 * does it) and the job is run to completion afterwards. Media bytes live on the installation's local disk, under a
 * folder this test removes; the webhook registry and the provider sync are replaced, as in the other channel tests.
 */
abstract class OwnerErasureTestCase extends ErasureTestCase
{
    /** @var string a folder of this test's own: `--parallel` runs other erasure tests that remove theirs meanwhile */
    private string $mediaDirectory = '';

    /** @var array<string, string> media file id => the path of its bytes, kept because the blob row goes with the file */
    private array $paths = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->mediaDirectory = 'tenants/erasure-test/' . Str::uuid();

        config(['erasure.settle_delay_minutes' => 0]);

        $this->app->instance(ChannelWebhookRegistryInterface::class, new class () implements ChannelWebhookRegistryInterface {
            public function set(Channel $channel, TenantInterface $tenant): void
            {
            }

            public function remove(string $webhookPublicHash): void
            {
            }

            public function warmup(TenantInterface $tenant): void
            {
            }
        });
        Model::clearBootedModels();
        Bus::fake([SyncChannelWebhookJob::class]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/' . $this->mediaDirectory));

        parent::tearDown();
    }

    /**
     * A blob with its bytes on the disk the erasure deletes from.
     */
    protected function blobOnDisk(): MediaBlob
    {
        $path = $this->mediaDirectory . '/' . Str::uuid() . '.jpg';

        File::ensureDirectoryExists(dirname(storage_path('app/' . $path)));
        File::put(storage_path('app/' . $path), 'bytes');

        return MediaBlob::query()->create([
            'tenant_id'    => self::TENANT_ID,
            'content_hash' => hash('sha256', (string) Str::uuid()),
            'storage_path' => $path,
            'storage_disk' => 'local',
            'size'         => 5,
            'mime_type'    => 'image/jpeg',
        ]);
    }

    protected function fileOnDisk(MediaSource $source = MediaSource::Conversation, ?MediaBlob $blob = null): MediaFile
    {
        $blob ??= $this->blobOnDisk();
        $file = $this->mediaFile($source, $blob);

        $this->paths[(string) $file->getKey()] = $blob->storage_path;

        return $file;
    }

    protected function bytesExist(MediaFile $file): bool
    {
        return File::exists(storage_path('app/' . $this->paths[(string) $file->getKey()]));
    }

    protected function rowExists(MediaFile $file): bool
    {
        return null !== MediaFile::query()->withTrashed()->find($file->getKey());
    }

    /**
     * Runs the callback as a request in the tenant would, with the erasure job held back, and returns the one erasure
     * it started.
     *
     * @param  Closure(): void  $delete
     */
    protected function deleteAndTakeErasure(Closure $delete): DataErasure
    {
        Queue::fake();

        $this->inTenant($delete);

        Queue::assertPushed(EraseOwnerDataJob::class, 1);

        return DataErasure::query()->sole();
    }

    protected function runUntilDone(DataErasure $erasure): DataErasure
    {
        for ($segment = 0; $segment < 100; ++$segment) {
            Queue::fake();
            $this->app->call([new EraseOwnerDataJob(self::TENANT_ID, (string) $erasure->getKey()), 'handle']);

            if ([] === Queue::pushed(EraseOwnerDataJob::class)->all()) {
                return $erasure->fresh() ?? $erasure;
            }
        }

        $this->fail('The erasure did not finish in 100 segments.');
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     *
     * @return T
     */
    protected function inTenant(Closure $callback): mixed
    {
        $tenant = $this->app->make(TenantRepositoryInterface::class)->getById(self::TENANT_ID);

        return $this->app->make(TenantSwitcher::class)->runForTenant($tenant, $callback);
    }
}
