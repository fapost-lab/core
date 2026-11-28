<?php

declare(strict_types=1);

namespace App\Domains\Channels\Telegram\MiniApp;

use App\Domains\Channels\Enums\ChannelTypeEnum;
use App\Domains\Channels\Models\Channel;
use App\Domains\Tenancy\Contracts\TenantContextInterface;

/**
 * Finds which of the current tenant's Telegram bots signed a Mini App's initData.
 *
 * The request names no channel yet, so every active Telegram channel of the tenant is tried; the
 * first whose token verifies the data is the bot that launched the Mini App. Runs inside the tenant
 * context the `tenant` middleware set: the tenant schema holds only that tenant's channels, and the
 * query names the tenant as well, so another tenant's bot never verifies. No active Telegram channel,
 * or none that verifies, is a refusal.
 */
final class TelegramMiniAppAuthenticator
{
    public function __construct(
        private readonly TelegramInitDataValidator $validator,
        private readonly TenantContextInterface $tenantContext,
    ) {
    }

    /**
     * @param  int  $now  Current Unix time.
     */
    public function authenticate(string $initData, int $now): ?TelegramMiniAppIdentity
    {
        if ('' === $initData) {
            return null;
        }

        $channels = Channel::query()
            ->active()
            ->where('tenant_id', $this->tenantContext->get()->getId())
            ->where('type', ChannelTypeEnum::Telegram->value)
            ->get();

        foreach ($channels as $channel) {
            $verified = $this->validator->validate($initData, (string)$channel->token, $now);

            if (null !== $verified) {
                return new TelegramMiniAppIdentity($channel->getId(), $verified);
            }
        }

        return null;
    }
}
