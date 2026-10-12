<?php

namespace NothingToDo\HubClient\Http\Controllers;

use Illuminate\Http\JsonResponse;

/** GET /.well-known/nothing-to-do.json, built from config('hub-client.manifest'). */
class ManifestController
{
    public function __invoke(): JsonResponse
    {
        return response()->json(self::manifest(), 200, [
            'Cache-Control' => 'public, max-age=300',
            'Access-Control-Allow-Origin' => '*',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string, mixed> */
    public static function manifest(): array
    {
        $manifest = (array) config('hub-client.manifest');

        $manifest['protocol'] ??= '0.1';
        $manifest['app']['start_url'] ??= rtrim(url('/'), '/').'/';

        // Level 3: the callback of the ready-made auth routes, unless set explicitly.
        if (filled(config('hub-client.client_id')) && ! isset($manifest['auth'])) {
            $redirect = (string) config('hub-client.redirect');
            $manifest['auth'] = [
                'redirect_uris' => [str_starts_with($redirect, 'http') ? $redirect : url($redirect)],
                'post_logout_redirect_uris' => [rtrim(url('/'), '/').'/'],
            ];
        }

        // An empty list is still a list, not an object.
        foreach (['widgets'] as $list) {
            if (isset($manifest[$list]) && $manifest[$list] === []) {
                unset($manifest[$list]);
            }
        }

        return $manifest;
    }
}
