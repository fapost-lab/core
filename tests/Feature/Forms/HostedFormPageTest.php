<?php

declare(strict_types=1);

namespace Tests\Feature\Forms;

use App\Domains\Assistant\Models\Assistant;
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
use App\Http\Requests\SubmitFormRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Feature\FeatureTestCase;

/**
 * The hosted form page, `GET f/{token}`: what a contact sees when they open the link a `form` node sent outside
 * Telegram.
 *
 * A session parked `waiting_input` at a `form` node with a `hosted` marker is opened with its link. The page shows the
 * version the marker recorded, in the contact's language, and writes nothing; a link that is used, expired or not this
 * session's shows a page that says so.
 */
final class HostedFormPageTest extends FeatureTestCase
{
    private const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    private const string NODE_ID = 'form-1';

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
                ['id' => 'f_name', 'type' => 'text', 'label' => ['en' => 'Name', 'ru' => 'Имя'], 'required' => true],
                ['id' => 'f_cv', 'type' => 'file', 'label' => ['en' => 'CV'], 'validation' => ['accept' => ['documents']]],
            ]],
        );

        $this->park(FormLinkAudience::Hosted);
    }

    public function test_it_shows_the_version_the_session_was_sent_not_the_forms_current_one(): void
    {
        $this->app->make(FormRepository::class)->updateSchema(
            $this->form,
            ['fields' => [['id' => 'f_other', 'type' => 'text', 'label' => ['en' => 'Other']]]],
        );
        $token = $this->token();

        $response = $this->open($token);

        $response->assertOk()
            ->assertSee('id="hosted-form"', false)
            ->assertSee('"f_name"', false)
            ->assertDontSee('f_other')
            ->assertDontSee('Internal signup name');

        $payload = $this->payload($response);
        $this->assertSame($token, $payload['token']);
        $this->assertSame('/f/submit', $payload['submitUrl']);
        $this->assertSame('en', $payload['language']);
        $this->assertSame('Name', $payload['fields'][0]['label']);
        $this->assertSame('Send', $payload['texts']['submit']);
    }

    public function test_a_file_field_carries_the_mime_types_the_server_takes_for_it(): void
    {
        $payload = $this->payload($this->open($this->token()));

        $this->assertIsArray($payload['accept']['f_cv']);
        $this->assertContains('application/pdf', $payload['accept']['f_cv']);
        $this->assertNotContains('image/png', $payload['accept']['f_cv']);
        $this->assertSame(['f_cv'], array_keys($payload['accept']));
    }

    public function test_the_texts_come_in_the_contacts_language(): void
    {
        $this->contact->forceFill(['language' => 'ru'])->save();

        $response = $this->open($this->token());

        $response->assertOk()->assertSee('<html lang="ru">', false);
        $payload = $this->payload($response);
        $this->assertSame('ru', $payload['language']);
        $this->assertSame('Имя', $payload['fields'][0]['label']);
        $this->assertSame('Отправить', $payload['texts']['submit']);
        $this->assertSame('Спасибо!', $payload['texts']['submitted_title']);
    }

    public function test_the_page_is_never_cached_indexed_or_referred_from(): void
    {
        foreach ([$this->open($this->token()), $this->open('v1.garbage.token')] as $response) {
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
            $response->assertHeader('Referrer-Policy', 'no-referrer')
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
                ->assertSee('<meta name="robots" content="noindex, nofollow">', false)
                ->assertSee('<meta name="referrer" content="no-referrer">', false);
        }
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

    public function test_a_garbage_an_over_long_a_foreign_and_a_telegram_link_are_not_found(): void
    {
        $tokens  = $this->app->make(FormLinkTokenService::class);
        $foreign = $tokens->issue(
            new FormLinkBinding('00000000-0000-0000-0000-000000000002', (string) $this->session->getKey(), self::NODE_ID, 1),
            FormLinkAudience::Hosted,
            3600,
        )->token;
        $unknownSession = $tokens->issue(
            new FormLinkBinding(self::TENANT_ID, (string) Str::uuid(), self::NODE_ID, 1),
            FormLinkAudience::Hosted,
            3600,
        )->token;

        foreach (['v1.garbage.token', 'garbage', str_repeat('a', SubmitFormRequest::MAX_TOKEN_LENGTH + 1), $foreign, $unknownSession, $this->token(FormLinkAudience::Telegram)] as $token) {
            $this->open($token)
                ->assertNotFound()
                ->assertSee('This link does not work')
                ->assertDontSee('hosted-form-data');
        }
    }

    public function test_a_link_that_names_no_contact_speaks_the_tenants_base_language(): void
    {
        TenantSettings::fake(['content_base_language' => 'uk']);

        $this->open('v1.garbage.token')
            ->assertNotFound()
            ->assertSee('<html lang="uk">', false)
            ->assertSee('Це посилання не працює');
    }

    public function test_an_expired_link_is_gone(): void
    {
        $token = $this->token(FormLinkAudience::Hosted, 60);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(2));
        $this->open($token)->assertStatus(410)->assertSee('This link has expired')->assertDontSee('hosted-form-data');
        CarbonImmutable::setTestNow();
    }

    public function test_an_expired_link_speaks_the_contacts_language_not_the_tenants(): void
    {
        $this->contact->forceFill(['language' => 'ru'])->save();
        $token = $this->token(FormLinkAudience::Hosted, 60);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(2));
        $this->open($token)->assertStatus(410)->assertSee('<html lang="ru">', false)->assertSee('Срок действия ссылки истёк');
        CarbonImmutable::setTestNow();
    }

    public function test_an_expired_link_of_another_tenant_is_not_found(): void
    {
        $foreign = $this->app->make(FormLinkTokenService::class)->issue(
            new FormLinkBinding('00000000-0000-0000-0000-000000000002', (string) $this->session->getKey(), self::NODE_ID, 1),
            FormLinkAudience::Hosted,
            60,
        )->token;

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(2));
        $this->open($foreign)->assertNotFound()->assertSee('This link does not work');
        CarbonImmutable::setTestNow();
    }

    public function test_a_session_that_moved_on_is_closed_in_the_contacts_language(): void
    {
        $token = $this->token();
        $this->contact->forceFill(['language' => 'ru'])->save();
        $this->session->forceFill(['status' => FlowSessionStatus::Completed])->save();

        $this->open($token)
            ->assertStatus(409)
            ->assertSee('<html lang="ru">', false)
            ->assertSee('Эта форма закрыта')
            ->assertDontSee('hosted-form-data');
    }

    public function test_a_link_already_answered_is_closed_and_reads_fine_after_a_reload(): void
    {
        Queue::fake();
        $token = $this->token();

        $this->postJson('/f/submit', ['token' => $token, 'answers' => ['f_name' => 'Jane']])->assertOk();

        $this->open($token)
            ->assertStatus(409)
            ->assertSee('This form is closed')
            ->assertSee('It has already been answered or no longer waits for answers.')
            ->assertDontSee('hosted-form-data');
    }

    public function test_the_page_has_no_session_and_its_route_is_throttled(): void
    {
        $route      = Route::getRoutes()->getByName('forms.hosted.show');
        $middleware = $route?->gatherMiddleware() ?? [];

        $this->assertContains('throttle:60,1,forms-open', $middleware);
        $this->assertContains('tenant', $middleware);
        $this->assertNotContains('web', $middleware);
        $this->assertEmpty(array_intersect($middleware, [\Illuminate\Session\Middleware\StartSession::class, \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]));

        $this->open($this->token())->assertOk()->assertHeaderMissing('Set-Cookie');
    }

    public function test_opening_the_page_many_times_does_not_use_up_the_submit_counter(): void
    {
        $token = $this->token();

        for ($i = 0; $i < 31; $i++) {
            $this->open($token)->assertOk();
        }

        $this->postJson('/f/submit', ['token' => $token, 'answers' => ['f_name' => 'Jane']])->assertOk();
    }

    public function test_a_throttled_opening_is_the_pages_own_page_with_the_pages_headers(): void
    {
        TenantSettings::fake(['content_base_language' => 'ru']);

        $tenantContext = $this->app->make(TenantContextInterface::class);

        // The `tenant` middleware must resolve the tenant per request, as on a real one: the throttled page reads the
        // tenant's language while the answer travels back out through it.
        for ($i = 0; $i < 60; $i++) {
            $tenantContext->reset();
            $this->open('v1.garbage.token')->assertNotFound();
        }

        $tenantContext->reset();
        $response = $this->open('v1.garbage.token');

        $response->assertStatus(429)
            ->assertSee('<html lang="ru">', false)
            ->assertSee('Слишком много попыток. Попробуйте через минуту.')
            ->assertDontSee('Too Many Requests')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Retry-After');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
    }

    public function test_a_failing_opening_still_carries_the_pages_headers(): void
    {
        $this->withExceptionHandling();
        $this->app->bind(\App\Domains\Flow\Contracts\ContentTranslatorInterface::class, static fn () => throw new RuntimeException('boom'));

        $response = $this->open($this->token());

        $response->assertStatus(500)
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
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
    }

    private function token(FormLinkAudience $audience = FormLinkAudience::Hosted, int $ttlSeconds = 3600): string
    {
        return $this->app->make(FormLinkTokenService::class)->issue(
            new FormLinkBinding(self::TENANT_ID, (string) $this->session->getKey(), self::NODE_ID, 1),
            $audience,
            $ttlSeconds,
        )->token;
    }

    private function open(string $token): TestResponse
    {
        return $this->get('/f/' . $token);
    }

    /**
     * The JSON the page hands its script.
     *
     * @return array<string, mixed>
     */
    private function payload(TestResponse $response): array
    {
        $this->assertSame(1, preg_match('#<script type="application/json" id="hosted-form-data">(.*?)</script>#s', $response->getContent(), $matches));

        return json_decode(html_entity_decode($matches[1]), true, flags: JSON_THROW_ON_ERROR);
    }
}
