<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\View\View;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class ForgotPasswordController extends Controller
{
    public function create(): View
    {
        return view('auth.forgot-password');
    }

    /**
     * Confirmed live 2026-12-12: a bad/expired SMTP credential makes
     * Password::sendResetLink() throw a genuine
     * Symfony\Component\Mailer\Exception\TransportException (an
     * authentication-failure "535" response here, but any transport-layer
     * failure throws the same way) -- Laravel's own status-string return
     * value only ever covers "no such user"/"too many attempts"/etc., it
     * never catches the mailer actually failing to send, so this crashed
     * the whole request with a raw 500 on a page reachable by anyone, not
     * just an admin. Caught here the same way this codebase already
     * degrades gracefully for every other unreliable external service
     * (RouterOS, ZeroTier, a payment gateway) -- log it, show a plain
     * "try again later" message, never a stack trace.
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        try {
            $status = Password::sendResetLink($request->only('email'));
        } catch (TransportExceptionInterface $exception) {
            Log::error('Password reset email could not be sent (mail transport failure).', [
                'email' => $request->input('email'),
                'exception' => $exception->getMessage(),
            ]);

            return back()->withErrors(['email' => 'Could not send the reset email right now -- please try again shortly.'])->onlyInput('email');
        }

        if ($status !== Password::RESET_LINK_SENT && $status !== Password::INVALID_USER) {
            return back()->withErrors(['email' => __($status)])->onlyInput('email');
        }

        return back()->with('status', 'If that email belongs to an active user, a password reset link has been sent.');
    }
}
