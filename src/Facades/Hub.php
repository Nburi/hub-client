<?php

namespace NothingToDo\HubClient\Facades;

use Illuminate\Support\Facades\Facade;
use NothingToDo\HubClient\HubClient;

/**
 * @method static array|null emit(string $resource, string|int $id, array $data, ?int $revision = null, ?\Illuminate\Contracts\Auth\Authenticatable $user = null)
 * @method static array|null deleted(string $resource, string|int $id, ?int $revision = null, ?\Illuminate\Contracts\Auth\Authenticatable $user = null)
 * @method static string url(string $path = '')
 * @method static bool configured()
 * @method static bool reportsFor(?\Illuminate\Contracts\Auth\Authenticatable $user)
 *
 * @see HubClient
 */
class Hub extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return HubClient::class;
    }
}
