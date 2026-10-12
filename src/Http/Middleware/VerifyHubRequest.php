<?php

namespace NothingToDo\HubClient\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use NothingToDo\HubClient\HubAccounts;
use NothingToDo\HubClient\HubTokenVerifier;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use UnexpectedValueException;

/**
 * Protects widget and action endpoints: `Route::middleware('hub')`.
 *
 * - Level 3: a JWT from the hub → checked against the hub's keys, user found via `sub`
 * - Level 2: the API token from the .env → the one user of this app
 *
 * Afterwards `auth()->user()` is that user, so the endpoint checks permissions like any
 * other request does. The app stays in charge of what the user may do.
 */
class VerifyHubRequest
{
    public function __construct(private readonly HubTokenVerifier $verifier) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();

        if ($token === '') {
            return $this->deny(401, 'Kein Zugangstoken vom Hub.');
        }

        if (substr_count($token, '.') === 2) {
            try {
                $claims = $this->verifier->verify($token);
            } catch (UnexpectedValueException $e) {
                return $this->deny(401, 'Der Zugangstoken vom Hub ist ungültig.', $e->getMessage());
            } catch (RuntimeException $e) {
                Log::warning('nothing-to-do hub: '.$e->getMessage());

                return $this->deny(503, 'Der Hub ist gerade nicht erreichbar.');
            }

            $user = HubAccounts::findBySub((string) ($claims['sub'] ?? ''));
            if (! $user) {
                return $this->deny(403, 'Dieses Hub-Konto ist hier noch nicht verknüpft. Melde dich einmal mit nothing-to-do an.');
            }
        } else {
            $expected = (string) config('hub-client.api_token');
            if ($expected === '' || ! hash_equals($expected, $token)) {
                return $this->deny(401, 'Der API-Token stimmt nicht.');
            }

            $user = HubAccounts::singleUser();
            if (! $user) {
                return $this->deny(403, 'Es gibt hier noch kein Konto.');
            }
        }

        Auth::setUser($user);
        $request->setUserResolver(fn () => $user);

        if ($id = $request->header('X-Hub-Request-Id')) {
            Log::withContext(['hub_request_id' => $id]);
        }

        return $next($request);
    }

    private function deny(int $status, string $message, ?string $detail = null): Response
    {
        if ($detail) {
            Log::info("nothing-to-do hub request refused: {$detail}");
        }

        return response()->json(['message' => $message], $status);
    }
}
