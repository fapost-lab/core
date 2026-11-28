<?php

declare(strict_types=1);

namespace App\Domains\Channels\Telegram\MiniApp;

/**
 * Telegram Mini App launch data whose `hash` has been checked against a bot token.
 *
 * Holds the decoded fields only, never the raw initData string: it is a bearer credential
 * for as long as `auth_date` stays fresh.
 */
final readonly class TelegramInitData
{
    /**
     * @param  array<string, mixed>|null  $user  The decoded `user` object (WebAppUser), when Telegram sent one.
     */
    public function __construct(
        public int $authDate,
        public ?int $userId,
        public ?array $user,
        public ?string $queryId,
        public ?string $startParam,
    ) {
    }
}
