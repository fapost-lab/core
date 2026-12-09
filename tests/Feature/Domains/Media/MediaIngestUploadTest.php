<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Media;

use App\Domains\Media\Contracts\MediaIngestorInterface;
use App\Domains\Media\Contracts\MediaServiceInterface;
use App\Domains\Media\Enums\MediaSource;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\ValueObjects\RuntimeTenant;
use Illuminate\Http\UploadedFile;
use Tests\Feature\FeatureTestCase;

/**
 * `MediaIngestorInterface::ingestUpload()`: a file a person sent over HTTP is stored under a cleaned name, typed from its
 * content, and a `form` file stays out of the media library.
 */
final class MediaIngestUploadTest extends FeatureTestCase
{
    private const string PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(TenantContextInterface::class)->set(new RuntimeTenant(id: '00000000-0000-0000-0000-000000000001', schemaName: 'main'));
    }

    public function test_the_name_is_cleaned_to_a_plain_file_name(): void
    {
        $ingestor = $this->app->make(MediaIngestorInterface::class);

        $this->assertSame('passwd.pdf', $ingestor->ingestUpload($this->file("../../etc/\x07passwd.pdf", 'a'), MediaSource::Form)->name);
        $this->assertSame('report.pdf', $ingestor->ingestUpload($this->file('C:\\Users\\me\\report.pdf', 'b'), MediaSource::Form)->name);
        $this->assertSame('file', $ingestor->ingestUpload($this->file('..', 'c'), MediaSource::Form)->name);
        $this->assertSame(255, mb_strlen($ingestor->ingestUpload($this->file(str_repeat('é', 400) . '.pdf', 'd'), MediaSource::Form)->name));
    }

    public function test_the_stored_object_is_named_for_the_content_not_for_the_name_the_sender_chose(): void
    {
        $media = $this->app->make(MediaIngestorInterface::class)->ingestUpload($this->file('payload.php', 'e'), MediaSource::Form);

        $this->assertSame('application/pdf', $media->blob->mime_type);
        $this->assertStringEndsWith('.pdf', $media->blob->storage_path);
        $this->assertSame(MediaSource::Form, $media->source);
    }

    public function test_a_form_file_is_not_listed_in_the_media_library(): void
    {
        $ingestor = $this->app->make(MediaIngestorInterface::class);
        $ingestor->ingestUpload($this->file('form.pdf', 'f'), MediaSource::Form);
        $ingestor->ingestUpload($this->file('library.pdf', 'g'), MediaSource::Upload);

        $names = $this->app->make(MediaServiceInterface::class)->listFolderContents(null)->pluck('name')->all();

        $this->assertSame(['library.pdf'], $names);
    }

    private function file(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, self::PDF . $content);

        return new UploadedFile($path, $name, null, null, true);
    }
}
