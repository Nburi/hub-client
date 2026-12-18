<?php

namespace NothingToDo\HubClient\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;
use NothingToDo\HubClient\Exceptions\AccountConflict;
use NothingToDo\HubClient\HubAccounts;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;
use Throwable;

/**
 * "Mit nothing-to-do hub anmelden", "verbinden" and "trennen" (docs/family.md):
 *
 *   GET  /auth/hub/redirect    sign in (guest); ?return=/path = where to land afterwards
 *   GET  /auth/hub/connect     connect the hub account to the signed-in account (?return=/einstellungen)
 *   GET  /auth/hub/callback    where the hub sends the person back – for both of the above
 *   POST /auth/hub/disconnect  cut the tie (only with a password of the person's own)
 *
 * Lives under /auth/hub/* so an app's own /oauth/* (e.g. Passport) stays untouched. What the person
 * is told goes into the session as `status` (the Laravel convention) and `hub_status`
 * (`['tone' => 'ok'|'error', 'text' => …]`) for apps that colour their messages.
 */
class HubAuthController
{
    public function redirect(Request $request): SymfonyRedirect
    {
        $request->session()->put('hub-client.intent', 'login');

        // "Öffnen" in the hub (?return=/board?due=1): after the sign-in the person lands on that page, not on the app's home.
        // Only a path on this app, like `return` of /connect; the person comes back through the callback's `redirect()->intended()`.
        if (($return = self::localPath($request->query('return'))) !== null) {
            $request->session()->put('url.intended', $return);
        }

        return Socialite::driver('nothing-to-do')->setRequest($request)->redirect();
    }

    /** Signed in already (the route needs `auth`): the answer of the hub then connects instead of signing in. */
    public function connect(Request $request): SymfonyRedirect
    {
        $request->session()->put('hub-client.intent', 'connect');
        $request->session()->put('hub-client.return', self::localPath($request->query('return')));

        return Socialite::driver('nothing-to-do')->setRequest($request)->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        $intent = $request->session()->pull('hub-client.intent', 'login');
        $return = $request->session()->pull('hub-client.return');
        $login = (string) config('hub-client.auth_routes.login', '/login');
        $home = (string) config('hub-client.auth_routes.home', '/');
        $connecting = $intent === 'connect';
        // Where a message goes: back to where the person started.
        $back = $connecting && $request->user() ? ($return ?? $home) : $login;

        if ($request->has('error')) {
            return self::say(redirect($back), 'error', __($connecting ? 'hub-client::messages.cancelled_connect' : 'hub-client::messages.cancelled'));
        }

        try {
            // The driver instance is cached by Socialite; give it *this* request (state, code).
            $hubUser = Socialite::driver('nothing-to-do')->setRequest($request)->user();
        } catch (Throwable $e) {
            Log::warning('nothing-to-do hub sign-in failed: '.$e->getMessage());

            return self::say(redirect($back), 'error', __($connecting ? 'hub-client::messages.failed_connect' : 'hub-client::messages.failed'));
        }

        try {
            if ($connecting) {
                if (! $request->user()) {
                    return self::say(redirect($login), 'error', __('hub-client::messages.login_required'));
                }

                HubAccounts::connect($request->user(), $hubUser);

                return self::say(redirect($back), 'ok', __('hub-client::messages.connected'));
            }

            $user = HubAccounts::signIn($hubUser);
        } catch (AccountConflict $e) {
            return self::say(redirect($back), 'error', $e->getMessage());
        }

        Auth::login($user, remember: true);
        $request->session()->regenerate();
        // Remembered so the app can send the person through the hub's logout later (HubClient::logoutUrl()).
        $request->session()->put('hub-client.sso', true);
        $request->session()->put('hub-client.id_token', $hubUser->getRaw()['id_token'] ?? null);

        return redirect()->intended($home);
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $back = self::localPath($request->input('return')) ?? (string) config('hub-client.auth_routes.after_disconnect', '/');

        try {
            HubAccounts::disconnect($request->user());
        } catch (AccountConflict $e) {
            return self::say(redirect($back), 'error', $e->getMessage());
        }

        return self::say(redirect($back), 'ok', __('hub-client::messages.disconnected'));
    }

    private static function say(RedirectResponse $response, string $tone, string $text): RedirectResponse
    {
        return $response->with('status', $text)->with('hub_status', ['tone' => $tone, 'text' => $text]);
    }

    /** Only a path on this app: "/einstellungen", never "//evil.example" or "https://…". */
    private static function localPath(mixed $path): ?string
    {
        return is_string($path) && preg_match('~^/(?![/\\\\])[^\s]*\z~', $path) === 1 ? $path : null;
    }
}
