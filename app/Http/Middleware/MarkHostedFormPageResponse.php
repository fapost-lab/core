<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\Flow\Services\HostedFormPage;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Wraps the stack of `GET f/{token}` that follows `tenant`, so every answer of that URL once the tenant is resolved
 * carries what its path being the link's only credential asks for: never cached or indexed, and no referrer sent from
 * it. The controller's pages are covered, and so are the answers it does not give itself, a throttle's 429 and a
 * failure's 500. What `tenant` itself answers (a 404 for an unknown host) goes out without them: there is no tenant, so
 * no link of ours to protect.
 *
 * A 429 is also drawn as the page's own server-side "too many attempts" page, in the tenant's language, instead of the framework's English one.
 */
final class MarkHostedFormPageResponse
{
    /** What the page tells a browser and a proxy: the URL carries the link's only credential. */
    private const array HEADERS = [
        'Cache-Control'   => 'no-store, private',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag'    => 'noindex, nofollow',
    ];

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (Response::HTTP_TOO_MANY_REQUESTS === $response->getStatusCode()) {
            $retryAfter = $response->headers->get('Retry-After');
            $response   = response()->view('forms.hosted', ['data' => app(HostedFormPage::class)->throttled(), 'payload' => null], Response::HTTP_TOO_MANY_REQUESTS);

            if (null !== $retryAfter) {
                $response->headers->set('Retry-After', $retryAfter);
            }
        }

        $response->headers->add(self::HEADERS);

        return $response;
    }
}
