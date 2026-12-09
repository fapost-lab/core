<?php

declare(strict_types=1);

namespace App\Domains\Forms\Services;

use App\Domains\Forms\DTOs\FormLinkBinding;
use App\Domains\Forms\DTOs\FormLinkClaims;
use App\Domains\Forms\DTOs\FormLinkVerification;
use App\Domains\Forms\DTOs\IssuedFormLink;
use App\Domains\Forms\Enums\FormLinkAudience;
use App\Domains\Forms\Enums\FormLinkCheck;
use App\Domains\Forms\Models\FormLinkTokenUse;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Config;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use SensitiveParameter;

/**
 * Issues and checks the signed token of a form link, and marks a single-use token used.
 *
 * A token is `v1.<claims>.<signature>`: the claims are base64url JSON naming the token's own id, the binding
 * (tenant, session, node, form version), the audience and the expiry; the signature is an HMAC-SHA256 of `v1.<claims>`
 * under a key derived from the application key (HKDF, a context of its own), so it matches no other signature the
 * application makes. Signing uses the current key; verification also accepts every `app.previous_keys` entry, so a key
 * rotation does not break links already sent.
 *
 * Verification and inspection never write. Nothing of a token is written to the database before its signature,
 * expiry, audience and binding have been checked. Every link is accepted once: {@see consume()} is a separate call, made once the
 * submission is accepted, and writes its mark on the current connection without a transaction of its own, so a caller
 * that records the submission in a transaction rolls the mark back with it. A hosted-page link is opened only to be
 * submitted, so its mark makes it single-use; a Telegram link may still be opened (verified) any number of times.
 *
 * A caller that holds nothing but the token finds the session it names with {@see inspect()}, which checks the
 * signature, expiry and audience and nothing else; it then builds the expected binding from that session and verifies
 * against it.
 *
 * The expected binding is the caller's, never the token's: its tenant is the current tenant context, and its session,
 * node and form version are what that session recorded when it sent the form.
 */
