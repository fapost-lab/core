<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure\Erasure;

use App\Domains\Assistant\Services\StaffAssistantService;
use App\Domains\Channels\Services\AssistantChannelService;
use App\Domains\Contact\Contracts\ContactServiceInterface;
use App\Domains\Contact\Models\Contact;
use App\Domains\Forms\Models\Form;
use App\Domains\Forms\Models\FormSubmission;
use App\Domains\Forms\Models\FormUpload;
use App\Domains\Forms\Repositories\FormRepository;
use App\Domains\Forms\Repositories\FormSubmissionRepository;
use App\Domains\Forms\Repositories\FormUploadRepository;
use App\Domains\Media\Enums\MediaSource;
use App\Domains\Media\Models\MediaFile;
use App\Infrastructure\Erasure\Enums\ErasureOwnerType;
use App\Infrastructure\Erasure\Enums\ErasureStatus;
use App\Infrastructure\Erasure\OrphanSweep;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * The files contacts uploaded for a form's file field follow the owner they belong to: a contact's erasure removes the
 * files it uploaded, claimed by a submission or not, together with its submission row, and keeps a blob another
 * contact's file still shares; an assistant's erasure removes the files of its forms; the orphan sweep finds a form
 * file nothing anchors any more.
 */
final class FormUploadErasureTest extends OwnerErasureTestCase
{
    public function test_erasing_a_contact_removes_its_claimed_and_unclaimed_form_files_and_its_submission_but_not_a_shared_blob(): void
    {
        $form      = $this->form($this->assistant());
        $contact   = $this->contact();
        $neighbour = $this->contact();

        $shared           = $this->blobOnDisk();
        $claimedFile      = $this->fileOnDisk(MediaSource::Form, $shared);
        $unclaimedFile    = $this->fileOnDisk(MediaSource::Form);
        $neighbourFile    = $this->fileOnDisk(MediaSource::Form, $shared);
        $neighbourOwnFile = $this->fileOnDisk(MediaSource::Form);

        $claimed       = $this->upload($form, $contact, $claimedFile, claimed: true);
        $unclaimed     = $this->upload($form, $contact, $unclaimedFile, claimed: false);
        $neighbourRow  = $this->upload($form, $neighbour, $neighbourFile, claimed: true);
        $neighbourRow2 = $this->upload($form, $neighbour, $neighbourOwnFile, claimed: false);
        $this->submission($form, $contact, $claimedFile);
        $this->submission($form, $neighbour, $neighbourFile);

        $erasure = $this->deleteAndTakeErasure(fn () => $this->app->make(ContactServiceInterface::class)->delete($contact, null));

        // The contact's deletion already took the rows with it: only the snapshot still names the files.
        $this->assertSame(0, FormUpload::query()->where('contact_id', (string) $contact->getKey())->count());
        $this->assertSame(2, DB::table('data_erasure_targets')->where('kind', 'media_file')->count());

        $done = $this->runUntilDone($erasure);

        $this->assertSame(ErasureStatus::Done, $done->status);
        $this->assertSame(2, $done->counts['media_files']);

        $this->assertFalse($this->rowExists($claimedFile));
        $this->assertFalse($this->rowExists($unclaimedFile));
        $this->assertFalse($this->bytesExist($unclaimedFile), 'A blob only the contact used is removed from the disk.');
        $this->assertSame(0, FormSubmission::query()->where('contact_id', (string) $contact->getKey())->count());
        $this->assertNull(FormUpload::query()->find($claimed->getKey()));
        $this->assertNull(FormUpload::query()->find($unclaimed->getKey()));

        $this->assertTrue($this->rowExists($neighbourFile));
        $this->assertTrue($this->bytesExist($neighbourFile), 'A blob shared with another contact\'s file stays on the disk.');
        $this->assertTrue($this->rowExists($neighbourOwnFile));
        $this->assertTrue($this->bytesExist($neighbourOwnFile));
        $this->assertSame(1, FormSubmission::query()->where('contact_id', (string) $neighbour->getKey())->count());
        $this->assertNotNull(FormUpload::query()->find($neighbourRow->getKey()));
        $this->assertNotNull(FormUpload::query()->find($neighbourRow2->getKey()));
    }

    public function test_erasing_an_assistant_removes_the_files_uploaded_for_its_forms_and_keeps_another_assistants(): void
    {
        $assistant = $this->assistant();
        $other     = $this->assistant();
        $contact   = $this->contact();
        $form      = $this->form($assistant);
        $otherForm = $this->form($other);

        $mine      = $this->fileOnDisk(MediaSource::Form);
        $mineLoose = $this->fileOnDisk(MediaSource::Form);
        $theirs    = $this->fileOnDisk(MediaSource::Form);
        $this->upload($form, $contact, $mine, claimed: true);
        $this->upload($form, $contact, $mineLoose, claimed: false);
        $this->upload($otherForm, $contact, $theirs, claimed: true);

        $erasure = $this->deleteAndTakeErasure(fn () => $this->app->make(StaffAssistantService::class)->delete($assistant, self::TENANT_ID));
        $done    = $this->runUntilDone($erasure);

        $this->assertSame(ErasureStatus::Done, $done->status);
        $this->assertFalse($this->rowExists($mine));
        $this->assertFalse($this->bytesExist($mine));
        $this->assertFalse($this->rowExists($mineLoose));
        $this->assertTrue($this->rowExists($theirs));
        $this->assertTrue($this->bytesExist($theirs));
        $this->assertSame(1, FormUpload::query()->count());
    }

