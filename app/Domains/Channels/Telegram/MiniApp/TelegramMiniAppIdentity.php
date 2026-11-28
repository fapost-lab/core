<?php

declare(strict_types=1);

namespace App\Domains\Channels\Telegram\MiniApp;

/**
 * Who opened the Mini App and through which bot, once their initData has been verified.
 *
 * Carries the channel id, never the channel or its token: whoever checks the request against a
 * session loads the channel again.
 */
final readonly class TelegramMiniAppIdentity
{
    /**
     * Request attribute under which {@see \App\Http\Middleware\TmaAuthMiddleware} stores the identity.
     */
    public const string REQUEST_ATTRIBUTE = 'tma.identity';

    public function __construct(
        public string $channelId,
        public TelegramInitData $initData,
    ) {
    }
}
