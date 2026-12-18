<?php

namespace NothingToDo\HubClient\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The hub said a person signed out everywhere (back-channel logout) and the app ended their sessions.
 * Listen to it for what only the app knows about: revoking API tokens, closing websockets, ...
 */
class HubUserLoggedOut
{
    use Dispatchable;

    public function __construct(
        public readonly Model $user,
        public readonly string $sub,
    ) {}
}
