<?php

namespace NothingToDo\HubClient\Exceptions;

use RuntimeException;

/**
 * A hub login (or "connect") that must not go through, with the reason in words for the person.
 * Never a stack trace for the user: the controller turns `getMessage()` into a flash message.
 */
class AccountConflict extends RuntimeException
{
    /** The hub account's email belongs to a local account that may not be taken over. */
    public const EMAIL_TAKEN = 'email_taken';

    /** The hub account is already tied to another local account. */
    public const SUB_TAKEN = 'sub_taken';

    /** This local account is already tied to another hub account. */
    public const OTHER_SUB = 'other_sub';

    /** No account here and the app doesn't create them from a hub login. */
    public const NO_ACCOUNT = 'no_account';

    public const NOT_CONNECTED = 'not_connected';

    /** Disconnecting would lock the person out: no password of their own yet. */
    public const NEEDS_PASSWORD = 'needs_password';

    public function __construct(public readonly string $reason)
    {
        parent::__construct(__("hub-client::messages.{$reason}", ['app' => (string) config('app.name')]));
    }
}
