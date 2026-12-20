<?php

namespace Forest\Identity\Http\Controllers\Auth;

use Forest\Kernel\Http\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class EmailVerificationPromptController extends Controller
{
    /**
     * Show the email verification prompt page.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        return $request->user()->hasVerifiedEmail()
                    ? redirect()->intended(config('fortify.home'))
                    : Inertia::render('Identity/auth/verify-email', ['status' => $request->session()->get('status')]);
    }
}
