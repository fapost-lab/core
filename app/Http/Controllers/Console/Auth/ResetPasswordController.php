<?php

declare(strict_types=1);

namespace App\Http\Controllers\Console\Auth;

use App\Domains\Staff\Services\PasswordResetService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The page the reset link opens, and the form on it. A guest page, like the sign-in.
 *
 * The link is not checked when the page opens: a check on a visit would tell anyone who can guess an address whether a
 * link is still live. The token is checked once, when the new password is posted, and a failure there is one message.
 * The visitor is not signed in by a reset; they sign in with the new password.
 */
final class ResetPasswordController extends Controller
{
    public function show(Request $request, string $token): Response|SymfonyResponse
    {
        if (Auth::guard()->check()) {
            return Inertia::location(route('console.admin.dashboard'));
        }

        // A crafted link may carry `email[]=`: anything but a string is left out rather than cast.
        $email = $request->query('email');

        return Inertia::render('Auth/ResetPassword', [
            'action'     => route('console.auth.password.update'),
            'requestUrl' => route('console.auth.password.request'),
            'token'      => $token,
            'email'      => is_string($email) ? $email : '',
        ]);
    }

    public function store(Request $request, PasswordResetService $reset): RedirectResponse
    {
        $validated = $request->validate([
            'token'    => ['required', 'string'],
            'email'    => ['required', 'string', 'email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $reset->reset($validated['token'], $validated['email'], $validated['password'], (string) $request->ip());

        // Flash data, not the session: a shared prop is kept in the history and the message would come back on Back.
        Inertia::flash('success', __('auth.password_reset.done'));

        return redirect()->route('console.auth.login');
    }
}
