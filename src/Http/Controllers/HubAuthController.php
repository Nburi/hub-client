<?php

namespace NothingToDo\HubClient\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;
use NothingToDo\HubClient\HubAccounts;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;
use Throwable;

/**
 * "Mit nothing-to-do anmelden": /auth/hub/redirect → hub → /auth/hub/callback.
 * Lives under /auth/hub/* so an app's own /oauth/* (e.g. Passport for MCP) stays untouched.
 */
class HubAuthController
{
    public function redirect(Request $request): SymfonyRedirect
    {
        return Socialite::driver('nothing-to-do')->setRequest($request)->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        $login = (string) config('hub-client.auth_routes.login', '/login');

        if ($request->has('error')) {
            return redirect($login)->with('status', 'Die Anmeldung über nothing-to-do wurde abgebrochen.');
        }

        try {
            // The driver instance is cached by Socialite; give it *this* request (state, code).
            $hubUser = Socialite::driver('nothing-to-do')->setRequest($request)->user();
        } catch (Throwable $e) {
            Log::warning('nothing-to-do hub sign-in failed: '.$e->getMessage());

            return redirect($login)->with('status', 'Die Anmeldung über nothing-to-do hat nicht geklappt. Bitte versuche es noch einmal.');
        }

        $user = HubAccounts::resolve($hubUser);
        Auth::login($user, remember: true);
        $request->session()->regenerate();

        return redirect()->intended((string) config('hub-client.auth_routes.home', '/'));
    }
}