    public function test_erasing_a_channel_keeps_a_form_file_its_upload_row_anchors_until_the_contact_is_erased(): void
    {
        $assistant = $this->assistant();
        $channel   = $this->channel($assistant);
        $form      = $this->form($assistant);
        $contact   = $this->contact();
        $thread    = $this->thread($contact, $assistant, $channel);

        $file = $this->fileOnDisk(MediaSource::Form);
        $this->upload($form, $contact, $file, claimed: true);
        $this->submission($form, $contact, $file);
        $this->message($thread, [['media_file_id' => (string) $file->getKey()]]);

        $erasure = $this->deleteAndTakeErasure(fn () => $this->app->make(AssistantChannelService::class)->delete($channel, self::TENANT_ID));
        $done    = $this->runUntilDone($erasure);

        $this->assertSame(ErasureStatus::Done, $done->status);
        $this->assertSame(0, DB::table('conversation_messages')->where('channel_id', $channel->getKey())->count());
        $this->assertTrue($this->rowExists($file), 'The transcript entry is gone, the claimed upload row still anchors the file.');
        $this->assertTrue($this->bytesExist($file));
        $this->assertSame(1, FormUpload::query()->where('media_file_id', $file->getKey())->count());
        $this->assertSame(1, FormSubmission::query()->where('contact_id', (string) $contact->getKey())->count());

        Queue::fake();
        $this->inTenant(fn () => $this->app->make(ContactServiceInterface::class)->delete($contact, null));
        $contactErasure = \App\Infrastructure\Erasure\DataErasure::query()->where('owner_type', ErasureOwnerType::Contact->value)->sole();
        $this->runUntilDone($contactErasure);

        $this->assertFalse($this->rowExists($file), 'Erasing the contact removes the file the row anchored.');
        $this->assertFalse($this->bytesExist($file));
    }

    public function test_the_orphan_sweep_finds_a_form_file_no_upload_row_anchors(): void
    {
        $form    = $this->form($this->assistant());
        $contact = $this->contact();

        $anchored = $this->fileOnDisk(MediaSource::Form);
        $this->upload($form, $contact, $anchored, claimed: true);
        $orphan   = $this->fileOnDisk(MediaSource::Form);
        $fresh    = $this->fileOnDisk(MediaSource::Form);
        $input    = $this->fileOnDisk(MediaSource::InputNode);
        $uploaded = $this->fileOnDisk(MediaSource::Upload);

        // The anchored and the fresh file are as young as a file being written; only the orphan is old.
        foreach ([$orphan, $input, $uploaded, $anchored] as $old) {
            DB::table('media_files')->where('id', $old->getKey())->update(['created_at' => CarbonImmutable::now()->subHours(3)]);
        }

        Queue::fake();
        $this->inTenant(fn () => $this->app->make(OrphanSweep::class)->begin(self::TENANT_ID));
        $erasure = \App\Infrastructure\Erasure\DataErasure::query()->where('owner_type', ErasureOwnerType::Orphans->value)->sole();

        $done = $this->runUntilDone($erasure);

        $this->assertSame(ErasureStatus::Done, $done->status);
        $this->assertFalse($this->rowExists($orphan));
        $this->assertFalse($this->bytesExist($orphan));
        $this->assertTrue($this->rowExists($anchored), 'A file a row anchors stays.');
        $this->assertTrue($this->rowExists($fresh), 'A file young enough to be mid-upload stays.');
        $this->assertTrue($this->rowExists($input), 'Only the form source is this phase\'s.');
        $this->assertTrue($this->rowExists($uploaded));
        $this->assertSame(1, MediaFile::query()->where('source', MediaSource::Form->value)->where('id', $anchored->getKey())->count());
    }

    private function form(\App\Domains\Assistant\Models\Assistant $assistant): Form
    {
        return $this->inTenant(fn (): Form => $this->app->make(FormRepository::class)->create(
            (string) $assistant->getKey(),
            'Application',
            ['fields' => [['id' => 'f_cv', 'type' => 'file', 'label' => ['en' => 'CV']]]],
        ));
    }

    private function upload(Form $form, Contact $contact, MediaFile $file, bool $claimed): FormUpload
    {
        $now = CarbonImmutable::now();

        return $this->inTenant(function () use ($form, $contact, $file, $claimed, $now): FormUpload {
            $upload = $this->app->make(FormUploadRepository::class)->create(
                self::TENANT_ID,
                (string) Str::uuid(),
                (string) $form->getKey(),
                (string) $contact->getKey(),
                'f_cv',
                (string) $file->getKey(),
                5,
                $now->addHour(),
                $now,
            );

            if ($claimed) {
                $upload->forceFill(['claimed_at' => $now])->save();
            }

            return $upload;
        });
    }

    private function submission(Form $form, Contact $contact, MediaFile $file): void
    {
        $this->app->make(FormSubmissionRepository::class)->record(
            self::TENANT_ID,
            (string) Str::uuid(),
            (string) $form->getKey(),
            1,
            (string) $contact->getKey(),
            ['f_cv' => [['media_file_id' => (string) $file->getKey(), 'name' => 'cv.pdf', 'kind' => 'document', 'mime_type' => 'application/pdf', 'size' => 5]]],
            CarbonImmutable::now(),
        );
    }
}
