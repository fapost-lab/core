<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Forms;

use App\Domains\Forms\DTOs\FormLinkBinding;
use App\Domains\Forms\Enums\FormLinkAudience;
use App\Domains\Forms\Enums\FormLinkCheck;
use App\Domains\Forms\Models\FormLinkTokenUse;
use App\Domains\Forms\Services\FormLinkTokenService;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\Feature\FeatureTestCase;

/**
 * The signed form link token: bound to (tenant, session, node, form version) and an audience, with a lifetime, and
 * single-use for the hosted page.
 */
final class FormLinkTokenServiceTest extends FeatureTestCase
{
    private const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    private const string SESSION_ID = '01936f0e-8c6a-7b3e-9a51-2f1d4c8b6e01';

    private const string KEY = 'base64:AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';

    private const string OLD_KEY = 'base64:HxweHRwbGhkYFxYVFBMSERAPDg0MCwoJCAcGBQQDAgE=';

    private FormLinkTokenService $tokens;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(TenantContextInterface::class)->set(Tenant::query()->firstOrFail());
        $this->tokens = $this->service(self::KEY);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_an_issued_token_verifies_for_its_binding_and_audience(): void
    {
        $issued = $this->tokens->issue($this->binding(), FormLinkAudience::Hosted);

        $verification = $this->tokens->verify($issued->token, FormLinkAudience::Hosted, $this->binding());

        $this->assertTrue($verification->isValid());
        $this->assertSame(FormLinkCheck::Valid, $verification->check);
        $this->assertTrue($verification->claims->binding->equals($this->binding()));
        $this->assertSame(FormLinkAudience::Hosted, $verification->claims->audience);
        $this->assertTrue($issued->expiresAt->equalTo($verification->claims->expiresAt));
    }

    public function test_the_service_resolved_from_the_container_signs_with_the_application_key(): void
    {
        $resolved = $this->app->make(FormLinkTokenService::class);

        $issued = $resolved->issue($this->binding(), FormLinkAudience::Telegram);

        $this->assertTrue($resolved->verify($issued->token, FormLinkAudience::Telegram, $this->binding())->isValid());
        $this->assertSame(
            FormLinkCheck::Invalid,
            $this->tokens->verify($issued->token, FormLinkAudience::Telegram, $this->binding())->check,
        );
    }

    public function test_the_default_lifetime_applies_when_none_is_named(): void
    {
        CarbonImmutable::setTestNow('2026-11-30 12:00:00');

        $issued = $this->tokens->issue($this->binding(), FormLinkAudience::Hosted);

        $this->assertSame(
            CarbonImmutable::now()->addSeconds(FormLinkTokenService::DEFAULT_TTL_SECONDS)->getTimestamp(),
            $issued->expiresAt->getTimestamp(),
        );
    }

    public function test_a_token_with_a_tampered_claim_or_signature_is_invalid(): void
    {
        $token                          = $this->tokens->issue($this->binding(), FormLinkAudience::Hosted)->token;
        [$version, $claims, $signature] = explode('.', $token);

        $decoded      = json_decode(base64_decode(strtr($claims, '-_', '+/')), true);
        $decoded['s'] = '01936f0e-8c6a-7b3e-9a51-2f1d4c8b6e02';
        $forgedClaims = mb_rtrim(strtr(base64_encode((string) json_encode($decoded)), '+/', '-_'), '=');

        $flipped    = $signature;
        $flipped[0] = 'A' === $flipped[0] ? 'B' : 'A';

        foreach ([
            $version . '.' . $forgedClaims . '.' . $signature,
            $version . '.' . $claims . '.' . $flipped,
            'v2.' . $claims . '.' . $signature,
            $version . '.' . $claims,
            $token . '.extra',
            '',
            str_repeat('a', 3000),
            'v1.!!!.' . $signature,
        ] as $tampered) {
            $this->assertSame(
                FormLinkCheck::Invalid,
                $this->tokens->verify($tampered, FormLinkAudience::Hosted, $this->binding())->check,
                $tampered,
            );
        }
    }

