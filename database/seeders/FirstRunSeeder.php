<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Assistant\Contracts\AssistantServiceInterface;
use App\Domains\Assistant\Models\Assistant;
use App\Domains\Flow\Actions\CreateFlowAction;
use App\Domains\Flow\Services\PublishFlowService;
use App\Domains\Onboarding\Enums\CoreOnboardingStep;
use App\Domains\Onboarding\Services\OnboardingState;
use App\Domains\Onboarding\Services\OnboardingWizard;
use App\Domains\Tenancy\Contracts\TenantInterface;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantSwitcher;
use App\Domains\Tenancy\Settings\TenantSettings;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Gives a freshly installed tenant an assistant that answers: a demo assistant whose default flow is published.
 *
 * Run after `platform:install` and after a person has signed in to the panel and confirmed the languages step of the
 * setup wizard:
 *
 *     php artisan db:seed --class=FirstRunSeeder --force
 *
 * Publishing the demo flow fixes the tenant's content base language for good (ADR-15), and on a fresh installation
 * that language is a default nobody chose. So the seeder refuses until the languages step is confirmed: the language
 * is a person's choice, and a scripted install in one pass stops here.
 *
 * It creates no tenant and no channel. The tenant and its administrator come from `platform:install`, which takes
 * the credentials a seeder cannot; the bot is connected in the panel, because a channel registers a webhook with the
 * provider and needs a real token. Once one is connected, any message to the bot starts the default flow.
 *
 * It only ever seeds a single-tenant installation, and leaves a tenant that already has an assistant as it is: a
 * demo added to a tenant someone works in is clutter they did not ask for. No tenant, several, or languages nobody
 * confirmed throw, so a scripted install stops there; a tenant that already has an assistant is not an error and the
 * run ends cleanly, checked before the languages so that running it again on a seeded tenant never fails.
 *
 * Everything goes through the domain services (the assistant and flow limits, the publish validation) and nothing
 * through factories, which are not installed in a production image.
 */
final class FirstRunSeeder extends Seeder
{
    public const string ASSISTANT_NAME = 'Demo assistant';

    public const string FLOW_NAME = 'Welcome';

    public const string GREETING = 'Hi! I am the FaPost demo assistant. Write me anything and I will repeat it back.';

    /** The echo, with the contact's last text in it: the input node's session variable, read under `flow.`. */
    public const string ECHO = 'You wrote: {{flow.message}}. Write again to start over.';

    /**
     * Greeting → wait for a text → echo it → end.
     *
     * @return list<array<string, mixed>>
     */
    public static function nodes(string $language): array
    {
        return [
            [
                'id'      => 'greeting',
                'type'    => 'send_message',
                'version' => 1,
                'config'  => [
                    'content_type' => 'text',
                    'text'         => [$language => self::GREETING],
                ],
            ],
            [
                'id'      => 'wait-for-text',
                'type'    => 'input',
                'version' => 1,
                'config'  => [
                    'expected_type' => 'text',
                    'variable'      => [
                        'name'    => 'message',
                        'storage' => 'session',
                        'type'    => 'text',
                    ],
                ],
            ],
            [
                'id'      => 'echo',
                'type'    => 'send_message',
                'version' => 1,
                'config'  => [
                    'content_type' => 'text',
                    'text'         => [$language => self::ECHO],
                ],
            ],
            [
                'id'      => 'end',
                'type'    => 'end',
                'version' => 1,
                'config'  => [
                    'status' => 'success',
                ],
            ],
        ];
    }

    /**
     * @return list<array{id: string, from: string, to: string, handle: string}>
     */
    public static function edges(): array
    {
        return [
            ['id' => 'e1', 'from' => 'greeting', 'to' => 'wait-for-text', 'handle' => 'default'],
            ['id' => 'e2', 'from' => 'wait-for-text', 'to' => 'echo', 'handle' => 'default'],
            ['id' => 'e3', 'from' => 'echo', 'to' => 'end', 'handle' => 'default'],
        ];
    }

    public function run(): void
    {
        $tenants = Tenant::query()->limit(2)->get();

        if ($tenants->isEmpty()) {
            throw new RuntimeException('No tenant yet. Run `php artisan platform:install` first, then this seeder.');
        }

        if ($tenants->count() > 1) {
            throw new RuntimeException('FirstRunSeeder seeds a single-tenant installation only; this one has several tenants.');
        }

        /** @var Tenant $tenant */
        $tenant = $tenants->first();

        app(TenantSwitcher::class)->runForTenant($tenant, function () use ($tenant): void {
            if (Assistant::query()->exists()) {
                $this->command?->info("Tenant {$tenant->slug} already has an assistant: nothing seeded.");

                return;
            }

            if (! app(OnboardingState::class)->isConfirmed(CoreOnboardingStep::Languages->value)) {
                throw new RuntimeException(
                    "The content languages of tenant {$tenant->slug} are not confirmed yet. Sign in to the panel, confirm "
                    . 'the languages in the setup wizard, then run this seeder: its demo flow fixes the content base language.',
                );
            }

            $assistant = $this->seedAssistant($tenant);

            $language = app(TenantSettings::class)->content_base_language;

            $this->command?->info("Tenant {$tenant->slug} · assistant {$assistant->name} · default flow " . self::FLOW_NAME);
            $this->command?->info("The demo texts are in [{$language}], the content base language confirmed in the setup wizard and now fixed by the published flow.");
            $this->command?->info('Connect a Telegram bot to the assistant in the panel, then write to the bot.');
        });
    }

    /**
     * Creates the demo assistant with its default flow published, in the current tenant context, in one transaction:
     * a run that fails half-way leaves no assistant behind, so it can simply be run again.
     *
     * The setup wizard is closed (`populated: true`), as the onboarding ADR asks of a seeder that populates a tenant.
     * The texts are in the tenant's content base language, and publishing the flow fixes that language, as the
     * tenant's first published flow always does.
     */
    public function seedAssistant(TenantInterface $tenant): Assistant
    {
        return DB::connection()->transaction(function () use ($tenant): Assistant {
            $language = app(TenantSettings::class)->content_base_language;

            $assistants = app(AssistantServiceInterface::class);
            $assistant  = $assistants->create($tenant, [
                'name'             => self::ASSISTANT_NAME,
                'default_language' => $language,
            ]);

            $flowId = app(CreateFlowAction::class)->execute([
                'assistant_id' => (string) $assistant->getKey(),
                'name'         => self::FLOW_NAME,
                'description'  => 'Seeded by FirstRunSeeder: greets, waits for a text and repeats it back.',
                'nodes'        => self::nodes($language),
                'edges'        => self::edges(),
            ])->flow_id;

            app(PublishFlowService::class)->execute($flowId);

            $assistant = $assistants->update($assistant, ['default_flow_id' => $flowId]);

            app(OnboardingWizard::class)->close(populated: true);

            return $assistant;
        });
    }
}
