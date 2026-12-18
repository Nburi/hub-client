<?php

namespace NothingToDo\HubClient\Http\Controllers;

use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use NothingToDo\HubClient\Exceptions\InvalidLogoutToken;
use NothingToDo\HubClient\HubAccounts;
use NothingToDo\HubClient\LogoutTokenVerifier;
use Throwable;

/**
 * POST /auth/hub/backchannel-logout – OpenID Connect Back-Channel Logout 1.0, the app's side.
 *
 * The hub calls this server to server (form field `logout_token`) when a person signed out everywhere. No
 * cookies, no session, no CSRF token: the signed token is the proof. The answer is 200 whether or not the
 * person has an account here (nobody can ask who is registered), 400 for a token that is not the hub's, 500 when
 * the app could not end the sessions (the hub tries again and shows the person where it did not work).
 */
class BackChannelLogoutController
{
    public function __invoke(Request $request, LogoutTokenVerifier $verifier): Response|JsonResponse
    {
        $token = $request->input('logout_token');

        if (! is_string($token) || $token === '' || strlen($token) > 8192) {
            return self::fail(400, 'invalid_request', 'logout_token is missing.');
        }

        try {
            $claims = $verifier->verify($token);
        } catch (InvalidLogoutToken $e) {
            Log::info('nothing-to-do hub back-channel logout refused: '.$e->getMessage());

            return self::fail(400, 'invalid_request', 'The logout token is not valid.');
        }

        $sub = $claims['sub'] ?? null;

        if (! is_string($sub) || $sub === '') {
            // Valid for another kind of app: a token for one browser session (`sid`) only. Sessions here are
            // ended per person, so there is nothing safe to do with it – say so instead of pretending.
            return self::fail(400, 'invalid_request', 'This app ends sessions by sub, the token has none.');
        }

        try {
            HubAccounts::endSessions($sub, self::signedOutAt($claims));
        } catch (Throwable $e) {
            Log::error('nothing-to-do hub back-channel logout could not end the sessions (migration "hub_logged_out_at" run?): '.$e->getMessage());

            return self::fail(500, 'server_error', 'The sessions could not be ended.');
        }

        return response('', 200, self::headers());
    }

    /**
     * The hub's `signed_out_at` (NumericDate, an extra claim of the nothing-to-do hub): when the person signed out, which can be
     * long before this call when it is a retry. Missing, not a number or in the future: now.
     */
    private static function signedOutAt(array $claims): ?CarbonInterface
    {
        $at = $claims['signed_out_at'] ?? null;

        return is_numeric($at) && $at > 0 && $at <= time() + 30 ? Carbon::createFromTimestamp((int) $at) : null;
    }

    private static function fail(int $status, string $error, string $description): JsonResponse
    {
        return response()->json(['error' => $error, 'error_description' => $description], $status, self::headers());
    }

    /** @return array<string, string> */
    private static function headers(): array
    {
        return ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'];
    }
}
