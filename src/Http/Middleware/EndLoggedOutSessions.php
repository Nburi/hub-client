<?php

namespace NothingToDo\HubClient\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use NothingToDo\HubClient\HubAccounts;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends the sessions the hub signed out (back-channel logout, HubAccounts::endSessions()). Alias: `hub.session`;
 * the service provider adds it to the `web` group, so every browser request is checked.
 *
 * A session started at or before the moment stored in `hub_logged_out_at` ends here: the person is signed out
 * and the request goes on as a guest, so the app's own `auth` middleware sends them to the sign-in. A session
 * started later (the person signed in again) is left alone. The start of a session is stamped by the
 * service provider's Login listener; a session from before the update has no stamp and counts as old.
 *
 * Costs nothing for guests and for people who never signed out everywhere: the mark is a column of the user
 * the guard has loaded anyway.
 */
class EndLoggedOutSessions
{
    public const SESSION_KEY = 'hub-client.session_started_at';

    public function handle(Request $request, Closure $next): Response
    {
        $guard = config('hub-client.logout.backchannel.guard');
        $user = $guard ? Auth::guard($guard)->user() : $request->user();

        if ($user !== null && $request->hasSession()) {
            $mark = HubAccounts::loggedOutAt($user);

            if ($mark !== null && (int) $request->session()->get(self::SESSION_KEY, 0) <= $mark->getTimestamp()) {
                Auth::guard($guard)->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
        }

        return $next($request);
    }
}
