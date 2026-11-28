<?php

declare(strict_types=1);

namespace App\Domains\Channels\Telegram\MiniApp;

/**
 * Checks Telegram Mini App initData against one bot token.
 *
 * The algorithm is Telegram's, from "Validating data received via the Mini App"
 * (https://core.telegram.org/bots/webapps#validating-data-received-via-the-mini-app):
 * the data-check-string is every received field except `hash`, sorted by key, written as
 * `key=<value>` and joined with a line feed; the secret key is HMAC-SHA-256 of the bot token
 * keyed with the constant `WebAppData`; the data is genuine when the hex HMAC-SHA-256 of the
 * data-check-string under that secret equals `hash`. `signature` is a received field and stays
 * in the string — only Telegram's third-party (Ed25519) check leaves it out.
 *
 * Any failure is the same `null`: the caller answers one refusal and never says which check failed.
 */
final class TelegramInitDataValidator
{
    /**
     * Oldest `auth_date` accepted, in seconds. Mini App launch data is a bearer credential; a day
     * covers a form left open, and the signed link token will narrow it further.
     */
    public const int MAX_AGE_SECONDS = 86_400;

    /**
     * How far `auth_date` may lie ahead of this server's clock, in seconds.
     */
    public const int CLOCK_SKEW_SECONDS = 60;

    private const string SECRET_KEY_CONSTANT = 'WebAppData';

    /**
     * @param  int  $now  Current Unix time.
     */
    public function validate(string $initData, string $botToken, int $now): ?TelegramInitData
    {
        if ('' === $initData || '' === $botToken) {
            return null;
        }

        $fields = $this->parse($initData);

        if (null === $fields) {
            return null;
        }

        $hash = $fields['hash'] ?? '';

        if (1 !== preg_match('/^[0-9a-f]{64}$/i', $hash)) {
            return null;
        }

        unset($fields['hash']);
        ksort($fields, SORT_STRING);

        $lines = [];

        foreach ($fields as $key => $value) {
            $lines[] = $key . '=' . $value;
        }

        $secretKey = hash_hmac('sha256', $botToken, self::SECRET_KEY_CONSTANT, true);
        $expected  = hash_hmac('sha256', implode("\n", $lines), $secretKey);

        if (!hash_equals($expected, mb_strtolower($hash))) {
            return null;
        }

        return $this->verifiedData($fields, $now);
    }

    /**
     * Splits the query string the way the client's `URLSearchParams` builds it. `parse_str` is not
     * used: it rewrites dots and spaces in keys and turns `[...]` keys into arrays, which changes the
     * data-check-string. A repeated key is refused rather than resolved, and so is a field that
     * {@see couldForgeALine()}.
     *
     * @return array<string, string>|null
     */
    private function parse(string $initData): ?array
    {
        $fields = [];

        foreach (explode('&', $initData) as $pair) {
            if ('' === $pair) {
                continue;
            }

            $separator = mb_strpos($pair, '=');
            $key       = urldecode(false === $separator ? $pair : mb_substr($pair, 0, $separator));
            $value     = false === $separator ? '' : urldecode(mb_substr($pair, $separator + 1));

            if (array_key_exists($key, $fields) || $this->couldForgeALine($key, $value)) {
                return null;
            }

            $fields[$key] = $value;
        }

        return $fields;
    }

    /**
     * Whether a field could stand for other lines of the data-check-string. A decoded line feed in a
     * key or value, or an `=` in a key, lets whoever holds genuine initData regroup its fields into
     * the same signed string — `signature=sig\nuser={...}` instead of two fields — and drop `user`
     * or `start_param` while the hash still verifies. Telegram's fields carry neither (its JSON
     * escapes line feeds), so such a field is refused.
     */
    private function couldForgeALine(string $key, string $value): bool
    {
        return str_contains($key, "\n") || str_contains($key, '=') || str_contains($value, "\n");
    }

    /**
     * @param  array<string, string>  $fields  The authenticated fields, `hash` removed.
     */
    private function verifiedData(array $fields, int $now): ?TelegramInitData
    {
        $authDate = $fields['auth_date'] ?? '';

        if (!ctype_digit($authDate)) {
            return null;
        }

        $authDate = (int)$authDate;

        if ($now - $authDate > self::MAX_AGE_SECONDS || $authDate - $now > self::CLOCK_SKEW_SECONDS) {
            return null;
        }

        $user   = null;
        $userId = null;

        if (array_key_exists('user', $fields)) {
            $user = json_decode($fields['user'], true);

            if (!is_array($user) || !is_int($user['id'] ?? null)) {
                return null;
            }

            /** @var array<string, mixed> $user */
            $userId = $user['id'];
        }

        return new TelegramInitData(
            authDate: $authDate,
            userId: $userId,
            user: $user,
            queryId: $fields['query_id'] ?? null,
            startParam: $fields['start_param'] ?? null,
        );
    }
}
