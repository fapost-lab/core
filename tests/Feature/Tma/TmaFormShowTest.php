<?php

declare(strict_types=1);

namespace Tests\Feature\Tma;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Channels\Models\Channel;
use App\Domains\Contact\Models\Contact;
use App\Domains\Flow\Enums\FlowSessionStatus;
use App\Domains\Flow\Models\FlowDefinition;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\State\SystemStateKeys;
use App\Domains\Forms\DTOs\FormLinkBinding;
use App\Domains\Forms\Enums\FormLinkAudience;
use App\Domains\Forms\Models\Form;
use App\Domains\Forms\Models\FormLinkTokenUse;
use App\Domains\Forms\Repositories\FormRepository;
use App\Domains\Forms\Services\FormLinkTokenService;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Settings\TenantSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\FeatureTestCase;
use Tests\Support\TelegramInitDataSigner;

/**
 * Opening a form in the Telegram Mini App: `GET tma/api/forms/{form}?token=...`.
 *
 * A session parked `waiting_input` at a `form` node, as in FormSubmissionEndpointsTest, is opened with the link the
 * node sent. The contact sees the version the marker recorded in their language, and opening writes nothing.
 */
final class TmaFormShowTest extends FeatureTestCase
{
    private const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    private const string NODE_ID = 'form-1';

    private const string BOT_TOKEN = '123456:feature-bot-token';

    private const string MARKER = SystemStateKeys::FORM_PREFIX . '.' . self::NODE_ID;

    private Assistant $assistant;

    private Contact $contact;

    private Form $form;

    private FlowSession $session;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(TenantContextInterface::class)->set(Tenant::query()->firstOrFail());

        $this->assistant = Assistant::factory()->create(['tenant_id' => self::TENANT_ID, 'default_language' => 'en']);
        $this->contact   = Contact::factory()->forTenant(self::TENANT_ID)->create(['external_id' => '42', 'language' => 'en']);
        $this->form      = $this->app->make(FormRepository::class)->create(
            (string) $this->assistant->getKey(),
            'Internal signup name',
            ['fields' => [
                ['id' => 'f_name', 'type' => 'text', 'label' => ['en' => 'Name', 'de' => 'Name DE'], 'required' => true],
                ['id' => 'f_age', 'type' => 'number', 'label' => ['en' => 'Age']],
                ['id' => 'f_cv', 'type' => 'file', 'label' => ['en' => 'CV'], 'validation' => ['accept' => ['documents']]],
            ]],
        );

