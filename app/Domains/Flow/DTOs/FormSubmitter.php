<?php

declare(strict_types=1);

namespace App\Domains\Flow\DTOs;

/**
 * Who submits a form from a messenger's web app, as the messenger vouched for it (Telegram's initData): the channel
 * whose bot signed the launch data and the messenger's own id of the person. The submission is accepted only when
 * that channel belongs to the session's assistant and the person is the session's contact on it.
 */
final readonly class FormSubmitter
{
    public function __construct(
        public string $channelId,
        public string $externalUserId,
    ) {
    }
}
