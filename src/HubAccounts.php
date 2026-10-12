<?php

namespace NothingToDo\HubClient;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\User as SocialiteUser;

/**
 * Local user ⇄ hub account (docs/protocol/auth.md step 6):
 * found by hub_sub → else a *verified* hub email matches an existing account → link it
 * → else create a new account. The app's normal login keeps working (K2).
 */
class HubAccounts
{
    /** @var (callable(SocialiteUser): Model)|null */
    private static $creator = null;

    /** Let the app decide how a new account is created (default: name, email, random password). */
    public static function createUsing(?callable $creator): void
    {
        self::$creator = $creator;
    }

    public static function model(): Model
    {
        $class = config('hub-client.users.model');

        return new $class;
    }

    public static function column(): string
    {
        return (string) config('hub-client.users.sub_column', 'hub_sub');
    }

    public static function subOf(Authenticatable $user): ?string
    {
        $sub = $user instanceof Model ? $user->getAttribute(self::column()) : null;

        return $sub !== null ? (string) $sub : null;
    }

    public static function findBySub(string $sub): ?Model
    {
        return self::model()->newQuery()->where(self::column(), $sub)->first();
    }

    /** Level 2: the one user of this app. */
    public static function singleUser(): ?Model
    {
        $query = self::model()->newQuery();
        $id = config('hub-client.users.single_user_id');

        return $id ? $query->find($id) : $query->orderBy($query->getModel()->getKeyName())->first();
    }

    public static function resolve(SocialiteUser $hubUser): Model
    {
        $sub = (string) $hubUser->getId();

        if ($user = self::findBySub($sub)) {
            return $user;
        }

        $raw = method_exists($hubUser, 'getRaw') ? $hubUser->getRaw() : [];
        $email = $hubUser->getEmail();

        // Only a confirmed address may take over an existing account.
        if ($email && ($raw['email_verified'] ?? false) === true) {
            $existing = self::model()->newQuery()->whereRaw('LOWER(email) = ?', [Str::lower($email)])->first();

            if ($existing && $existing->getAttribute(self::column()) === null) {
                $existing->forceFill([self::column() => $sub])->save();

                return $existing;
            }
        }

        $user = self::$creator
            ? (self::$creator)($hubUser)
            : self::model()->forceFill([
                'name' => $hubUser->getName() ?: Str::before((string) $email, '@'),
                'email' => $email,
                'password' => Hash::make(Str::random(40)),
            ]);

        $user->forceFill([self::column() => $sub])->save();

        return $user;
    }
}