final readonly class FormLinkTokenService
{
    /** How long a link is valid when the caller names no lifetime. */
    public const int DEFAULT_TTL_SECONDS = 86_400;

    /** The longest lifetime a link may be issued with; it bounds how long a use mark has to be kept. */
    public const int MAX_TTL_SECONDS = 2_592_000;

    /** How long after its token expired a use mark is kept before it may be removed. */
    private const int PRUNE_GRACE_SECONDS = 3600;

    /** A token longer than this is refused before it is parsed. */
    private const int MAX_TOKEN_LENGTH = 2048;

    private const string VERSION = 'v1';

    private const string CONTEXT = 'fapost.forms.link-token.v1';

    /**
     * Keys are derived on use, never here: the application boots without a key during `composer install` and before
     * `key:generate`, and a missing key may only cost form links.
     *
     * `app.key` is null when `APP_KEY` is unset (`composer install`, an image build): the service is still built — the
     * `form` node takes it, and registering the node builds the node — and only signing or verifying fails.
     *
     * @param  string|null  $appKey  `app.key`, with or without the `base64:` prefix; null or empty when not set.
     * @param  array<array-key, mixed>  $previousKeys  `app.previous_keys`, same format.
     */
    public function __construct(
        private TenantContextInterface $tenants,
        #[Config('app.key', '')]
        #[SensitiveParameter]
        private ?string $appKey,
        #[Config('app.previous_keys', [])]
        #[SensitiveParameter]
        private array $previousKeys = [],
    ) {
    }

    /**
     * @param  int|null  $ttlSeconds  the link's lifetime; {@see DEFAULT_TTL_SECONDS} when null, at most {@see MAX_TTL_SECONDS}
     */
    public function issue(FormLinkBinding $binding, FormLinkAudience $audience, ?int $ttlSeconds = null): IssuedFormLink
    {
        $ttlSeconds ??= self::DEFAULT_TTL_SECONDS;

        if ($ttlSeconds < 1 || $ttlSeconds > self::MAX_TTL_SECONDS) {
            throw new InvalidArgumentException(sprintf(
                'A form link lifetime must be between 1 and %d seconds, %d given.',
                self::MAX_TTL_SECONDS,
                $ttlSeconds,
            ));
        }

        if ('' === $binding->tenantId || '' === $binding->sessionId || '' === $binding->nodeId || $binding->formVersion < 1) {
            throw new InvalidArgumentException('A form link is bound to a tenant, a session, a node and a form version.');
        }

        $expiresAt = CarbonImmutable::now()->addSeconds($ttlSeconds)->ceilSecond();

        $claims = json_encode([
            'id'  => mb_strtolower((string) Str::ulid()->toRfc4122()),
            't'   => $binding->tenantId,
            's'   => $binding->sessionId,
            'n'   => $binding->nodeId,
            'fv'  => $binding->formVersion,
            'aud' => $audience->value,
            'exp' => $expiresAt->getTimestamp(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $signed = self::VERSION . '.' . $this->encode($claims);

        return new IssuedFormLink(
            $signed . '.' . $this->encode($this->mac($signed, $this->derive($this->appKey ?? ''))),
            $expiresAt,
        );
    }

    /**
     * Checks the token's signature, expiry and audience, but not its binding, and writes nothing. The claims it returns
     * only tell a caller which session to load; whether the token belongs to that session is {@see verify()}'s, against
     * the binding the caller builds from the session.
     */
    public function inspect(
        #[SensitiveParameter]
        string $token,
        FormLinkAudience $audience,
    ): FormLinkVerification {
        $claims = $this->read($token);

        if ($claims instanceof FormLinkCheck) {
            return FormLinkVerification::refused($claims);
        }

        if ($this->hasExpired($claims)) {
            return FormLinkVerification::expired($claims);
        }

        if ($claims->audience !== $audience) {
            return FormLinkVerification::refused(FormLinkCheck::Mismatch);
        }

        return FormLinkVerification::valid($claims);
    }

    /**
     * Whether the token these claims came from has been used (accepted) already. Writes nothing.
     */
    public function isUsed(FormLinkClaims $claims): bool
    {
        return FormLinkTokenUse::query()
            ->whereKey($claims->tokenId)
            ->where('tenant_id', $this->tenants->get()->getId())
            ->exists();
    }

    /**
     * Checks the token's signature, expiry, audience and binding, in that order. Writes nothing.
     */
    public function verify(
        #[SensitiveParameter]
        string $token,
        FormLinkAudience $audience,
        FormLinkBinding $expected,
    ): FormLinkVerification {
        $claims = $this->read($token);

        if ($claims instanceof FormLinkCheck) {
            return FormLinkVerification::refused($claims);
        }

        if ($this->hasExpired($claims)) {
            return FormLinkVerification::refused(FormLinkCheck::Expired);
        }

        if ($claims->audience !== $audience || ! $claims->binding->equals($expected)) {
            return FormLinkVerification::refused(FormLinkCheck::Mismatch);
        }

        return FormLinkVerification::valid($claims);
    }

    /**
     * Uses a token for an accepted submission: verifies it again as {@see verify()} does for {@see $audience}, then
     * writes its use mark. {@see FormLinkCheck::Valid} for the first use, {@see FormLinkCheck::Used} when the token was
     * used before, otherwise why it was refused. A token of another audience is a {@see FormLinkCheck::Mismatch}, and so
     * is an expected binding of another tenant than the current one.
     *
     * Of any number of concurrent calls for one token exactly one gets {@see FormLinkCheck::Valid}: the mark's key is
     * the token id and it is inserted with `ON CONFLICT DO NOTHING`, never read first. Marks of tokens that expired
     * more than {@see PRUNE_GRACE_SECONDS} ago are removed on the way; the grace keeps a mark while a worker whose
     * clock lags behind may still take its token for unexpired.
     */
    public function consume(
        #[SensitiveParameter]
        string $token,
        FormLinkBinding $expected,
        FormLinkAudience $audience = FormLinkAudience::Hosted,
    ): FormLinkCheck {
        $tenantId = $this->tenants->get()->getId();

        if (! hash_equals($tenantId, $expected->tenantId)) {
            return FormLinkCheck::Mismatch;
        }

        $verification = $this->verify($token, $audience, $expected);
        $claims       = $verification->claims;

        if (! $verification->isValid() || null === $claims) {
            return $verification->check;
        }

        $now = CarbonImmutable::now();

        FormLinkTokenUse::query()->where('expires_at', '<=', $now->subSeconds(self::PRUNE_GRACE_SECONDS))->delete();

        $inserted = FormLinkTokenUse::query()->insertOrIgnore([
            'id'         => $claims->tokenId,
            'tenant_id'  => $tenantId,
            'expires_at' => $claims->expiresAt,
            'used_at'    => $now,
        ]);

        return 1 === $inserted ? FormLinkCheck::Valid : FormLinkCheck::Used;
    }

    /**
     * The token's claims once its signature verifies and its shape is right, expired or not; otherwise why it was
     * refused. Whether it expired is {@see hasExpired()}.
     */
    private function read(#[SensitiveParameter] string $token): FormLinkClaims|FormLinkCheck
    {
        if ('' === $token || mb_strlen($token, '8bit') > self::MAX_TOKEN_LENGTH) {
            return FormLinkCheck::Invalid;
        }

        $parts = explode('.', $token);

        if (3 !== count($parts) || self::VERSION !== $parts[0]) {
            return FormLinkCheck::Invalid;
        }

        $signature = $this->decode($parts[2]);

        if (null === $signature || ! $this->verifies($parts[0] . '.' . $parts[1], $signature)) {
            return FormLinkCheck::Invalid;
        }

        $claims = $this->claims($this->decode($parts[1]));

        if (null === $claims) {
            return FormLinkCheck::Invalid;
        }

        return $claims;
    }

    private function hasExpired(FormLinkClaims $claims): bool
    {
        return $claims->expiresAt->lessThanOrEqualTo(CarbonImmutable::now());
    }

    /**
     * Builds the claims from a signed payload; null when its shape is not the one {@see issue()} writes.
     */
    private function claims(?string $json): ?FormLinkClaims
    {
        if (null === $json) {
            return null;
        }

        try {
            $data = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($data)) {
            return null;
        }

        $id       = $data['id'] ?? null;
        $tenant   = $data['t'] ?? null;
        $session  = $data['s'] ?? null;
        $node     = $data['n'] ?? null;
        $version  = $data['fv'] ?? null;
        $audience = is_string($data['aud'] ?? null) ? FormLinkAudience::tryFrom($data['aud']) : null;
        $expires  = $data['exp'] ?? null;

        if (! is_string($id) || ! Str::isUuid($id)
            || ! is_string($tenant) || '' === $tenant
            || ! is_string($session) || '' === $session
            || ! is_string($node) || '' === $node
            || ! is_int($version) || $version < 1
            || null === $audience
            || ! is_int($expires)) {
            return null;
        }

        return new FormLinkClaims(
            $id,
            new FormLinkBinding($tenant, $session, $node, $version),
            $audience,
            CarbonImmutable::createFromTimestamp($expires),
        );
    }

    /**
     * Compares the signature under the current key and every previous one. Every key is tried, so the time taken
     * does not tell which one matched.
     */
    private function verifies(string $signed, string $signature): bool
    {
        $valid = false;

        foreach ($this->verifyKeys() as $key) {
            $valid = hash_equals($this->mac($signed, $key), $signature) || $valid;
        }

        return $valid;
    }

    /**
     * The current key, then each previous key that derives. A malformed previous key is reported and skipped: it may
     * only cost the links it signed.
     *
     * @return list<string>
     */
    private function verifyKeys(): array
    {
        $keys = [$this->derive($this->appKey ?? '')];

        foreach ($this->previousKeys as $key) {
            try {
                $keys[] = $this->derive(is_string($key) ? $key : '');
            } catch (RuntimeException $exception) {
                report($exception);
            }
        }

        return $keys;
    }

    private function mac(string $signed, string $key): string
    {
        return hash_hmac('sha256', $signed, $key, true);
    }

    private function derive(#[SensitiveParameter] string $key): string
    {
        if ('' === $key) {
            throw new RuntimeException('The application key is empty; form links cannot be signed.');
        }

        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(mb_substr($key, 7), true);

            if (false === $decoded || '' === $decoded) {
                throw new RuntimeException('The application key is not valid base64.');
            }

            $key = $decoded;
        }

        return hash_hkdf('sha256', $key, 32, self::CONTEXT);
    }

    private function encode(string $bytes): string
    {
        return mb_rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function decode(string $text): ?string
    {
        if ('' === $text || 1 !== preg_match('/\A[A-Za-z0-9_-]+\z/', $text)) {
            return null;
        }

        $bytes = base64_decode(strtr($text, '-_', '+/'), true);

        return false === $bytes ? null : $bytes;
    }
}
