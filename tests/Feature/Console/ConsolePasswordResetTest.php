<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Domains\Staff\Enums\RoleEnum;
use App\Domains\Staff\Enums\UserStatus;
use App\Domains\Staff\Jobs\SendPasswordResetEmailJob;
use App\Domains\Staff\Mail\PasswordResetMail;
use App\Domains\Staff\Models\User;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Services\TenantSwitcher;
use Database\Seeders\TenantAclSeeder;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cache\RateLimiter;
use Illuminate\Mail\Mailer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\FeatureTestCase;

/**
 * Password reset for the console sign-in in `single` mode: the pages, the mail, the whole flow, what a refused account
 * and an unknown email get (the same answer as a real one) and the throttles.
 */
final class ConsolePasswordResetTest extends FeatureTestCase
{
    private const string PASSWORD = 'secret-password';

    private const string NEW_PASSWORD = 'brand-new-password';

    private const string SENT = 'If an account with this email exists, we have sent a link to reset the password.';

    private const string INVALID = 'This password reset link is invalid or has expired.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TenantAclSeeder::class);
    }

    public function test_the_login_page_links_to_the_forgot_password_page(): void
    {
        $this->get($this->panelUrl('/admin/login'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Auth/Login')
                ->where('forgotUrl', route('console.auth.password.request'))
                ->where('translations.auth.login.forgot', 'Forgot password?')
                ->etc());
    }

    public function test_the_forgot_password_page_renders_and_is_translated(): void
    {
        $this->get($this->panelUrl('/admin/forgot-password'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Auth/ForgotPassword')
                ->where('action', route('console.auth.password.email'))
                ->where('loginUrl', route('console.auth.login'))
                ->where('translations.auth.password_reset.request.submit', 'Send the link')
                ->etc());

        $this->get($this->panelUrl('/admin/forgot-password?lang=ru'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('translations.auth.password_reset.request.submit', 'Отправить ссылку')->etc());
    }

    public function test_the_reset_page_renders_with_the_token_and_the_email_without_checking_them(): void
    {
        $this->get($this->panelUrl('/admin/reset-password/some-token?email=ann@example.com'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Auth/ResetPassword')
                ->where('action', route('console.auth.password.update'))
                ->where('requestUrl', route('console.auth.password.request'))
                ->where('token', 'some-token')
                ->where('email', 'ann@example.com')
                ->etc());

        $this->get($this->panelUrl('/admin/reset-password/some-token'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('email', '')->etc());
    }

    public function test_a_crafted_email_that_is_not_a_string_leaves_the_field_empty(): void
    {
        $this->get($this->panelUrl('/admin/reset-password/some-token?email[]=ann@example.com'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('email', '')->etc());
    }

    public function test_a_signed_in_user_is_sent_on_from_both_pages(): void
    {
        $this->actingAs($this->user());

        $this->get($this->panelUrl('/admin/forgot-password'))->assertRedirect(route('console.admin.dashboard'));
        $this->get($this->panelUrl('/admin/reset-password/token'))->assertRedirect(route('console.admin.dashboard'));
    }

    public function test_asking_for_a_link_queues_the_mail_with_a_link_on_the_panel_host(): void
    {
        Queue::fake();
        $user = $this->user();

        $this->post($this->panelUrl('/admin/forgot-password'), ['email' => $user->email])
            ->assertInertiaFlash('success', self::SENT)
            ->assertSessionHasNoErrors();

        Queue::assertPushedOn('messaging.system', SendPasswordResetEmailJob::class, function (SendPasswordResetEmailJob $job) use ($user): bool {
            $token = $this->tokenOf($job->resetUrl);

            return $job->userId === (string) $user->getKey()
                && '00000000-0000-0000-0000-000000000001' === $job->tenantId
                && str_starts_with($job->resetUrl, route('console.auth.password.reset', ['token' => $token]))
                && str_contains($job->resetUrl, 'email=' . rawurlencode($user->email))
                && DB::table('password_reset_tokens')->where('email', $user->email)->exists();
        });
    }

    public function test_the_job_sends_the_mail_to_the_user(): void
    {
        Mail::fake();
        $user = $this->user();

        $this->runJob(new SendPasswordResetEmailJob('00000000-0000-0000-0000-000000000001', (string) $user->getKey(), 'https://example.test/reset/abc', 'en'));

        Mail::assertSent(PasswordResetMail::class, fn (PasswordResetMail $mail): bool => $mail->hasTo($user->email) && 'https://example.test/reset/abc' === $mail->resetUrl);
    }

    public function test_the_link_is_queued_in_the_language_of_the_page_it_was_asked_from(): void
    {
        Queue::fake();
        $user = $this->user();

        $this->post($this->panelUrl('/admin/forgot-password?lang=ru'), ['email' => $user->email])->assertSessionHasNoErrors();

        Queue::assertPushed(SendPasswordResetEmailJob::class, fn (SendPasswordResetEmailJob $job): bool => 'ru' === $job->locale);
    }

    public function test_the_mail_is_written_in_the_account_language_before_the_page_language(): void
    {
        Mail::fake();
        $withLocale    = $this->user(['locale' => 'uk']);
        $withoutLocale = $this->user();

        $this->runJob(new SendPasswordResetEmailJob('00000000-0000-0000-0000-000000000001', (string) $withLocale->getKey(), 'https://example.test/reset/abc', 'ru'));
        $this->runJob(new SendPasswordResetEmailJob('00000000-0000-0000-0000-000000000001', (string) $withoutLocale->getKey(), 'https://example.test/reset/abc', 'ru'));

        Mail::assertSent(PasswordResetMail::class, fn (PasswordResetMail $mail): bool => $mail->hasTo($withLocale->email) && 'uk' === $mail->locale);
        Mail::assertSent(PasswordResetMail::class, fn (PasswordResetMail $mail): bool => $mail->hasTo($withoutLocale->email) && 'ru' === $mail->locale);
    }

    public function test_the_job_sends_nothing_when_the_account_may_no_longer_sign_in(): void
    {
        Mail::fake();
        $user = $this->user(['is_active' => false]);
        // A key in the column's own format (a uuid on PostgreSQL) that no longer names anyone.
        $gone    = $this->user();
        $goneKey = (string) $gone->getKey();
        $gone->delete();

        $this->runJob(new SendPasswordResetEmailJob('00000000-0000-0000-0000-000000000001', (string) $user->getKey(), 'https://example.test/reset/abc', 'en'));
        $this->runJob(new SendPasswordResetEmailJob('00000000-0000-0000-0000-000000000001', $goneKey, 'https://example.test/reset/abc', 'en'));

        Mail::assertNothingSent();
    }

    public function test_the_mail_renders_the_link_and_the_lifetime(): void
    {
        $mail = new PasswordResetMail('Ann', 'https://example.test/reset/abc');

        $mail->assertSeeInHtml('https://example.test/reset/abc');
        $mail->assertSeeInHtml('expires in 60 minutes');
        $mail->assertSeeInHtml('your password stays the same');
    }

    public function test_the_whole_flow_changes_the_password_once(): void
    {
        Queue::fake();
        Event::fake([PasswordReset::class]);
        $user           = $this->user();
        $rememberBefore = $user->getRememberToken();

        $this->post($this->panelUrl('/admin/forgot-password'), ['email' => $user->email]);
        $token = $this->queuedToken();

        $this->post($this->panelUrl('/admin/reset-password'), $this->resetPayload($user->email, $token))
            ->assertRedirect(route('console.auth.login'))
            ->assertInertiaFlash('success', 'Your password has been reset. Sign in with the new password.')
            ->assertSessionHasNoErrors();

        $this->assertGuest();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
        $this->assertFalse(Hash::check(self::PASSWORD, $user->fresh()->password));
        $this->assertFalse(DB::table('password_reset_tokens')->where('email', $user->email)->exists());
        // A new remember token: a "remember me" cookie of the old password no longer signs anyone in.
        $this->assertNotSame($rememberBefore, $user->fresh()->getRememberToken());
        Event::assertDispatched(PasswordReset::class, fn (PasswordReset $event): bool => $event->user->is($user));

        $this->post($this->panelUrl('/admin/login'), ['email' => $user->email, 'password' => self::PASSWORD])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->post($this->panelUrl('/admin/login'), ['email' => $user->email, 'password' => self::NEW_PASSWORD])
            ->assertRedirect(route('console.admin.dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_link_cannot_be_used_twice(): void
    {
        Queue::fake();
        $user = $this->user();

        $this->post($this->panelUrl('/admin/forgot-password'), ['email' => $user->email]);
        $token = $this->queuedToken();

        $this->post($this->panelUrl('/admin/reset-password'), $this->resetPayload($user->email, $token))->assertSessionHasNoErrors();
        $this->post($this->panelUrl('/admin/reset-password'), $this->resetPayload($user->email, $token, 'another-password'))
            ->assertSessionHasErrors(['email' => self::INVALID]);

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
    }

    public function test_a_wrong_token_is_one_error_and_leaves_the_password(): void
    {
        $user = $this->user();

        $this->post($this->panelUrl('/admin/reset-password'), $this->resetPayload($user->email, 'not-a-token'))
            ->assertSessionHasErrors(['email' => self::INVALID]);

        $this->assertTrue(Hash::check(self::PASSWORD, $user->fresh()->password));
    }

    public function test_an_expired_token_is_refused(): void
    {
        Queue::fake();
        $user = $this->user();

        $this->post($this->panelUrl('/admin/forgot-password'), ['email' => $user->email]);
        $token = $this->queuedToken();

        $this->travel(61)->minutes();

        $this->post($this->panelUrl('/admin/reset-password'), $this->resetPayload($user->email, $token))
            ->assertSessionHasErrors(['email' => self::INVALID]);

        $this->assertTrue(Hash::check(self::PASSWORD, $user->fresh()->password));
    }

    public function test_a_token_does_not_work_for_another_email(): void
    {
        Queue::fake();
        $user  = $this->user();
        $other = $this->user();

        $this->post($this->panelUrl('/admin/forgot-password'), ['email' => $user->email]);
        $token = $this->queuedToken();

        $this->post($this->panelUrl('/admin/reset-password'), $this->resetPayload($other->email, $token))
            ->assertSessionHasErrors(['email' => self::INVALID]);
        $this->post($this->panelUrl('/admin/reset-password'), $this->resetPayload('nobody@example.com', $token))
            ->assertSessionHasErrors(['email' => self::INVALID]);
    }

    public function test_an_account_deactivated_after_asking_cannot_reset(): void
    {
        Queue::fake();
        $user = $this->user();

        $this->post($this->panelUrl('/admin/forgot-password'), ['email' => $user->email]);
        $token = $this->queuedToken();

        $user->forceFill(['is_active' => false])->save();

        $this->post($this->panelUrl('/admin/reset-password'), $this->resetPayload($user->email, $token))
            ->assertSessionHasErrors(['email' => self::INVALID]);

        $this->assertTrue(Hash::check(self::PASSWORD, $user->fresh()->password));
    }

    public function test_the_new_password_is_validated(): void
    {
        $user = $this->user();

        $this->post($this->panelUrl('/admin/reset-password'), [...$this->resetPayload($user->email, 'token'), 'password' => 'short', 'password_confirmation' => 'short'])
            ->assertSessionHasErrors('password');
        $this->post($this->panelUrl('/admin/reset-password'), [...$this->resetPayload($user->email, 'token'), 'password_confirmation' => 'different-password'])
            ->assertSessionHasErrors('password');
        $this->post($this->panelUrl('/admin/forgot-password'), ['email' => 'not-an-email'])->assertSessionHasErrors('email');
    }

    public function test_every_email_gets_the_same_answer_and_only_a_real_account_gets_a_link(): void
    {
        Queue::fake();

        $active = $this->user();

        $refused = [
            'unknown'     => 'nobody@example.com',
            'pending'     => $this->user(['status' => UserStatus::Pending])->email,
            'suspended'   => $this->user(['status' => UserStatus::Suspended])->email,
            'deactivated' => $this->user(['is_active' => false])->email,
            'support'     => $this->user(['is_platform_support' => true, 'password' => null])->email,
        ];

        $this->post($this->panelUrl('/admin/forgot-password'), ['email' => $active->email])
            ->assertInertiaFlash('success', self::SENT)
            ->assertSessionHasNoErrors();

        $this->limiter()->clear('console-password-reset-request:127.0.0.1');

        foreach ($refused as $label => $email) {
            $this->post($this->panelUrl('/admin/forgot-password'), ['email' => $email])
                ->assertInertiaFlash('success', self::SENT)
                ->assertSessionHasNoErrors();

            $this->assertFalse(DB::table('password_reset_tokens')->where('email', $email)->exists(), "{$label}: a token was left behind.");
        }

        Queue::assertPushed(SendPasswordResetEmailJob::class, 1);
        $this->assertTrue(DB::table('password_reset_tokens')->where('email', $active->email)->exists());
    }

    public function test_a_platform_support_account_never_gets_a_password(): void
    {
        $support = $this->user(['is_platform_support' => true, 'password' => null]);

        DB::table('password_reset_tokens')->insert(['email' => $support->email, 'token' => Hash::make('planted'), 'created_at' => now()]);

        $this->post($this->panelUrl('/admin/reset-password'), $this->resetPayload($support->email, 'planted'))
            ->assertSessionHasErrors(['email' => self::INVALID]);

        $this->assertNull($support->fresh()->password);
    }

    public function test_the_sixth_request_for_a_link_in_a_minute_is_throttled(): void
    {
        Queue::fake();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->post($this->panelUrl('/admin/forgot-password'), ['email' => "nobody{$attempt}@example.com"])->assertSessionHasNoErrors();
        }

        $this->post($this->panelUrl('/admin/forgot-password'), ['email' => 'nobody6@example.com'])
            ->assertSessionHasErrors('email');

        $this->assertStringStartsWith('Too many login attempts', (string) session('errors')->first('email'));
    }

    public function test_the_sixth_reset_in_a_minute_is_throttled(): void
    {
        $user = $this->user();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->post($this->panelUrl('/admin/reset-password'), $this->resetPayload($user->email, 'guess' . $attempt))
                ->assertSessionHasErrors(['email' => self::INVALID]);
        }

        $this->post($this->panelUrl('/admin/reset-password'), $this->resetPayload($user->email, 'guess6'))
            ->assertSessionHasErrors('email');

        $this->assertStringStartsWith('Too many login attempts', (string) session('errors')->first('email'));
    }

    private function runJob(SendPasswordResetEmailJob $job): void
    {
        $job->handle(
            $this->app->make(TenantRepositoryInterface::class),
            $this->app->make(TenantSwitcher::class),
            $this->app->make(Mailer::class),
        );
    }

    private function queuedToken(): string
    {
        $jobs = Queue::pushed(SendPasswordResetEmailJob::class);

        $this->assertCount(1, $jobs);

        return $this->tokenOf($jobs->first()->resetUrl);
    }

    private function tokenOf(string $url): string
    {
        return basename((string) parse_url($url, PHP_URL_PATH));
    }

    /**
     * @return array<string, string>
     */
    private function resetPayload(string $email, string $token, string $password = self::NEW_PASSWORD): array
    {
        return ['token' => $token, 'email' => $email, 'password' => $password, 'password_confirmation' => $password];
    }

    private function limiter(): RateLimiter
    {
        return $this->app->make(RateLimiter::class);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function user(array $attributes = []): User
    {
        $user = User::factory()->create(['password' => Hash::make(self::PASSWORD), ...$attributes]);
        $user->assignRole(RoleEnum::Admin->value);

        return $user;
    }
}
