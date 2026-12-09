<?php

declare(strict_types=1);

namespace Tests\Feature\Forms;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Assistant\Models\Assistant;
use App\Domains\Contact\Models\Contact;
use App\Domains\Flow\DTOs\FlowValidationErrorDto;
use App\Domains\Flow\Services\ValidateFlowService;
use App\Domains\Forms\Jobs\DeleteFormFilesJob;
use App\Domains\Forms\Jobs\PruneFormUploadsJob;
use App\Domains\Forms\Models\Form;
use App\Domains\Forms\Models\FormUpload;
use App\Domains\Forms\Repositories\FormUploadRepository;
use App\Domains\Forms\Services\FormAuthoringService;
use App\Domains\Media\Contracts\MediaIngestorInterface;
use App\Domains\Media\Enums\MediaSource;
use App\Domains\Media\Models\MediaBlob;
use App\Domains\Media\Models\MediaFile;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\FeatureTestCase;

/**
 * What happens to a form's uploaded files outside the submission: the hourly prune of those nobody claimed, the removal
 * of a deleted form's files after its transaction commits, and the refusal to map a file field to the contact's profile.
 */
final class FormUploadLifecycleTest extends FeatureTestCase
{
    private const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    private Assistant $assistant;

    private Contact $contact;

    private Form $form;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(TenantContextInterface::class)->set(Tenant::query()->firstOrFail());

