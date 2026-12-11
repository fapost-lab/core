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
 * Asks for a link to reset the console password. A guest page, like the sign-in: a signed-in visitor is sent on.
 *
 * The answer is the same whatever the email is (see {@see PasswordResetService}): an unknown address, an account that may
 * not sign in and a real one all get the same flash message.
 */
final class ForgotPasswordController extends Controller
{
    public function show(): Response|SymfonyResponse
    {
        if (Auth::guard()->check()) {
            return Inertia::location(route('console.admin.dashboard'));
        }

        return Inertia::render('Auth/ForgotPassword', [
            'action'   => route('console.auth.password.email'),
            'loginUrl' => route('console.auth.login'),
        ]);
    }

    public function store(Request $request, PasswordResetService $reset): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
        ]);

        $reset->requestLink($validated['email'], (string) $request->ip(), app()->getLocale());

        Inertia::flash('success', __('auth.password_reset.sent'));

        return back();
    }
}
