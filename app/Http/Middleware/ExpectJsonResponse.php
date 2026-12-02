<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes the request ask for JSON, so a route without a session answers every refusal — a failed validation, a rate
 * limit — as JSON whatever the client sent in `Accept`. Without it a plain form post would get the framework's redirect
 * back with errors flashed into a session the route does not have.
 */
final class ExpectJsonResponse
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');

        return $next($request);
    }
}
