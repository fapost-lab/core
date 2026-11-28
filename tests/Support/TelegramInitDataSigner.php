<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Signs Telegram Mini App initData the way Telegram does, for tests: every field sorted by key,
 * `key=<value>` joined with a line feed, HMAC-SHA-256 under the secret HMAC-SHA-256(key "WebAppData",
 * bot token). The production check is pinned separately by a vector computed outside PHP
 * ({@see \Tests\Unit\Domains\Channels\Telegram\MiniApp\TelegramInitDataValidatorTest}).
 */
final class TelegramInitDataSigner
{
    /**
     * @param  array<string, string>  $fields  Decoded fields, in the order they go on the wire.
     */
    public static function sign(string $botToken, array $fields): string
    {
        $sorted = $fields;
        ksort($sorted, SORT_STRING);

        $lines = [];

        foreach ($sorted as $key => $value) {
            $lines[] = $key . '=' . $value;
        }

        $secret = hash_hmac('sha256', $botToken, 'WebAppData', true);
        $hash   = hash_hmac('sha256', implode("\n", $lines), $secret);

        return http_build_query($fields, '', '&', PHP_QUERY_RFC3986) . '&hash=' . $hash;
    }

    /**
     * initData of a Mini App opened just now by Telegram user 42.
     */
    public static function freshFor(string $botToken): string
    {
        return self::sign($botToken, ['auth_date' => (string)time(), 'user' => '{"id":42,"first_name":"Jane"}']);
    }
}
