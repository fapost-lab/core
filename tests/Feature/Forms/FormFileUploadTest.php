<?php

declare(strict_types=1);

namespace Tests\Feature\Forms;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Channels\Models\Channel;
use App\Domains\Contact\Models\ChannelContact;
use App\Domains\Contact\Models\Contact;
use App\Domains\Conversation\Contracts\ConversationLoggerInterface;
use App\Domains\Conversation\DTO\MessageLogEntry;
use App\Domains\Conversation\Enums\DeliveryStatus;
use App\Domains\Flow\Enums\FlowSessionStatus;
use App\Domains\Flow\Models\FlowDefinition;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\State\SystemStateKeys;
use App\Domains\Forms\DTOs\FormLinkBinding;
use App\Domains\Forms\Enums\FormLinkAudience;
use App\Domains\Forms\Models\Form;
use App\Domains\Forms\Models\FormLinkTokenUse;
use App\Domains\Forms\Models\FormSubmission;
use App\Domains\Forms\Models\FormUpload;
use App\Domains\Forms\Repositories\FormRepository;
use App\Domains\Forms\Services\FormLinkTokenService;
use App\Domains\Forms\Validation\FormUploadLimits;
use App\Domains\Media\Enums\MediaSource;
use App\Domains\Media\Models\MediaFile;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\FeatureTestCase;
use Tests\Support\TelegramInitDataSigner;

/**
 * A form's file field: the upload endpoints (`POST f/upload`, `POST tma/api/forms/{form}/upload`) that take a file before
 * the submission and answer with a handle, the limits and the content check they apply, and the submission's claim of
 * the handles — descriptors in the session's state, the stored submission and the transcript, a foreign handle a 422 on
 * its field that burns no link.
 */
final class FormFileUploadTest extends FeatureTestCase
{
    private const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    private const string NODE_ID = 'form-1';

    private const string BOT_TOKEN = '123456:feature-bot-token';

    private const string MARKER = SystemStateKeys::FORM_PREFIX . '.' . self::NODE_ID;

    private const string PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    private Assistant $assistant;

    private Contact $contact;

    private Form $form;

    private FlowSession $session;

    /** @var list<MessageLogEntry> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(TenantContextInterface::class)->set(Tenant::query()->firstOrFail());

        $this->assistant = Assistant::factory()->create(['tenant_id' => self::TENANT_ID, 'default_language' => 'en']);
        $this->contact   = Contact::factory()->forTenant(self::TENANT_ID)->create(['external_id' => '42']);
        $this->form      = $this->app->make(FormRepository::class)->create(
            (string) $this->assistant->getKey(),
            'Application',
            ['fields' => [
                ['id' => 'f_name', 'type' => 'text', 'label' => ['en' => 'Name']],
                ['id' => 'f_cv', 'type' => 'file', 'label' => ['en' => 'CV'], 'validation' => ['max_files' => 2, 'max_size_mb' => 1, 'accept' => ['documents']]],
                ['id' => 'f_photo', 'type' => 'file', 'label' => ['en' => 'Photo'], 'validation' => ['accept' => ['images']]],
                ['id' => 'f_default', 'type' => 'file', 'label' => ['en' => 'Anything']],
            ]],
        );

        $this->recordTranscript();
    }

    /**
     * @return array<string, array{string, string, string}> the field, the file's name and its content
     */
    public static function refusedFiles(): array
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

