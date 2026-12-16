<?php

namespace NothingToDo\HubClient;

use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use NothingToDo\HubClient\Auth\NothingToDoProvider;
use NothingToDo\HubClient\Http\Controllers\HubAuthController;
use NothingToDo\HubClient\Http\Controllers\ManifestController;
use NothingToDo\HubClient\Http\Middleware\VerifyHubRequest;
use NothingToDo\HubClient\Http\Middleware\VerifyHubSignature;

class HubClientServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/hub-client.php', 'hub-client');
        $this->app->singleton(HubClient::class);
        $this->app->singleton(HubTokenVerifier::class);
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
    }
}