    public function test_without_an_application_key_nothing_is_signed_accepted_or_marked(): void
    {
        $token   = $this->hostedToken();
        $keyless = $this->service(null);

        foreach ([
            fn (): mixed => $keyless->issue($this->binding(), FormLinkAudience::Hosted),
            fn (): mixed => $keyless->verify($token, FormLinkAudience::Hosted, $this->binding()),
            fn (): mixed => $keyless->consume($token, $this->binding()),
        ] as $call) {
            try {
                $call();
                $this->fail('A keyless service signed or accepted a token.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('application key is empty', $exception->getMessage());
            }
        }

        $this->assertSame(0, FormLinkTokenUse::query()->count());
    }

    public function test_a_token_signed_with_another_key_is_invalid(): void
    {
        $token = $this->service(self::OLD_KEY)->issue($this->binding(), FormLinkAudience::Hosted)->token;

        $this->assertSame(
            FormLinkCheck::Invalid,
            $this->tokens->verify($token, FormLinkAudience::Hosted, $this->binding())->check,
        );
    }

    public function test_a_token_signed_with_a_previous_key_still_verifies_after_a_rotation(): void
    {
        $token   = $this->service(self::OLD_KEY)->issue($this->binding(), FormLinkAudience::Hosted)->token;
        $rotated = $this->service(self::KEY, [self::OLD_KEY]);

        $this->assertTrue($rotated->verify($token, FormLinkAudience::Hosted, $this->binding())->isValid());
    }

    public function test_a_token_bound_elsewhere_is_a_mismatch(): void
    {
        $token = $this->tokens->issue($this->binding(), FormLinkAudience::Hosted)->token;

        foreach ([
            'tenant'       => new FormLinkBinding('00000000-0000-0000-0000-000000000002', self::SESSION_ID, 'form_1', 3),
            'session'      => new FormLinkBinding(self::TENANT_ID, '01936f0e-8c6a-7b3e-9a51-2f1d4c8b6e02', 'form_1', 3),
            'node'         => new FormLinkBinding(self::TENANT_ID, self::SESSION_ID, 'form_2', 3),
            'form version' => new FormLinkBinding(self::TENANT_ID, self::SESSION_ID, 'form_1', 4),
        ] as $what => $expected) {
            $this->assertSame(
                FormLinkCheck::Mismatch,
                $this->tokens->verify($token, FormLinkAudience::Hosted, $expected)->check,
                'another ' . $what,
            );
        }
    }

    public function test_a_token_for_another_audience_is_a_mismatch(): void
    {
        $telegram = $this->tokens->issue($this->binding(), FormLinkAudience::Telegram)->token;
        $hosted   = $this->tokens->issue($this->binding(), FormLinkAudience::Hosted)->token;

        $this->assertSame(
            FormLinkCheck::Mismatch,
            $this->tokens->verify($telegram, FormLinkAudience::Hosted, $this->binding())->check,
        );
        $this->assertSame(
            FormLinkCheck::Mismatch,
            $this->tokens->verify($hosted, FormLinkAudience::Telegram, $this->binding())->check,
        );
    }

    public function test_a_token_expires_at_the_end_of_its_lifetime(): void
    {
        CarbonImmutable::setTestNow('2026-11-30 12:00:00');
        $token = $this->tokens->issue($this->binding(), FormLinkAudience::Hosted, 600)->token;

        CarbonImmutable::setTestNow('2026-11-30 12:09:59');
        $this->assertTrue($this->tokens->verify($token, FormLinkAudience::Hosted, $this->binding())->isValid());

        CarbonImmutable::setTestNow('2026-11-30 12:10:00');
        $this->assertSame(
            FormLinkCheck::Expired,
            $this->tokens->verify($token, FormLinkAudience::Hosted, $this->binding())->check,
        );
    }

    public function test_a_lifetime_outside_the_allowed_range_is_refused(): void
    {
        foreach ([0, -1, FormLinkTokenService::MAX_TTL_SECONDS + 1] as $ttl) {
            try {
                $this->tokens->issue($this->binding(), FormLinkAudience::Hosted, $ttl);
                $this->fail('A lifetime of ' . $ttl . ' seconds was accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_verifying_writes_nothing(): void
    {
        $token = $this->tokens->issue($this->binding(), FormLinkAudience::Hosted)->token;

        $this->tokens->verify($token, FormLinkAudience::Hosted, $this->binding());
        $this->tokens->verify($token, FormLinkAudience::Hosted, $this->binding());

        $this->assertSame(0, FormLinkTokenUse::query()->count());
    }

    public function test_a_hosted_token_is_used_once(): void
    {
        $token = $this->hostedToken();

        $this->assertSame(FormLinkCheck::Valid, $this->tokens->consume($token, $this->binding()));
        $this->assertSame(FormLinkCheck::Used, $this->tokens->consume($token, $this->binding()));
        $this->assertSame(1, FormLinkTokenUse::query()->count());
    }

    public function test_of_two_requests_racing_on_one_token_only_one_uses_it(): void
    {
        $token = $this->hostedToken();

        // Both requests verify before either has used the token, then both try to use it.
        $this->assertTrue($this->tokens->verify($token, FormLinkAudience::Hosted, $this->binding())->isValid());
        $this->assertTrue($this->tokens->verify($token, FormLinkAudience::Hosted, $this->binding())->isValid());

        $this->assertSame(FormLinkCheck::Valid, $this->tokens->consume($token, $this->binding()));
        $this->assertSame(FormLinkCheck::Used, $this->tokens->consume($token, $this->binding()));
    }

    public function test_using_a_token_never_reads_its_mark_before_inserting_it(): void
    {
        $token   = $this->hostedToken();
        $queries = [];

        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            if (str_contains($query->sql, 'form_link_token_uses')) {
                $queries[] = mb_strtolower($query->sql);
            }
        });

        $this->tokens->consume($token, $this->binding());

        // The only guard against a concurrent use is the primary key: a read before the insert would leave a window
        // in which two requests both see no mark.
        $reads   = array_filter($queries, static fn (string $sql): bool => str_starts_with($sql, 'select'));
        $inserts = array_values(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'insert')));

        $this->assertSame([], array_values($reads));
        $this->assertCount(1, $inserts);
        $this->assertTrue(
            str_contains($inserts[0], 'on conflict do nothing') || str_contains($inserts[0], 'insert or ignore'),
            $inserts[0],
        );
    }

    public function test_another_token_of_the_same_binding_is_used_separately(): void
    {
        $this->assertSame(FormLinkCheck::Valid, $this->tokens->consume($this->hostedToken(), $this->binding()));
        $this->assertSame(FormLinkCheck::Valid, $this->tokens->consume($this->hostedToken(), $this->binding()));
    }

    public function test_using_a_token_checks_it_as_verifying_does(): void
    {
        CarbonImmutable::setTestNow('2026-11-30 12:00:00');
        $token = $this->hostedToken(60);
        $other = new FormLinkBinding(self::TENANT_ID, self::SESSION_ID, 'form_2', 3);

        $this->assertSame(FormLinkCheck::Invalid, $this->tokens->consume($token . 'x', $this->binding()));
        $this->assertSame(FormLinkCheck::Mismatch, $this->tokens->consume($token, $other));

        CarbonImmutable::setTestNow('2026-11-30 12:01:00');

        $this->assertSame(FormLinkCheck::Expired, $this->tokens->consume($token, $this->binding()));
        $this->assertSame(0, FormLinkTokenUse::query()->count());
    }

    public function test_a_token_of_another_tenant_is_not_used_in_this_one(): void
    {
        $foreign = new FormLinkBinding('00000000-0000-0000-0000-000000000002', self::SESSION_ID, 'form_1', 3);
        $token   = $this->tokens->issue($foreign, FormLinkAudience::Hosted)->token;

        $this->assertSame(FormLinkCheck::Mismatch, $this->tokens->consume($token, $foreign));
        $this->assertSame(0, FormLinkTokenUse::query()->count());
    }

    public function test_a_telegram_token_is_used_only_as_a_telegram_token_and_still_opens_after(): void
    {
        $token = $this->tokens->issue($this->binding(), FormLinkAudience::Telegram)->token;

        $this->assertSame(FormLinkCheck::Mismatch, $this->tokens->consume($token, $this->binding()));
        $this->assertSame(0, FormLinkTokenUse::query()->count());

        $this->assertSame(FormLinkCheck::Valid, $this->tokens->consume($token, $this->binding(), FormLinkAudience::Telegram));
        $this->assertSame(FormLinkCheck::Used, $this->tokens->consume($token, $this->binding(), FormLinkAudience::Telegram));
        $this->assertSame(1, FormLinkTokenUse::query()->count());

        // Opening the Mini App again only verifies, and verifying ignores the mark.
        $this->assertTrue($this->tokens->verify($token, FormLinkAudience::Telegram, $this->binding())->isValid());
    }

    public function test_inspecting_checks_signature_expiry_and_audience_but_not_the_binding_and_writes_nothing(): void
    {
        $foreign = new FormLinkBinding(self::TENANT_ID, '01936f0e-8c6a-7b3e-9a51-2f1d4c8b6e99', 'form_9', 7);
        $token   = $this->tokens->issue($foreign, FormLinkAudience::Hosted, 60)->token;

        $inspection = $this->tokens->inspect($token, FormLinkAudience::Hosted);

        $this->assertTrue($inspection->isValid());
        $this->assertTrue($inspection->claims->binding->equals($foreign));
        $this->assertSame(FormLinkCheck::Mismatch, $this->tokens->inspect($token, FormLinkAudience::Telegram)->check);
        $this->assertSame(FormLinkCheck::Invalid, $this->tokens->inspect($token . 'x', FormLinkAudience::Hosted)->check);
        $this->assertSame(FormLinkCheck::Invalid, $this->service(self::OLD_KEY)->inspect($token, FormLinkAudience::Hosted)->check);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(2));
        $expired = $this->tokens->inspect($token, FormLinkAudience::Hosted);
        $this->assertSame(FormLinkCheck::Expired, $expired->check);
        $this->assertFalse($expired->isValid());
        $this->assertTrue($expired->claims->binding->equals($foreign));
        $this->assertSame(FormLinkCheck::Expired, $this->tokens->verify($token, FormLinkAudience::Hosted, $foreign)->check);
        $this->assertNull($this->tokens->verify($token, FormLinkAudience::Hosted, $foreign)->claims);
        $this->assertSame(0, FormLinkTokenUse::query()->count());
    }