        return [
            'an SVG under a .pdf name'            => ['f_cv', 'cv.pdf', $svg],
            'HTML under a .pdf name'              => ['f_cv', 'cv.pdf', '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>'],
            'an SVG under a .png name'            => ['f_photo', 'me.png', $svg],
            'a document for an images-only field' => ['f_photo', 'cv.pdf', self::PDF],
            'an image for a documents-only field' => ['f_cv', 'me.png', (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==')],
            'an empty file'                       => ['f_cv', 'cv.pdf', ''],
            'a file over the field\'s size limit' => ['f_cv', 'cv.pdf', self::PDF . '1' . str_repeat('x', 1024 * 1024)],
        ];
    }

    public function test_a_hosted_upload_stores_the_file_and_answers_with_its_handle(): void
    {
        $this->park(FormLinkAudience::Hosted);
        $token = $this->token(FormLinkAudience::Hosted);

        $response = $this->hostedUpload($token, 'f_photo', UploadedFile::fake()->image('me.png', 20, 20));

        $response->assertCreated()->assertJsonStructure(['handle', 'name', 'size', 'mime']);
        $this->assertSame('me.png', $response->json('name'));
        $this->assertSame('image/png', $response->json('mime'));
        $this->assertTrue(Str::isUuid((string) $response->json('handle')));

        $upload = FormUpload::query()->sole();
        $this->assertSame($response->json('handle'), $upload->getKey());
        $this->assertSame($this->tokenId($token, FormLinkAudience::Hosted), $upload->token_id);
        $this->assertSame((string) $this->form->getKey(), $upload->form_id);
        $this->assertSame((string) $this->contact->getKey(), $upload->contact_id);
        $this->assertSame('f_photo', $upload->field_id);
        $this->assertNull($upload->claimed_at);
        $this->assertSame($response->json('size'), $upload->size);
        $this->assertEqualsWithDelta(CarbonImmutable::now()->addHours(2)->getTimestamp(), $upload->expires_at->getTimestamp(), 5);

        $file = MediaFile::query()->sole();
        $this->assertSame($upload->media_file_id, $file->getKey());
        $this->assertSame(MediaSource::Form, $file->source);
    }

    public function test_a_mini_app_upload_is_taken_for_the_contact_the_launch_data_names(): void
    {
        $this->park(FormLinkAudience::Telegram);
        $token = $this->token(FormLinkAudience::Telegram);

        $this->telegramUpload($token, 'f_cv', $this->realFile('cv.pdf', self::PDF))
            ->assertCreated()
            ->assertJsonPath('name', 'cv.pdf')
            ->assertJsonPath('mime', 'application/pdf');

        $this->assertSame(1, FormUpload::query()->count());

        // The same link opened by someone who is not the contact stores nothing.
        $this->contact->update(['external_id' => '7']);
        $this->telegramUpload($token, 'f_cv', $this->realFile('cv2.pdf', self::PDF . 'x'))->assertForbidden();
        $this->assertSame(1, FormUpload::query()->count());
    }

    public function test_the_name_is_only_a_label_and_a_path_in_it_is_dropped(): void
    {
        $this->park(FormLinkAudience::Hosted);
        $token = $this->token(FormLinkAudience::Hosted);

        $this->hostedUpload($token, 'f_cv', $this->realFile("../../etc/\x07passwd.pdf", self::PDF))
            ->assertCreated()
            ->assertJsonPath('name', 'passwd.pdf');

        $blob = MediaFile::query()->sole()->blob;
        $this->assertStringStartsWith('tenants/', $blob->storage_path);
        $this->assertStringNotContainsString('..', $blob->storage_path);
        $this->assertStringEndsWith('.pdf', $blob->storage_path);
    }

    #[DataProvider('refusedFiles')]
    public function test_a_file_the_field_does_not_take_is_refused_by_its_content_and_stores_nothing(string $field, string $name, string $content): void
    {
        $this->park(FormLinkAudience::Hosted);
        $token = $this->token(FormLinkAudience::Hosted);

        $response = $this->hostedUpload($token, $field, $this->realFile($name, $content));

        $response->assertUnprocessable()->assertJsonPath('status', 'invalid');
        $this->assertCount(1, $response->json('errors.file'));
        $this->assertStringNotContainsString('forms.validation', (string) $response->json('errors.file.0'));
        $this->assertSame(0, FormUpload::query()->count());
        $this->assertSame(0, MediaFile::query()->count());
    }

    public function test_the_default_accepts_images_and_documents_and_nothing_else(): void
    {
        $this->park(FormLinkAudience::Hosted);
        $token = $this->token(FormLinkAudience::Hosted);

        $this->hostedUpload($token, 'f_default', UploadedFile::fake()->image('a.jpg'))->assertCreated();
        $this->hostedUpload($token, 'f_default', $this->realFile('a.pdf', self::PDF))->assertCreated();
        $this->hostedUpload($token, 'f_default', $this->realFile('a.zip', "PK\x03\x04" . str_repeat("\0", 64)))->assertUnprocessable();
    }

    public function test_the_bytes_one_link_may_upload_are_budgeted(): void
    {
        $this->park(FormLinkAudience::Hosted);
        $token = $this->token(FormLinkAudience::Hosted);

        $first = $this->hostedUpload($token, 'f_photo', UploadedFile::fake()->image('a.png', 30, 30))->assertCreated();
        config(['forms.uploads.budget_bytes' => (int) $first->json('size') + 10]);
        $this->app->forgetInstance(FormUploadLimits::class);

        $this->hostedUpload($token, 'f_photo', UploadedFile::fake()->image('b.png', 31, 31))->assertUnprocessable()->assertJsonStructure(['errors' => ['file']]);

        $this->assertSame(1, FormUpload::query()->count());
    }

    public function test_uploads_running_side_by_side_cannot_keep_more_than_the_budget(): void
    {
        $this->park(FormLinkAudience::Hosted);
        $token = $this->token(FormLinkAudience::Hosted);
        config(['forms.uploads.budget_bytes' => 100000]);

        // Another upload of the same link lands right after this one's row, so the link is over its budget.
        $raced = false;
        DB::listen(function (QueryExecuted $query) use (&$raced): void {
            if (! $raced && str_starts_with(mb_strtolower($query->sql), 'insert') && str_contains($query->sql, 'form_uploads')) {
                $raced = true;
                FormUpload::query()->update(['size' => 100001]);
            }
        });

        $this->hostedUpload($token, 'f_photo', UploadedFile::fake()->image('a.png', 30, 30))->assertUnprocessable()->assertJsonStructure(['errors' => ['file']]);

        $this->assertTrue($raced);
        $this->assertSame(0, FormUpload::query()->count());
        $this->assertSame(0, MediaFile::query()->count());
    }

    public function test_the_platform_cap_on_a_file_applies_when_the_field_names_no_size(): void
    {
        $this->park(FormLinkAudience::Hosted);
        $token = $this->token(FormLinkAudience::Hosted);
        config(['forms.uploads.max_file_bytes' => 100]);

        $this->hostedUpload($token, 'f_photo', UploadedFile::fake()->image('a.png', 40, 40))->assertUnprocessable();

        $this->assertSame(0, MediaFile::query()->count());
    }

    public function test_a_token_that_is_not_a_good_link_stores_nothing(): void
    {
        $this->park(FormLinkAudience::Hosted);
        $file = UploadedFile::fake()->image('a.png');

        $this->hostedUpload('not-a-token', 'f_photo', $file)->assertNotFound();
        // A Telegram link is not a hosted one.
        $this->hostedUpload($this->token(FormLinkAudience::Telegram), 'f_photo', $file)->assertNotFound();

        $expired = $this->token(FormLinkAudience::Hosted, 60);
        $this->travelTo(now()->addHour());
        $this->hostedUpload($expired, 'f_photo', $file)->assertStatus(410);

        $this->assertSame(0, FormUpload::query()->count());
        $this->assertSame(0, MediaFile::query()->count());
    }

    public function test_a_used_link_or_one_the_session_has_moved_on_from_takes_no_file(): void
    {
        Queue::fake();
        $this->park(FormLinkAudience::Hosted);
        $token  = $this->token(FormLinkAudience::Hosted);
        $handle = (string) $this->hostedUpload($token, 'f_photo', UploadedFile::fake()->image('a.png'))->json('handle');

        $this->hostedSubmit($token, ['f_photo' => [$handle]])->assertOk();
        $this->hostedUpload($token, 'f_photo', UploadedFile::fake()->image('b.png', 12, 12))->assertStatus(409);

        $this->park(FormLinkAudience::Hosted);
        $second = $this->token(FormLinkAudience::Hosted);
        $this->session->update(['status' => FlowSessionStatus::Ended]);
        $this->hostedUpload($second, 'f_photo', UploadedFile::fake()->image('c.png', 13, 13))->assertStatus(409);

        $this->assertSame(1, FormUpload::query()->count());
    }

    public function test_a_field_that_is_not_a_file_field_of_the_form_is_refused(): void
    {
        $this->park(FormLinkAudience::Hosted);
        $token = $this->token(FormLinkAudience::Hosted);

        $this->hostedUpload($token, 'f_name', UploadedFile::fake()->image('a.png'))->assertUnprocessable()->assertJsonStructure(['errors' => ['field']]);
        $this->hostedUpload($token, 'f_missing', UploadedFile::fake()->image('a.png'))->assertUnprocessable()->assertJsonStructure(['errors' => ['field']]);

        $this->assertSame(0, MediaFile::query()->count());
    }

    public function test_a_submission_claims_its_handles_and_every_copy_of_the_answer_holds_descriptors(): void
    {
        Queue::fake();
        $this->park(FormLinkAudience::Hosted);
        $token = $this->token(FormLinkAudience::Hosted);

        $cv    = $this->hostedUpload($token, 'f_cv', $this->realFile('cv.pdf', self::PDF))->assertCreated();
        $photo = $this->hostedUpload($token, 'f_photo', UploadedFile::fake()->image('me.png'))->assertCreated();

        $this->hostedSubmit($token, ['f_name' => 'Ada', 'f_cv' => [$cv->json('handle')], 'f_photo' => [$photo->json('handle')]])->assertOk();

        $cvFile   = MediaFile::query()->whereKey(FormUpload::query()->findOrFail($cv->json('handle'))->media_file_id)->sole();
        $expected = [
            'media_file_id' => (string) $cvFile->getKey(),
            'name'          => 'cv.pdf',
            'kind'          => 'document',
            'mime_type'     => 'application/pdf',
            'size'          => $cv->json('size'),
        ];

        $this->session->refresh();
        $this->assertEquals([$expected], data_get($this->session->state, self::MARKER . '.submission.answers.f_cv'));
        $this->assertSame('image/png', data_get($this->session->state, self::MARKER . '.submission.answers.f_photo.0.mime_type'));

        $stored = FormSubmission::query()->sole();
        $this->assertEquals([$expected], $stored->answers['f_cv']);
        $this->assertNull($stored->answers['f_default']);

        $this->assertCount(1, $this->logged);
        $field = collect($this->logged[0]->payload['fields'])->firstWhere('id', 'f_cv');
        $this->assertSame('file', $field['type']);
        $this->assertSame([['media_file_id' => $expected['media_file_id'], 'name' => 'cv.pdf', 'size' => $expected['size']]], $field['value']);

        // The same files ride on the entry's media column, as ready descriptors: the eraser and the thread read them there.
        $this->assertContains(
            ['media_file_id' => $expected['media_file_id'], 'kind' => 'document', 'mime' => 'application/pdf', 'file_name' => 'cv.pdf', 'size' => $expected['size'], 'status' => 'ready'],
            $this->logged[0]->media,
        );
        $this->assertCount(2, $this->logged[0]->media);

        $this->assertSame(2, FormUpload::query()->whereNotNull('claimed_at')->count());
        $this->assertStringNotContainsString((string) $cv->json('handle'), (string) json_encode([$this->session->state, $stored->answers, $this->logged[0]->payload]));
    }

    public function test_a_handle_of_another_link_or_field_is_a_422_on_its_field_and_burns_no_link(): void
    {
        Queue::fake();
        $this->park(FormLinkAudience::Hosted);
        $foreignToken = $this->token(FormLinkAudience::Hosted);
        $foreign      = (string) $this->hostedUpload($foreignToken, 'f_photo', UploadedFile::fake()->image('a.png'))->json('handle');

        $this->park(FormLinkAudience::Hosted);
        $token = $this->token(FormLinkAudience::Hosted);
        $own   = (string) $this->hostedUpload($token, 'f_photo', UploadedFile::fake()->image('b.png', 11, 11))->json('handle');

        $attempts = [
            'another link\'s handle'      => ['f_photo' => [$foreign]],
            'a handle of another field'   => ['f_cv' => [$own]],
            'a handle nobody issued'      => ['f_photo' => [(string) Str::uuid()]],
            'one good handle and a stray' => ['f_photo' => [$own, $foreign]],
        ];

        foreach ($attempts as $label => $answers) {
            $field    = array_key_first($answers);
            $response = $this->hostedSubmit($token, $answers);

            $response->assertUnprocessable();
            $this->assertCount(1, $response->json("errors.{$field}"), $label);
        }

        $this->assertSame(0, FormLinkTokenUse::query()->count(), 'No link was burned.');
        $this->assertSame(0, FormSubmission::query()->count());
        $this->assertSame(0, FormUpload::query()->whereNotNull('claimed_at')->count());
        $this->session->refresh();
        $this->assertNull(data_get($this->session->state, self::MARKER . '.submission'));

        // The link still takes its own handle.
        $this->hostedSubmit($token, ['f_photo' => [$own]])->assertOk();
    }

    public function test_a_handle_is_claimed_once(): void
    {
        Queue::fake();
        $this->park(FormLinkAudience::Hosted);
        $token  = $this->token(FormLinkAudience::Hosted);
        $handle = (string) $this->hostedUpload($token, 'f_photo', UploadedFile::fake()->image('a.png'))->json('handle');

        $this->hostedSubmit($token, ['f_photo' => [$handle]])->assertOk();
        $claimedAt = FormUpload::query()->sole()->claimed_at;

        // A repeat of the accepted submission is answered as accepted and claims nothing again.
        $this->hostedSubmit($token, ['f_photo' => [$handle]])->assertOk();
        $this->assertEquals($claimedAt, FormUpload::query()->sole()->claimed_at);
        $this->assertSame(1, FormSubmission::query()->count());

        // Another link cannot claim it.
        $this->park(FormLinkAudience::Hosted);
        $this->hostedSubmit($this->token(FormLinkAudience::Hosted), ['f_photo' => [$handle]])->assertUnprocessable();
        $this->assertSame(1, FormSubmission::query()->count());
    }

    public function test_a_claim_lost_between_the_check_and_the_transaction_rolls_the_link_back(): void
    {
        Queue::fake();
        $this->park(FormLinkAudience::Hosted);
        $token  = $this->token(FormLinkAudience::Hosted);
        $handle = (string) $this->hostedUpload($token, 'f_photo', UploadedFile::fake()->image('a.png'))->json('handle');

        // Another submission claims the upload just as this one's transaction marks its link used.
        $raced = false;
        DB::listen(function (QueryExecuted $query) use (&$raced): void {
            if (! $raced && str_contains($query->sql, 'form_link_token_uses') && str_starts_with(mb_strtolower($query->sql), 'insert')) {
                $raced = true;
                FormUpload::query()->update(['claimed_at' => now()]);
            }
        });

        $this->hostedSubmit($token, ['f_photo' => [$handle]])->assertUnprocessable()->assertJsonStructure(['errors' => ['f_photo']]);

        $this->assertTrue($raced);
        $this->assertSame(0, FormLinkTokenUse::query()->count(), 'The mark of use was rolled back with the claim.');
        $this->assertSame(0, FormSubmission::query()->count());
        $this->session->refresh();
        $this->assertNull(data_get($this->session->state, self::MARKER . '.submission'));
    }

    public function test_the_upload_limiter_counts_per_link_and_per_address(): void
    {
        $this->park(FormLinkAudience::Hosted);
        $token = $this->token(FormLinkAudience::Hosted);

        for ($attempt = 1; $attempt <= 20; ++$attempt) {
            $this->hostedUpload($token, 'f_name', UploadedFile::fake()->image('a.png'))->assertUnprocessable();
        }

        $this->hostedUpload($token, 'f_name', UploadedFile::fake()->image('a.png'))->assertTooManyRequests();
        // Another link from the same address is still within the address's 60.
        $this->hostedUpload($this->token(FormLinkAudience::Hosted), 'f_name', UploadedFile::fake()->image('a.png'))->assertUnprocessable();
    }

    private function park(FormLinkAudience $audience): void
    {
        $definition = FlowDefinition::query()->create([
            'tenant_id' => self::TENANT_ID,
            'flow_id'   => (string) Str::uuid(),
            'version'   => 1,
            'name'      => 'Form flow',
            'nodes'     => [
                ['id' => self::NODE_ID, 'type' => 'form', 'version' => 1, 'config' => [
                    'form_id'      => (string) $this->form->getKey(),
                    'text'         => 'Fill it in',
                    'button_label' => 'Open',
                    'ttl_seconds'  => 3600,
                    'save_to'      => ['name' => 'answers', 'storage' => 'session'],
                ]],
                ['id' => 'done', 'type' => 'end', 'version' => 1, 'config' => ['status' => 'success']],
            ],
            'edges'     => [['id' => 'e1', 'from' => self::NODE_ID, 'to' => 'done', 'handle' => 'submitted']],
            'is_active' => true,
        ]);

        $this->session = FlowSession::query()->create([
            'tenant_id'          => self::TENANT_ID,
            'assistant_id'       => $this->assistant->getKey(),
            'contact_id'         => $this->contact->getKey(),
            'flow_definition_id' => $definition->getKey(),
            'flow_version'       => 1,
            'current_node_id'    => self::NODE_ID,
            'state'              => ['system' => ['form' => [self::NODE_ID => [
                'form_id'      => (string) $this->form->getKey(),
                'form_version' => 1,
                'audience'     => $audience->value,
                'expires_at'   => CarbonImmutable::now()->addHour()->toIso8601String(),
            ]]]],
            'status'  => FlowSessionStatus::WaitingInput,
            'version' => 1,
        ]);

        if (null === Channel::query()->where('assistant_id', $this->assistant->getKey())->first()) {
            $channel = Channel::withoutEvents(fn (): Channel => Channel::factory()->create(['token' => self::BOT_TOKEN, 'assistant_id' => $this->assistant->getKey(), 'is_active' => true]));
            ChannelContact::query()->create(['contact_id' => $this->contact->getKey(), 'channel_id' => $channel->getKey(), 'last_interaction_at' => now()]);
        }
    }

    private function token(FormLinkAudience $audience, int $ttlSeconds = 3600): string
    {
        return $this->app->make(FormLinkTokenService::class)->issue(
            new FormLinkBinding(self::TENANT_ID, (string) $this->session->getKey(), self::NODE_ID, 1),
            $audience,
            $ttlSeconds,
        )->token;
    }

    private function tokenId(string $token, FormLinkAudience $audience): string
    {
        return (string) $this->app->make(FormLinkTokenService::class)->inspect($token, $audience)->claims?->tokenId;
    }

    /**
     * A real uploaded file, not the testing fake: the fake reports the type its name suggests, while the server reads it
     * from the content, which is what these tests are about.
     */
    private function realFile(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function hostedUpload(string $token, string $field, UploadedFile $file): TestResponse
    {
        return $this->post('/f/upload', ['token' => $token, 'field' => $field, 'file' => $file], ['Accept' => 'application/json']);
    }

    private function telegramUpload(string $token, string $field, UploadedFile $file): TestResponse
    {
        return $this->post(
            '/tma/api/forms/' . $this->form->getKey() . '/upload',
            ['token' => $token, 'field' => $field, 'file' => $file],
            ['Accept' => 'application/json', 'X-Telegram-Init-Data' => TelegramInitDataSigner::freshFor(self::BOT_TOKEN)],
        );
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    private function hostedSubmit(string $token, array $answers): TestResponse
    {
        return $this->postJson('/f/submit', ['token' => $token, 'answers' => $answers]);
    }

    private function recordTranscript(): void
    {
        $logged = &$this->logged;

        $this->app->instance(ConversationLoggerInterface::class, new class ($logged) implements ConversationLoggerInterface {
            /** @param  list<MessageLogEntry>  $logged */
            public function __construct(private array &$logged)
            {
            }

            public function log(MessageLogEntry $entry): void
            {
                $this->logged[] = $entry;
            }

            public function updateDeliveryStatus(string $channelId, string $providerMessageId, DeliveryStatus $status): void
            {
            }
        });
    }
}