        $this->park(FormLinkAudience::Telegram);
    }

    public function test_it_shows_the_version_the_session_was_sent_not_the_forms_current_one(): void
    {
        $this->app->make(FormRepository::class)->updateSchema(
            $this->form,
            ['fields' => [['id' => 'f_other', 'type' => 'text', 'label' => ['en' => 'Other']]]],
        );

        $response = $this->open($this->token());

        $response->assertOk()
            ->assertJsonPath('id', (string) $this->form->getKey())
            ->assertJsonPath('language', 'en')
            ->assertJsonCount(3, 'fields')
            ->assertJsonPath('fields.0.id', 'f_name')
            ->assertJsonPath('fields.0.label', 'Name')
            ->assertJsonPath('fields.1.id', 'f_age')
            ->assertJsonMissingPath('title');
    }

    public function test_a_file_field_carries_the_mime_types_the_server_takes_for_it(): void
    {
        $response = $this->open($this->token())->assertOk();

        $accepted = $response->json('accept.f_cv');

        $this->assertIsArray($accepted);
        $this->assertContains('application/pdf', $accepted);
        $this->assertNotContains('image/png', $accepted);
        $this->assertSame(['f_cv'], array_keys($response->json('accept')));
    }

    public function test_the_texts_come_in_the_contacts_language(): void
    {
        $this->contact->forceFill(['language' => 'de'])->save();

        $this->open($this->token())
            ->assertOk()
            ->assertJsonPath('language', 'de')
            ->assertJsonPath('fields.0.label', 'Name DE')
            ->assertJsonPath('fields.1.label', 'Age');
    }

    public function test_it_is_refused_to_anyone_but_the_sessions_contact_on_its_assistants_bot(): void
    {
        $token = $this->token();

        $this->contact->forceFill(['external_id' => '777'])->save();
        $this->open($token)->assertForbidden();

        $this->contact->forceFill(['external_id' => '42'])->save();
        $this->createChannel(['token' => '999:other-bot']);
        $this->open($token, '999:other-bot')->assertForbidden();

        $this->open($token)->assertOk();
    }

    public function test_another_form_a_hosted_link_and_a_garbage_token_are_not_found(): void
    {
        $this->open($this->token(), formId: (string) Str::uuid())->assertNotFound();
        $this->open($this->token(FormLinkAudience::Hosted))->assertNotFound();
        $this->open('v1.garbage.token')->assertNotFound();
    }

    public function test_an_expired_link_is_gone(): void
    {
        $token = $this->token(FormLinkAudience::Telegram, 60);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(2));
        $this->open($token)->assertStatus(410)->assertJsonPath('status', 'expired');
        CarbonImmutable::setTestNow();
    }

    public function test_an_expired_link_speaks_the_contacts_language_not_the_tenants(): void
    {
        $this->contact->forceFill(['language' => 'ru'])->save();
        $token = $this->token(FormLinkAudience::Telegram, 60);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(2));
        $this->open($token)
            ->assertStatus(410)
            ->assertJsonPath('language', 'ru')
            ->assertJsonPath('texts.expired_title', 'Срок действия ссылки истёк');
        CarbonImmutable::setTestNow();
    }

    public function test_an_expired_link_of_another_tenant_is_not_found(): void
    {
        $foreign = $this->app->make(FormLinkTokenService::class)->issue(
            new FormLinkBinding('00000000-0000-0000-0000-000000000002', (string) $this->session->getKey(), self::NODE_ID, 1),
            FormLinkAudience::Telegram,
            60,
        )->token;

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(2));
        $this->open($foreign)->assertNotFound();
        CarbonImmutable::setTestNow();
    }

    public function test_a_session_that_moved_on_or_a_link_already_answered_is_a_conflict(): void
    {
        $token = $this->token();

        $this->session->forceFill(['status' => FlowSessionStatus::Completed])->save();
        $this->open($token)->assertConflict()->assertJsonPath('status', 'closed');
        $this->session->forceFill(['status' => FlowSessionStatus::WaitingInput])->save();

        $state = $this->session->state;
        data_set($state, self::MARKER . '.submission', ['id' => 'x', 'answers' => []]);
        $this->session->forceFill(['state' => $state])->save();
        $this->open($token)->assertConflict();
    }

    public function test_a_used_link_is_a_conflict(): void
    {
        Queue::fake();
        $token = $this->token();

        $this->postJson('/tma/api/forms/' . $this->form->getKey() . '/submit', ['token' => $token, 'answers' => ['f_name' => 'Jane']], $this->headers())->assertOk();
        // Taken by the run or not, the answered link is no longer a form to fill in.
        $this->open($token)->assertConflict();
    }

    public function test_a_shown_form_carries_the_screens_texts_in_the_contacts_language(): void
    {
        $this->open($this->token())
            ->assertOk()
            ->assertJsonPath('language', 'en')
            ->assertJsonPath('texts.submit', 'Send')
            ->assertJsonPath('texts.required_missing', 'Fill in all required fields to send the form.')
            ->assertJsonPath('texts.forbidden_body', 'This form was sent to someone else.');

        $this->contact->forceFill(['language' => 'ru'])->save();

        $this->open($this->token())
            ->assertOk()
            ->assertJsonPath('language', 'ru')
            ->assertJsonPath('texts.submit', 'Отправить')
            ->assertJsonPath('texts.incomplete_body', 'Откройте форму из сообщения ещё раз.');
    }

    public function test_a_refusal_after_the_link_is_read_carries_the_texts_in_the_contacts_language(): void
    {
        $token = $this->token();
        $this->contact->forceFill(['language' => 'uk'])->save();
        $this->session->forceFill(['status' => FlowSessionStatus::Completed])->save();

        $this->open($token)
            ->assertConflict()
            ->assertJsonPath('status', 'closed')
            ->assertJsonPath('language', 'uk')
            ->assertJsonPath('texts.closed_title', 'Ця форма закрита');
    }

    public function test_a_refusal_before_the_contact_is_known_speaks_the_tenants_base_language(): void
    {
        $this->contentBaseLanguage('ru');

        $this->open('v1.garbage.token')
            ->assertNotFound()
            ->assertJsonPath('language', 'ru')
            ->assertJsonPath('texts.not_found_title', 'Эта ссылка не работает');

        $this->contact->forceFill(['external_id' => '777'])->save();
        $this->open($this->token())
            ->assertForbidden()
            ->assertJsonPath('status', 'forbidden')
            ->assertJsonPath('language', 'ru')
            ->assertJsonPath('texts.forbidden_title', 'Эта форма не для вас');
    }

    public function test_a_missing_token_is_refused_with_the_texts_in_the_base_language(): void
    {
        $this->getJson('/tma/api/forms/' . $this->form->getKey(), $this->headers())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['token'])
            ->assertJsonPath('language', 'en')
            ->assertJsonPath('texts.incomplete_title', 'This link is incomplete')
            ->assertJsonPath('texts.incomplete_body', 'Open the form from the message again.');

        $this->contentBaseLanguage('uk');

        $this->getJson('/tma/api/forms/' . $this->form->getKey(), $this->headers())
            ->assertUnprocessable()
            ->assertJsonPath('texts.incomplete_body', 'Відкрийте форму з повідомлення ще раз.');
    }

    public function test_the_open_route_is_throttled(): void
    {
        $route = Route::getRoutes()->match(Request::create('/tma/api/forms/x', 'GET'));

        $this->assertContains('throttle:60,1,forms-open', $route->gatherMiddleware());
    }

    public function test_it_asks_for_the_token(): void
    {
        $this->getJson('/tma/api/forms/' . $this->form->getKey(), $this->headers())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['token']);
    }

    public function test_opening_writes_nothing_and_may_be_repeated(): void
    {
        $token   = $this->token();
        $version = $this->session->version;
        $state   = $this->session->state;

        $this->open($token)->assertOk();
        $this->open($token)->assertOk();

        $this->assertSame(0, FormLinkTokenUse::query()->count());
        $this->assertSame($version, $this->session->refresh()->version);
        $this->assertEquals($state, $this->session->state);
        $this->assertSame(FlowSessionStatus::WaitingInput, $this->session->status);
    }

    public function test_a_submission_may_leave_an_optional_number_field_empty(): void
    {
        Queue::fake();

        $this->postJson(
            '/tma/api/forms/' . $this->form->getKey() . '/submit',
            ['token' => $this->token(), 'answers' => ['f_name' => 'Jane', 'f_age' => '']],
            $this->headers(),
        )->assertOk()->assertJsonPath('status', 'accepted');

        $this->assertSame('Jane', data_get($this->session->refresh()->state, self::MARKER . '.submission.answers.f_name'));
    }

    private function contentBaseLanguage(string $language): void
    {
        TenantSettings::fake(['content_base_language' => $language]);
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

        $this->createChannel(['token' => self::BOT_TOKEN, 'assistant_id' => $this->assistant->getKey()]);
    }

    private function token(FormLinkAudience $audience = FormLinkAudience::Telegram, int $ttlSeconds = 3600): string
    {
        return $this->app->make(FormLinkTokenService::class)->issue(
            new FormLinkBinding(self::TENANT_ID, (string) $this->session->getKey(), self::NODE_ID, 1),
            $audience,
            $ttlSeconds,
        )->token;
    }

    private function open(string $token, ?string $botToken = null, ?string $formId = null): TestResponse
    {
        return $this->getJson(
            '/tma/api/forms/' . ($formId ?? (string) $this->form->getKey()) . '?token=' . urlencode($token),
            $this->headers($botToken),
        );
    }

    /**
     * @return array{X-Telegram-Init-Data: string}
     */
    private function headers(?string $botToken = null): array
    {
        return ['X-Telegram-Init-Data' => TelegramInitDataSigner::freshFor($botToken ?? self::BOT_TOKEN)];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createChannel(array $attributes): Channel
    {
        return Channel::withoutEvents(fn (): Channel => Channel::factory()->create($attributes));
    }
}