    public function test_whether_a_token_was_used_is_read_by_its_id(): void
    {
        $token  = $this->hostedToken();
        $claims = $this->tokens->inspect($token, FormLinkAudience::Hosted)->claims;

        $this->assertFalse($this->tokens->isUsed($claims));

        $this->tokens->consume($token, $this->binding());

        $this->assertTrue($this->tokens->isUsed($claims));
        $this->assertFalse($this->tokens->isUsed($this->tokens->inspect($this->hostedToken(), FormLinkAudience::Hosted)->claims));
    }

    public function test_marks_are_kept_for_a_grace_period_after_their_token_expired(): void
    {
        CarbonImmutable::setTestNow('2026-11-30 12:00:00');
        $this->assertSame(FormLinkCheck::Valid, $this->tokens->consume($this->hostedToken(60), $this->binding()));

        CarbonImmutable::setTestNow('2026-11-30 12:30:00');
        $this->assertSame(FormLinkCheck::Valid, $this->tokens->consume($this->hostedToken(60), $this->binding()));
        $this->assertSame(2, FormLinkTokenUse::query()->count());

        CarbonImmutable::setTestNow('2026-11-30 13:01:00');
        $this->assertSame(FormLinkCheck::Valid, $this->tokens->consume($this->hostedToken(60), $this->binding()));
        $this->assertSame(2, FormLinkTokenUse::query()->count());
    }

    public function test_a_short_lifetime_is_never_rounded_down(): void
    {
        CarbonImmutable::setTestNow('2026-11-30 12:00:00.900000');

        $issued = $this->tokens->issue($this->binding(), FormLinkAudience::Hosted, 1);

        $this->assertSame(CarbonImmutable::parse('2026-11-30 12:00:02')->getTimestamp(), $issued->expiresAt->getTimestamp());
    }

    /**
     * @param  list<string>  $previousKeys
     */
    private function service(?string $key, array $previousKeys = []): FormLinkTokenService
    {
        return new FormLinkTokenService($this->app->make(TenantContextInterface::class), $key, $previousKeys);
    }

    private function binding(): FormLinkBinding
    {
        return new FormLinkBinding(self::TENANT_ID, self::SESSION_ID, 'form_1', 3);
    }

    private function hostedToken(?int $ttlSeconds = null): string
    {
        return $this->tokens->issue($this->binding(), FormLinkAudience::Hosted, $ttlSeconds)->token;
    }
}
