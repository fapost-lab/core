<?php

declare(strict_types=1);

namespace Tests\Unit\Domains\Channels\Telegram\MiniApp;

use App\Domains\Channels\Telegram\MiniApp\TelegramInitDataValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TelegramInitDataSigner;

/**
 * Telegram's initData check (core.telegram.org/bots/webapps, "Validating data received via the
 * Mini App"). The known-good vector was computed outside PHP, with Python's `hmac`, so it pins the
 * algorithm rather than this class agreeing with itself.
 */
final class TelegramInitDataValidatorTest extends TestCase
{
    private const string TOKEN = '123456:TEST-token';

    private const int AUTH_DATE = 1_767_225_600;

    private const string HASH = '00c68745714afc6b6676b74cce747044ed1d555ebd0726108508e909631fdc2f';

    /**
     * Fields in Telegram's order, not sorted; `signature` is part of the signed string.
     */
    private const string SIGNED = 'auth_date=1767225600&query_id=AAHdF6IQAAAAAN0XohDhrOrc'
        . '&user=%7B%22id%22%3A279058397%2C%22first_name%22%3A%22Vlad%22%2C%22username%22%3A%22vlad%22%7D'
        . '&signature=abc-_def&hash=' . self::HASH;

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function refusals(): iterable
    {
        yield 'another bot token' => [self::SIGNED, '654321:OTHER-token', self::AUTH_DATE];
        yield 'empty bot token' => [self::SIGNED, '', self::AUTH_DATE];
        yield 'empty initData' => ['', self::TOKEN, self::AUTH_DATE];
        yield 'tampered user' => [str_replace('279058397', '279058398', self::SIGNED), self::TOKEN, self::AUTH_DATE];
        yield 'signature dropped' => [str_replace('&signature=abc-_def', '', self::SIGNED), self::TOKEN, self::AUTH_DATE];
        yield 'field added' => [self::SIGNED . '&start_param=x', self::TOKEN, self::AUTH_DATE];
        yield 'repeated key' => ['auth_date=1&' . self::SIGNED, self::TOKEN, self::AUTH_DATE];
        yield 'no hash' => [str_replace('&hash=' . self::HASH, '', self::SIGNED), self::TOKEN, self::AUTH_DATE];
        yield 'malformed hash' => [str_replace(self::HASH, 'not-a-hash', self::SIGNED), self::TOKEN, self::AUTH_DATE];
        yield 'stale auth_date' => [self::SIGNED, self::TOKEN, self::AUTH_DATE + TelegramInitDataValidator::MAX_AGE_SECONDS + 1];
        yield 'auth_date ahead of the clock' => [self::SIGNED, self::TOKEN, self::AUTH_DATE - TelegramInitDataValidator::CLOCK_SKEW_SECONDS - 1];
    }

    public function test_it_accepts_data_signed_by_the_bot_token(): void
    {
        $data = new TelegramInitDataValidator()->validate(self::SIGNED, self::TOKEN, self::AUTH_DATE + 10);

        $this->assertNotNull($data);
        $this->assertSame(self::AUTH_DATE, $data->authDate);
        $this->assertSame(279_058_397, $data->userId);
        $this->assertSame('Vlad', $data->user['first_name'] ?? null);
        $this->assertSame('AAHdF6IQAAAAAN0XohDhrOrc', $data->queryId);
        $this->assertNull($data->startParam);
    }

    public function test_the_hash_is_compared_case_insensitively(): void
    {
        $upper = str_replace(self::HASH, mb_strtoupper(self::HASH), self::SIGNED);

        $this->assertNotNull(new TelegramInitDataValidator()->validate($upper, self::TOKEN, self::AUTH_DATE));
    }

    #[DataProvider('refusals')]
    public function test_it_refuses(string $initData, string $token, int $now): void
    {
        $this->assertNull(new TelegramInitDataValidator()->validate($initData, $token, $now));
    }

    public function test_the_age_limits_are_inclusive(): void
    {
        $validator = new TelegramInitDataValidator();

        $this->assertNotNull($validator->validate(self::SIGNED, self::TOKEN, self::AUTH_DATE + TelegramInitDataValidator::MAX_AGE_SECONDS));
        $this->assertNotNull($validator->validate(self::SIGNED, self::TOKEN, self::AUTH_DATE - TelegramInitDataValidator::CLOCK_SKEW_SECONDS));
    }

    public function test_signed_data_without_a_numeric_auth_date_is_refused(): void
    {
        $this->assertNull(new TelegramInitDataValidator()->validate(TelegramInitDataSigner::sign(self::TOKEN, ['auth_date' => 'soon']), self::TOKEN, self::AUTH_DATE));
        $this->assertNull(new TelegramInitDataValidator()->validate(TelegramInitDataSigner::sign(self::TOKEN, ['query_id' => 'q']), self::TOKEN, self::AUTH_DATE));
    }

    public function test_signed_data_with_a_user_that_has_no_id_is_refused(): void
    {
        $initData = TelegramInitDataSigner::sign(self::TOKEN, ['auth_date' => (string)self::AUTH_DATE, 'user' => '{"first_name":"Vlad"}']);

        $this->assertNull(new TelegramInitDataValidator()->validate($initData, self::TOKEN, self::AUTH_DATE));
    }

    public function test_keys_are_decoded_literally_not_as_php_arrays(): void
    {
        $initData = TelegramInitDataSigner::sign(self::TOKEN, ['auth_date' => (string)self::AUTH_DATE, 'start.param' => 'a b', 'x[y]' => 'z']);

        $data = new TelegramInitDataValidator()->validate($initData, self::TOKEN, self::AUTH_DATE);

        $this->assertNotNull($data);
        $this->assertNull($data->userId);
    }

    /**
     * A line feed or an `=` smuggled into a field can rebuild the same data-check-string from other
     * fields: here `user` hides inside `signature`, the hash still matches, and `user` disappears.
     */
    public function test_a_field_that_could_forge_another_line_is_refused(): void
    {
        $validator = new TelegramInitDataValidator();
        $genuine   = ['auth_date' => (string)self::AUTH_DATE, 'signature' => 'sig', 'user' => '{"id":42}'];

        $this->assertSame(42, $validator->validate(TelegramInitDataSigner::sign(self::TOKEN, $genuine), self::TOKEN, self::AUTH_DATE)?->userId);

        $hash = mb_substr(TelegramInitDataSigner::sign(self::TOKEN, $genuine), -64);

        $mergedValue = 'auth_date=' . self::AUTH_DATE . '&signature=sig%0Auser%3D%7B%22id%22%3A42%7D&hash=' . $hash;
        $this->assertNull($validator->validate($mergedValue, self::TOKEN, self::AUTH_DATE));

        $equalsInKey = TelegramInitDataSigner::sign(self::TOKEN, ['auth_date' => (string)self::AUTH_DATE, 'start_param=a' => 'b']);
        $this->assertNull($validator->validate($equalsInKey, self::TOKEN, self::AUTH_DATE));
    }
}
