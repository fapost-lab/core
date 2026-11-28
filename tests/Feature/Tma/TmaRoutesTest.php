<?php

declare(strict_types=1);

namespace Tests\Feature\Tma;

use App\Domains\Channels\Models\Channel;
use App\Domains\Channels\Telegram\MiniApp\TelegramMiniAppAuthenticator;
use App\Domains\Channels\Telegram\MiniApp\TelegramMiniAppIdentity;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Models\Tenant;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Router;
use Tests\Feature\FeatureTestCase;
use Tests\Support\TelegramInitDataSigner;

final class TmaRoutesTest extends FeatureTestCase
{
    private const string BOT_TOKEN = '123456:feature-bot-token';
    public function test_tma_spa_catch_all_route_returns_tma_view(): void
    {
        $response = $this->get('/tma/form/example-form');

        $response->assertOk();
        $response->assertSee('<div id="app"></div>', false);
        $response->assertSee('telegram-web-app.js');
    }

    public function test_tma_api_show_returns_stub_form_definition(): void
    {
        $this->createChannel(['token' => self::BOT_TOKEN]);

        $response = $this->getJson('/tma/api/forms/form-123', $this->signedHeaders());

        $response->assertOk();
        $response->assertJsonPath('form_id', 'form-123');
        $response->assertJsonPath('fields.0.type', 'text');
        $response->assertJsonPath('fields.1.type', 'select');
        $response->assertJsonPath('fields.2.type', 'checkbox');
    }

    public function test_tma_api_submit_accepts_answers_payload(): void
    {
        $this->createChannel(['token' => self::BOT_TOKEN]);

        $response = $this->postJson('/tma/api/forms/form-123/submit', [
            'answers' => [
                'f1' => 'Jane Doe',
                'f2' => 'Engineering',
                'f3' => true,
            ],
        ], $this->signedHeaders());

        $response->assertOk();
        $response->assertJsonPath('status', 'accepted');
        $response->assertJsonPath('received.answers.f1', 'Jane Doe');
        $response->assertJsonPath('received.answers.f3', true);
    }

    public function test_tma_api_routes_skip_the_request_forgery_check(): void
    {
        $this->createChannel(['token' => self::BOT_TOKEN]);

        // The HTTP kernel hands its middleware groups to the router when it handles a request.
        $this->postJson('/tma/api/forms/form-123/submit', ['answers' => []], $this->signedHeaders())->assertOk();

        $router = $this->app->make(Router::class);
        $route  = $router->getRoutes()->match(request()->create('/tma/api/forms/form-123/submit', 'POST'));

        $this->assertContains(PreventRequestForgery::class, $router->getMiddlewareGroups()['web']);

        $this->assertNotContains(PreventRequestForgery::class, $router->gatherRouteMiddleware($route));
    }

    public function test_tma_api_refuses_a_request_without_init_data(): void
    {
        $this->createChannel(['token' => self::BOT_TOKEN]);

        $response = $this->getJson('/tma/api/forms/form-123');

        $response->assertUnauthorized();
        $response->assertJsonPath('message', 'Telegram initData is invalid.');
    }

    public function test_tma_api_refuses_init_data_signed_by_another_bot(): void
    {
        $this->createChannel(['token' => self::BOT_TOKEN]);

        $this->getJson('/tma/api/forms/form-123', $this->signedHeaders('999:another-bot'))->assertUnauthorized();
    }

    public function test_tma_api_refuses_init_data_of_an_inactive_channel(): void
    {
        $this->createChannel(['token' => self::BOT_TOKEN, 'is_active' => false]);

        $this->getJson('/tma/api/forms/form-123', $this->signedHeaders())->assertUnauthorized();
    }

    public function test_tma_api_verifies_init_data_outside_local_too(): void
    {
        $this->createChannel(['token' => self::BOT_TOKEN]);
        $this->app->instance('env', 'production');

        $this->getJson('/tma/api/forms/form-123', ['X-Telegram-Init-Data' => 'garbage'])->assertUnauthorized();
        $this->getJson('/tma/api/forms/form-123', $this->signedHeaders())->assertOk();
    }

    public function test_tma_api_refuses_init_data_signed_by_another_tenants_bot(): void
    {
        $this->createChannel(['token' => self::BOT_TOKEN, 'tenant_id' => '00000000-0000-0000-0000-000000000002']);

        $this->getJson('/tma/api/forms/form-123', $this->signedHeaders())->assertUnauthorized();
    }

    public function test_the_identity_names_the_channel_whose_bot_signed_the_data(): void
    {
        $this->createChannel(['token' => '111:first-bot']);
        $channel = $this->createChannel(['token' => self::BOT_TOKEN]);

        $this->app->make(TenantContextInterface::class)->set(Tenant::query()->firstOrFail());

        $identity = $this->app->make(TelegramMiniAppAuthenticator::class)
            ->authenticate($this->signedHeaders()['X-Telegram-Init-Data'], time());

        $this->assertInstanceOf(TelegramMiniAppIdentity::class, $identity);
        $this->assertSame($channel->getId(), $identity->channelId);
        $this->assertSame(42, $identity->initData->userId);
    }

    /**
     * A Telegram channel of the test tenant, created without the observer's webhook sync.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function createChannel(array $attributes): Channel
    {
        return Channel::withoutEvents(fn (): Channel => Channel::factory()->create($attributes));
    }

    /**
     * initData for the Mini App opened just now, signed by the given bot (the test's own by default).
     * Creates no channel.
     *
     * @return array{X-Telegram-Init-Data: string}
     */
    private function signedHeaders(?string $botToken = null): array
    {
        return ['X-Telegram-Init-Data' => TelegramInitDataSigner::freshFor($botToken ?? self::BOT_TOKEN)];
    }
}
