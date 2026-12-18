<?php

namespace NothingToDo\HubClient;

use Illuminate\Auth\Events\Login;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use NothingToDo\HubClient\Auth\NothingToDoProvider;
use NothingToDo\HubClient\Http\Controllers\BackChannelLogoutController;
use NothingToDo\HubClient\Http\Controllers\HubAuthController;
use NothingToDo\HubClient\Http\Controllers\ManifestController;
use NothingToDo\HubClient\Http\Middleware\EndLoggedOutSessions;
use NothingToDo\HubClient\Http\Middleware\VerifyHubRequest;
use NothingToDo\HubClient\Http\Middleware\VerifyHubSignature;

class HubClientServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/hub-client.php', 'hub-client');
        $this->app->singleton(HubClient::class);
        $this->app->singleton(HubTokenVerifier::class);
        $this->app->singleton(LogoutTokenVerifier::class);
    }

    public function boot(Router $router): void
    {
        $this->publishes([__DIR__.'/../config/hub-client.php' => config_path('hub-client.php')], 'hub-client-config');
        $this->publishesMigrations([__DIR__.'/../database/migrations' => database_path('migrations')], 'hub-client-migrations');

        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'hub-client');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'hub-client');
        $this->publishes([__DIR__.'/../resources/lang' => $this->app->langPath('vendor/hub-client')], 'hub-client-lang');
        $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/hub-client')], 'hub-client-views');

        $router->aliasMiddleware('hub', VerifyHubRequest::class);
        $router->aliasMiddleware('hub.signature', VerifyHubSignature::class);
        $router->aliasMiddleware('hub.session', EndLoggedOutSessions::class);

        if ($this->backChannelLogoutEnabled()) {
            // "Überall abmelden": every browser request checks whether the hub signed this person out.
            if (config('hub-client.logout.backchannel.push_middleware', true)) {
                // Through the HTTP kernel, not only the router: the kernel hands its own group list to the router whenever it
                // changes its priority list, which would drop a group entry made on the router alone.
                $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);

                if (method_exists($kernel, 'appendMiddlewareToGroup') && method_exists($kernel, 'addToMiddlewarePriorityAfter')) {
                    $kernel->appendMiddlewareToGroup('web', EndLoggedOutSessions::class);
                    // Laravel sorts middleware by a priority list in which `auth` comes right after the session: without this the
                    // person would pass `auth` once more and be signed out in the middle of that request. Right after the session it is.
                    $kernel->addToMiddlewarePriorityAfter(StartSession::class, EndLoggedOutSessions::class);
                } else {
                    $router->pushMiddlewareToGroup('web', EndLoggedOutSessions::class);
                }
            }

            // From when a session started, so the middleware can tell an old session from a new one.
            Event::listen(Login::class, function () {
                if (app()->bound('request') && request()->hasSession()) {
                    request()->session()->put(EndLoggedOutSessions::SESSION_KEY, time());
                }
            });
        }

        // Route::hubSink('/api/hub/sinks/agenda-entries', AgendaSink::class)
        Route::macro('hubSink', function (string $uri, string $controller) {
            $uri = rtrim($uri, '/');

            return Route::middleware('hub.signature')->group(function () use ($uri, $controller) {
                Route::put("{$uri}/{linkId}", [$controller, 'put']);
                Route::delete("{$uri}/{linkId}", [$controller, 'destroy']);
            });
        });

        $this->callAfterResolving(SocialiteFactory::class, function ($socialite) {
            $socialite->extend('nothing-to-do', fn () => $socialite->buildProvider(NothingToDoProvider::class, [
                'client_id' => config('hub-client.client_id'),
                'client_secret' => config('hub-client.client_secret'),
                'redirect' => config('hub-client.redirect'),
            ]));
        });

        $this->registerRoutes();
    }

    private function registerRoutes(): void
    {
        if (config('hub-client.manifest') !== null) {
            Route::get('/.well-known/nothing-to-do.json', ManifestController::class)->name('hub-client.manifest');
        }

        if (config('hub-client.auth_routes.enabled') && filled(config('hub-client.client_id'))) {
            Route::middleware(config('hub-client.auth_routes.middleware', ['web']))
                ->prefix(config('hub-client.auth_routes.prefix', 'auth/hub'))
                ->group(function () {
                    Route::get('redirect', [HubAuthController::class, 'redirect'])->name('hub-client.redirect');
                    Route::get('callback', [HubAuthController::class, 'callback'])->name('hub-client.callback');

                    // Only for a person who is signed in: connect or disconnect their hub account.
                    Route::middleware(config('hub-client.auth_routes.signed_in_middleware', ['auth']))->group(function () {
                        Route::get('connect', [HubAuthController::class, 'connect'])->name('hub-client.connect');
                        Route::post('disconnect', [HubAuthController::class, 'disconnect'])->name('hub-client.disconnect');
                    });
                });
        }

        // Server to server, so deliberately outside the `web` group: no session, no cookies, no CSRF token.
        if ($this->backChannelLogoutEnabled()) {
            Route::post((string) config('hub-client.logout.backchannel.path', 'auth/hub/backchannel-logout'), BackChannelLogoutController::class)
                ->middleware('throttle:120,1')
                ->name('hub-client.backchannel_logout');
        }
    }

    /** On with the sign-in routes (level 3) unless `logout.backchannel.enabled` says no. */
    private function backChannelLogoutEnabled(): bool
    {
        return config('hub-client.logout.backchannel.enabled', true)
            && config('hub-client.auth_routes.enabled')
            && filled(config('hub-client.client_id'));
    }
}
