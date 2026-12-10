<?php

declare(strict_types=1);

namespace Tests\Feature\Forms;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Assistant\Services\StaffAssistantService;
use App\Domains\Contact\Contracts\ContactServiceInterface;
use App\Domains\Contact\Models\Contact;
use App\Domains\Forms\Models\Form;
use App\Domains\Forms\Models\FormSubmission;
use App\Domains\Forms\Repositories\FormRepository;
use App\Domains\Forms\Repositories\FormSubmissionRepository;
use App\Domains\Staff\Enums\Permission;
use App\Domains\Staff\Enums\RoleEnum;
use App\Domains\Staff\Models\User;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Settings\TenantSettings;
use Carbon\CarbonImmutable;
use Database\Seeders\TenantAclSeeder;
use Illuminate\Support\Str;
use Tests\Feature\FeatureTestCase;

/**
 * The form's answers: the CSV an operator downloads from the form's page, and that erasing a contact or removing the
 * form or its assistant removes them.
 */
final class FormAnswersExportTest extends FeatureTestCase
{
    private const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    private Assistant $assistant;

    private Form $form;

    private Contact $contact;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TenantAclSeeder::class);
        $this->app->make(TenantContextInterface::class)->set(Tenant::query()->firstOrFail());

        $settings                        = app(TenantSettings::class);
        $settings->content_base_language = 'en';
        $settings->available_languages   = ['en', 'ru'];
        $settings->save();

        $this->assistant = Assistant::factory()->create(['tenant_id' => self::TENANT_ID]);
        $this->contact   = Contact::factory()->forTenant(self::TENANT_ID)->create(['meta' => ['first_name' => 'Jane', 'last_name' => 'Doe']]);
        $this->form      = $this->app->make(FormRepository::class)->create((string) $this->assistant->getKey(), 'Signup form', ['fields' => [
            ['id' => 'f_name', 'type' => 'text', 'label' => ['en' => 'Name']],
            ['id' => 'f_old', 'type' => 'text', 'label' => ['en' => 'Old field']],
        ]]);
    }

    public function test_the_csv_has_the_columns_of_every_version_and_escapes_what_a_spreadsheet_would_run(): void
    {
        $repository = $this->app->make(FormRepository::class);
        $repository->save($this->form, 'Signup form', ['fields' => [
            ['id' => 'f_name', 'type' => 'text', 'label' => ['en' => 'Full name']],
            ['id' => 'f_tags', 'type' => 'select', 'label' => ['ru' => 'Теги', 'en' => 'Tags'], 'options' => ['a', 'b']],
            ['id' => 'f_news', 'type' => 'checkbox', 'label' => ['en' => 'Newsletter']],
            ['id' => 'f_age', 'type' => 'number', 'label' => ['en' => 'Age']],
        ]], 1);

        $this->submission(1, ['f_name' => 'Old', 'f_old' => 'kept'], '2026-12-01 10:00:00');
        $this->submission(2, ['f_name' => '=HYPERLINK("x")', 'f_tags' => ['a', 'b'], 'f_news' => true, 'f_age' => -3], '2026-12-02 10:00:00');

        $response = $this->actingAs($this->admin())->get("/builder/forms/{$this->form->getKey()}/answers.csv");

        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('form-signup-form-answers-', (string) $response->headers->get('Content-Disposition'));

        $body = $response->streamedContent();
        $this->assertStringStartsWith("\u{FEFF}", $body);

        $rows = $this->parse($body);
        $this->assertSame(
            ['Submitted at', 'Contact ID', 'Contact name', 'Form version', 'Full name', 'Tags', 'Newsletter', 'Age', 'Old field'],
            $rows[0],
        );
        $this->assertSame(
            ['2026-12-01T10:00:00+00:00', (string) $this->contact->getKey(), 'Jane Doe', '1', 'Old', '', '', '', 'kept'],
            $rows[1],
        );
        $this->assertSame(
            ['2026-12-02T10:00:00+00:00', (string) $this->contact->getKey(), 'Jane Doe', '2', "'=HYPERLINK(\"x\")", 'a, b', 'Yes', '-3', ''],
            $rows[2],
        );
        $this->assertCount(3, $rows);
    }

    public function test_a_file_answer_is_the_names_of_its_files_and_never_a_link(): void
    {
        $this->app->make(FormRepository::class)->save($this->form, 'Signup form', ['fields' => [
            ['id' => 'f_cv', 'type' => 'file', 'label' => ['en' => 'CV']],
        ]], 1);

        $file = static fn (string $name): array => ['media_file_id' => (string) Str::uuid(), 'name' => $name, 'kind' => 'document', 'mime_type' => 'application/pdf', 'size' => 10];

        $this->submission(2, ['f_cv' => [$file('cv.pdf'), $file('=cmd.pdf')]], '2026-12-02 10:00:00');

        $body = $this->actingAs($this->admin())->get("/builder/forms/{$this->form->getKey()}/answers.csv")->streamedContent();
        $rows = $this->parse($body);

        $this->assertSame("cv.pdf, =cmd.pdf", $rows[1][4]);
        $this->assertStringNotContainsString('http', $body);
        $this->assertStringNotContainsString('media_file_id', $body);
    }

    public function test_the_stream_re_enters_the_tenant_after_the_request_context_is_gone(): void
    {
        $this->submission(1, ['f_name' => 'Streamed'], '2026-12-01 10:00:00');

        $response = $this->actingAs($this->admin())->get("/builder/forms/{$this->form->getKey()}/answers.csv");

        // In production the body is sent after the request's tenant context has been left.
        $this->app->make(TenantContextInterface::class)->reset();

        $rows = $this->parse($response->streamedContent());

        $this->assertSame('Streamed', $rows[1][4]);
    }

    public function test_another_tenants_submissions_and_contacts_never_appear(): void
    {
        $otherTenant = '00000000-0000-0000-0000-0000000000ff';
        $otherForm   = Form::query()->forceCreate(['tenant_id' => $otherTenant, 'assistant_id' => $this->assistant->getKey(), 'name' => 'x', 'schema' => []]);
        $stranger    = Contact::factory()->forTenant(self::TENANT_ID)->create(['meta' => ['first_name' => 'Stranger']]);

        $this->submission(1, ['f_name' => 'mine'], '2026-12-01 10:00:00');
        // Rows of another tenant under this form's id, and of another form of this assistant.
        $this->app->make(FormSubmissionRepository::class)->record($otherTenant, (string) Str::uuid(), (string) $this->form->getKey(), 1, (string) $stranger->getKey(), ['f_name' => 'foreign'], CarbonImmutable::now());
        $this->app->make(FormSubmissionRepository::class)->record(self::TENANT_ID, (string) Str::uuid(), (string) $otherForm->getKey(), 1, (string) $stranger->getKey(), ['f_name' => 'other form'], CarbonImmutable::now());

        $body = $this->actingAs($this->admin())->get("/builder/forms/{$this->form->getKey()}/answers.csv")->streamedContent();

        $this->assertStringContainsString('mine', $body);
        $this->assertStringNotContainsString('foreign', $body);
        $this->assertStringNotContainsString('other form', $body);
        $this->assertStringNotContainsString('Stranger', $body);
    }

    public function test_submissions_sharing_one_instant_are_paged_once_each_in_id_order(): void
    {
        foreach (['a', 'b', 'c'] as $answer) {
            $this->submission(1, ['f_name' => $answer], '2026-12-01 10:00:00');
        }

        $ids = [];

        foreach ($this->app->make(FormSubmissionRepository::class)->eachForForm(self::TENANT_ID, (string) $this->form->getKey(), 2) as $row) {
            $ids[] = $row->id;
        }

        $sorted = $ids;
        sort($sorted);

        $this->assertCount(3, $ids);
        $this->assertSame($sorted, $ids);
        $this->assertSame(3, count(array_unique($ids)));
    }

    public function test_the_fixed_headers_and_yes_no_follow_the_operators_language(): void
    {
        $this->submission(1, ['f_name' => 'x'], '2026-12-01 10:00:00');
        $admin = $this->admin();

        $rows = $this->parse($this->actingAs($admin)->get("/builder/forms/{$this->form->getKey()}/answers.csv?lang=ru")->streamedContent());

        $this->assertSame(['Отправлено', 'ID контакта', 'Имя контакта', 'Версия формы'], array_slice($rows[0], 0, 4));
    }

    public function test_an_empty_form_downloads_the_header_only(): void
    {
        $rows = $this->parse($this->actingAs($this->admin())->get("/builder/forms/{$this->form->getKey()}/answers.csv")->streamedContent());

        $this->assertCount(1, $rows);
    }

    public function test_who_may_download(): void
    {
        $withoutContacts = User::factory()->create();
        $withoutContacts->givePermissionTo(Permission::ManageForms->value);
        $withoutContacts->assistants()->attach($this->assistant);

        $withoutAssistant = User::factory()->create();
        $withoutAssistant->givePermissionTo(Permission::ManageForms->value);
        $withoutAssistant->givePermissionTo(Permission::ViewContacts->value);

        $allowed = User::factory()->create();
        $allowed->givePermissionTo(Permission::ManageForms->value);
        $allowed->givePermissionTo(Permission::ViewContacts->value);
        $allowed->assistants()->attach($this->assistant);

        $url = "/builder/forms/{$this->form->getKey()}/answers.csv";

        $this->actingAs($withoutContacts)->get($url)->assertForbidden();
        $this->actingAs($withoutAssistant)->get($url)->assertForbidden();
        $this->actingAs($allowed)->get($url)->assertOk();
        $this->get('/builder/forms/' . Str::uuid() . '/answers.csv')->assertNotFound();
    }

    public function test_the_editor_offers_the_download_only_to_who_may_export(): void
    {
        $editor = User::factory()->create();
        $editor->givePermissionTo(Permission::ManageForms->value);
        $editor->assistants()->attach($this->assistant);

        $this->actingAs($editor)->get("/builder/forms/{$this->form->getKey()}")
            ->assertInertia(fn ($page) => $page->where('can.exportAnswers', false));

        $this->actingAs($this->admin())->get("/builder/forms/{$this->form->getKey()}")
            ->assertInertia(fn ($page) => $page
                ->where('can.exportAnswers', true)
                ->where('urls.answers', "/builder/forms/{$this->form->getKey()}/answers.csv"));
    }

    public function test_erasing_the_contact_erases_its_answers_and_leaves_the_others(): void
    {
        $other = Contact::factory()->forTenant(self::TENANT_ID)->create();
        $this->submission(1, ['f_name' => 'a'], '2026-12-01 10:00:00');
        $this->submission(1, ['f_name' => 'b'], '2026-12-01 11:00:00', $other);

        $this->app->make(ContactServiceInterface::class)->delete($this->contact);

        $this->assertSame([(string) $other->getKey()], FormSubmission::query()->pluck('contact_id')->all());
    }

    public function test_deleting_the_assistant_erases_its_forms_answers(): void
    {
        $this->submission(1, ['f_name' => 'a'], '2026-12-01 10:00:00');

        $this->app->make(StaffAssistantService::class)->delete($this->assistant, self::TENANT_ID);

        $this->assertSame(0, FormSubmission::query()->count());
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    private function submission(int $version, array $answers, string $at, ?Contact $contact = null): void
    {
        $this->app->make(FormSubmissionRepository::class)->record(
            self::TENANT_ID,
            (string) Str::uuid(),
            (string) $this->form->getKey(),
            $version,
            (string) ($contact ?? $this->contact)->getKey(),
            $answers,
            CarbonImmutable::parse($at, 'UTC'),
        );
    }

    /**
     * @return list<list<string|null>>
     */
    private function parse(string $body): array
    {
        $stream = fopen('php://memory', 'r+b');
        fwrite($stream, mb_substr($body, 1));
        rewind($stream);

        $rows = [];

        while (false !== ($row = fgetcsv($stream, null, ',', '"', ''))) {
            $rows[] = $row;
        }

        return $rows;
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::Admin->value);

        return $user;
    }
}
