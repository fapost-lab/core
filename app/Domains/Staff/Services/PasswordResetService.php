<?php

declare(strict_types=1);

namespace App\Domains\Staff\Services;

use App\Domains\Staff\Jobs\SendPasswordResetEmailJob;
use App\Domains\Staff\Models\User;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Auth\PasswordBrokerFactory;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Self-service password reset for the console's sign-in, on top of Laravel's password broker (the `users` broker; its
 * tokens live in the tenant schema, hashed, one per account, expiring after `auth.passwords.users.expire` minutes).
 *
 * - Asking for a link never says whether the email belongs to an account: the broker's answer (unknown email, a link
 *   sent a moment ago, sent) is dropped and the caller always gets the same answer. The broker pads both of its calls to
 *   one duration itself, so response time does not tell them apart either; do not wrap them in another timebox.
 * - Only an account that may use the console can reset: a pending, suspended or deactivated one cannot (a pending
 *   account sets its password by activation), and the platform support account has no password and never gets one.
 *   For those the token the broker just created is deleted and no mail is queued.
 * - The link is built here, in the request, because the request knows the host the visitor used (in `host` mode that is
 *   the tenant's own host). A queue worker has no request. The mail is sent by {@see SendPasswordResetEmailJob}.
 * - At most {@see self::MAX_ATTEMPTS} requests and {@see self::MAX_ATTEMPTS} resets a minute per client, each counted
 *   whatever the outcome, answered with the sign-in's throttled text.
 *
 * Resetting a password is not written to the audit log: the action is a guest's and there is no `AuditAction` for it
 * yet, so it would need a new catalogue entry with its own texts.
 */
final readonly class PasswordResetService
{
    public const int MAX_ATTEMPTS = 5;

    private const int DECAY_SECONDS = 60;

    public function __construct(
        private PasswordBrokerFactory $brokers,
        private RateLimiter $limiter,
        private Translator $translator,
        private BusDispatcher $bus,
        private EventDispatcher $events,
        private TenantContextInterface $tenants,
        private UrlGenerator $urls,
    ) {
    }

    /**
     * @param  string  $throttleKey  Identifies the client (the IP address).
     * @param  string  $locale  The language the mail is written in, unless the account has chosen one.
     *
     * @throws ValidationException Only when the client asks too often, with the message on `email`.
     */
    public function requestLink(string $email, string $throttleKey, string $locale): void
    {
        $this->hit('console-password-reset-request:' . $throttleKey);

        $tenantId = $this->tenants->get()->getId();
        $broker   = $this->broker();

        $broker->sendResetLink(['email' => $email], function (CanResetPassword $user, string $token) use ($broker, $tenantId, $locale): string {
            if (! $this->mayReset($user)) {
                $broker->deleteToken($user);

                return PasswordBroker::RESET_LINK_SENT;
            }

            $url = $this->urls->route('console.auth.password.reset', ['token' => $token, 'email' => $user->getEmailForPasswordReset()]);

            $this->bus->dispatch(new SendPasswordResetEmailJob($tenantId, (string) $user->getAuthIdentifier(), $url, $locale));

            return PasswordBroker::RESET_LINK_SENT;
        });
    }

    /**
     * Sets the new password. The token is single use: the broker deletes it once the password is stored.
     *
     * @param  string  $throttleKey  Identifies the client (the IP address).
     *
     * @throws ValidationException With the message on `email`: one text for a wrong email, a wrong or expired token and
     *                             an account that may not reset, so none of them can be told from the others.
     */
    public function reset(
        string $token,
        string $email,
        #[SensitiveParameter]
        string $password,
        string $throttleKey,
    ): void {
        $this->hit('console-password-reset:' . $throttleKey);

        $changed = false;

        $status = $this->broker()->reset(
            ['email' => $email, 'token' => $token, 'password' => $password, 'password_confirmation' => $password],
            function (CanResetPassword $user, string $newPassword) use (&$changed): void {
                if (! $this->mayReset($user)) {
                    return;
                }

                $user->forceFill([
                    'password'       => $newPassword,
                    'remember_token' => Str::random(60),
                ])->save();

                $this->events->dispatch(new PasswordReset($user));

                $changed = true;
            },
        );

        if (PasswordBroker::PASSWORD_RESET !== $status || ! $changed) {
            throw ValidationException::withMessages(['email' => $this->translator->get('auth.password_reset.invalid')]);
        }
    }

    private function mayReset(CanResetPassword $user): bool
    {
        return $user instanceof User && $user->canAccessConsole() && ! $user->isPlatformSupport();
    }

    private function broker(): PasswordBroker
    {
        $broker = $this->brokers->broker();

        assert($broker instanceof PasswordBroker);

        return $broker;
    }

    /**
     * @throws ValidationException
     */
    private function hit(string $key): void
    {
        if ($this->limiter->tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages(['email' => $this->throttledMessage($this->limiter->availableIn($key))]);
        }

        $this->limiter->hit($key, self::DECAY_SECONDS);
    }

    private function throttledMessage(int $seconds): string
    {
        $replace = ['seconds' => $seconds, 'minutes' => (int) ceil($seconds / 60)];

        return $this->translator->get('auth.login.throttled.title', $replace) . '. ' . $this->translator->get('auth.login.throttled.body', $replace);
    }
}