        $this->assistant = Assistant::factory()->create(['tenant_id' => self::TENANT_ID]);
        $this->app->make(CurrentAssistantInterface::class)->set($this->assistant);
        $this->contact = Contact::factory()->forTenant(self::TENANT_ID)->create();
        $this->form    = $this->app->make(FormAuthoringService::class)->create('Application', ['fields' => [
            ['id' => 'f_name', 'type' => 'text', 'label' => ['en' => 'Name']],
            ['id' => 'f_cv', 'type' => 'file', 'label' => ['en' => 'CV']],
        ]]);
    }

    public function test_the_prune_removes_only_unclaimed_uploads_whose_link_is_over_and_their_files(): void
    {
        $abandoned = $this->upload('abandoned', claimed: false, expiresIn: -10);
        $claimed   = $this->upload('claimed', claimed: true, expiresIn: -10);
        $waiting   = $this->upload('waiting', claimed: false, expiresIn: 3600);
        // Same content as the abandoned file: it shares its blob, which must stay for this one.
        $sharing = $this->upload('abandoned', claimed: false, expiresIn: 3600);

        $this->app->call([new PruneFormUploadsJob(), 'handle']);

        $this->assertNull(FormUpload::query()->find($abandoned->getKey()));
        $this->assertNull(MediaFile::query()->withTrashed()->find($abandoned->media_file_id));
        foreach ([$claimed, $waiting, $sharing] as $kept) {
            $this->assertNotNull(FormUpload::query()->find($kept->getKey()));
            $this->assertNotNull(MediaFile::query()->find($kept->media_file_id));
        }

        $this->assertSame(3, MediaBlob::query()->count(), 'The shared blob stays for the file that still uses it.');
    }

    public function test_the_prune_leaves_a_file_that_is_not_a_form_upload_alone(): void
    {
        $other = $this->app->make(MediaIngestorInterface::class)->ingestUpload($this->realFile('x.pdf', 'other'), MediaSource::Conversation);
        $row   = $this->upload('mine', claimed: false, expiresIn: -10);
        // A row that wrongly points at a conversation file (never written by the platform) must not delete it.
        FormUpload::query()->whereKey($row->getKey())->update(['media_file_id' => $other->getKey()]);

        $this->app->call([new PruneFormUploadsJob(), 'handle']);

        $this->assertNull(FormUpload::query()->find($row->getKey()));
        $this->assertNotNull(MediaFile::query()->find($other->getKey()));
    }

    public function test_deleting_a_form_removes_the_files_uploaded_for_it_after_the_commit(): void
    {
        $claimed   = $this->upload('one', claimed: true, expiresIn: -10);
        $unclaimed = $this->upload('two', claimed: false, expiresIn: 3600);

        Queue::fake();
        $this->app->make(FormAuthoringService::class)->delete($this->form);

        $this->assertSame(0, FormUpload::query()->count(), 'The rows go with the form.');
        $this->assertSame(2, MediaFile::query()->count(), 'The files are still there until the job runs.');
        Queue::assertPushed(DeleteFormFilesJob::class, function (DeleteFormFilesJob $job) use ($claimed, $unclaimed): bool {
            $ids = $job->mediaFileIds;
            sort($ids);
            $expected = [$claimed->media_file_id, $unclaimed->media_file_id];
            sort($expected);

            return self::TENANT_ID === $job->tenantId && $ids === $expected && 'messaging.system' === $job->queue;
        });

        $job = Queue::pushed(DeleteFormFilesJob::class)->firstOrFail();
        $this->app->call([$job, 'handle']);

        $this->assertSame(0, MediaFile::query()->withTrashed()->count());
        $this->assertSame(0, MediaBlob::query()->count());
    }

    public function test_a_form_without_uploads_queues_no_job(): void
    {
        Queue::fake();
        $this->app->make(FormAuthoringService::class)->delete($this->form);

        Queue::assertNotPushed(DeleteFormFilesJob::class);
    }

    public function test_publishing_refuses_a_contact_mapping_on_a_file_field(): void
    {
        $config = [
            'form_id'      => (string) $this->form->getKey(),
            'text'         => 'Fill in',
            'button_label' => 'Open',
            'ttl_seconds'  => 3600,
        ];

        $issues = $this->mappingIssues($config + ['contact_mapping' => ['f_cv' => 'contact.cv', 'f_name' => 'contact.first_name']]);

        $this->assertSame(['contact_mapping_file_field'], array_map(static fn ($issue): string => $issue->code, $issues));
        $this->assertSame('nodes.form.config.contact_mapping.f_cv', $issues[0]->path);

        // The issue is shown in the staff member's language by its code.
        $this->assertSame($issues[0]->message, trans('builder.node_issues.types.form.contact_mapping_file_field', ['field' => 'f_cv'], 'en'));
        foreach (['ru', 'uk'] as $locale) {
            $this->assertTrue(Lang::has('builder.node_issues.types.form.contact_mapping_file_field', $locale, false));
        }
        $this->assertSame([], $this->mappingIssues($config + ['contact_mapping' => ['f_name' => 'contact.first_name']]));
    }

    /**
     * @param  array<string, mixed>  $config
     *
     * @return list<FlowValidationErrorDto>
     */
    private function mappingIssues(array $config): array
    {
        $result = $this->app->make(ValidateFlowService::class)->execute(
            nodes: ['form' => ['id' => 'form', 'type' => 'form', 'version' => 2, 'config' => $config]],
            triggers: [['type' => 'message', 'is_active' => true, 'priority' => 100, 'config' => ['keywords' => ['hi']]]],
            assistantId: (string) $this->assistant->getKey(),
        );

        return array_values(array_filter(
            $result->errors,
            static fn (FlowValidationErrorDto $error): bool => str_starts_with($error->code, 'contact_mapping_file'),
        ));
    }

    private function upload(string $content, bool $claimed, int $expiresIn): FormUpload
    {
        $file = $this->app->make(MediaIngestorInterface::class)->ingestUpload($this->realFile('cv.pdf', $content), MediaSource::Form);
        $now  = CarbonImmutable::now();

        $upload = $this->app->make(FormUploadRepository::class)->create(
            self::TENANT_ID,
            (string) Str::uuid(),
            (string) $this->form->getKey(),
            (string) $this->contact->getKey(),
            'f_cv',
            (string) $file->getKey(),
            (int) $file->blob->size,
            $now->addSeconds($expiresIn),
            $now,
        );

        if ($claimed) {
            $upload->forceFill(['claimed_at' => $now])->save();
        }

        return $upload;
    }

    private function realFile(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, "%PDF-1.4\n" . $content);

        return new UploadedFile($path, $name, null, null, true);
    }
}
