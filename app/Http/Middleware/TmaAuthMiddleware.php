<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\Channels\Telegram\MiniApp\TelegramMiniAppAuthenticator;
use App\Domains\Channels\Telegram\MiniApp\TelegramMiniAppIdentity;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a Telegram Mini App request through only when its `X-Telegram-Init-Data` header verifies
 * against one of the tenant's active Telegram bots.
 *
 * Runs after the `tenant` middleware. Every environment verifies; there is no local bypass. A
 * refusal says nothing about why, and the header is never logged or echoed. The verified identity
 * is stored on the request under {@see TelegramMiniAppIdentity::REQUEST_ATTRIBUTE}.
 */
final class TmaAuthMiddleware
{
    public const string HEADER = 'X-Telegram-Init-Data';

    public function __construct(
        private readonly TelegramMiniAppAuthenticator $authenticator,
    ) {
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $identity = $this->authenticator->authenticate(
            (string)$request->header(self::HEADER, ''),
            Carbon::now()->getTimestamp(),
        );

        if (null === $identity) {
            return new JsonResponse([
                'message' => 'Telegram initData is invalid.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $request->attributes->set(TelegramMiniAppIdentity::REQUEST_ATTRIBUTE, $identity);

        return $next($request);
    }
}
