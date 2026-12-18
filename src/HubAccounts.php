<?php

namespace NothingToDo\HubClient;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use NothingToDo\HubClient\Events\HubUserLoggedOut;
use NothingToDo\HubClient\Exceptions\AccountConflict;
use Throwable;

/**
 * Local user ⇄ hub account (docs/family.md, docs/protocol/auth.md step 6).
 *
 * A hub login finds its local user by `hub_sub` – and by nothing else, with one opt-in
 * exception. The email address alone must never join two accounts: with open registration
 * anybody can register `victim@example.test` first and keep the password to an account the
 * victim's hub items later land in. So:
 *
 *  1. found by hub_sub → that user
 *  2. the hub's email matches a local account → refused ("Melde dich damit an und verbinde …"),
 *     unless the app set `accounts.link_by_email` AND the hub vouches for the address
 *     (email_verified) AND the local account's own address is verified too
 *  3. otherwise a new account (if the app lets hub logins create accounts)
 *
 * `createUsing()` is for apps that create accounts their own way; the package still marks such an account as
 * "password never chosen" ({@see markPasswordUnchosen()}), so it can't be disconnected before a password is set.
 *
 * A person who is already signed in connects their hub account with {@see connect()} – they prove
 * they own the local account, so no email is involved. {@see disconnect()} only works for a
 * person who has a password of their own, otherwise they would lock themselves out.
 */
class HubAccounts
{
    /** @var (callable(SocialiteUser): Model)|null */
    private static $creator = null;

    /** @var (callable(Authenticatable): bool)|null */
    private static $passwordCheck = null;

    /** Let the app decide how a new account is created (default: name, email, random password). */
    public static function createUsing(?callable $creator): void
    {
        self::$creator = $creator;
    }

    /**
     * Let the app decide whether someone can sign in without the hub. Default: the account has a
     * password and it isn't marked as never chosen by the person (`accounts.password_unset_column`).
     * An app whose hub-only accounts have `password = null` needs nothing; one that stores a random
     * password for them should create them with the marker column or answer here.
     */
    public static function hasPasswordUsing(?callable $check): void
    {
        self::$passwordCheck = $check;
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

    public static function isConnected(Authenticatable $user): bool
    {
        return self::subOf($user) !== null;
    }

    public static function findBySub(string $sub): ?Model
    {
        return self::model()->newQuery()->where(self::column(), $sub)->first();
    }

    public static function logoutColumn(): string
    {
        return (string) config('hub-client.logout.backchannel.column', 'hub_logged_out_at');
    }

    /** When the hub last told the app this person signed out everywhere (null: never). */
    public static function loggedOutAt(Authenticatable $user): ?Carbon
    {
        $at = $user instanceof Model ? $user->getAttribute(self::logoutColumn()) : null;

        return $at === null || $at === '' ? null : Carbon::parse($at);
    }

    /**
     * Back-channel logout: end every session of the person with this hub id, whatever the session driver is.
     *
     * - stores the moment in `hub_logged_out_at`; the `hub.session` middleware ends each session that started
     *   at or before it, on its next request
     * - turns the remember token, so "remember me" cookies stop working
     * - with the `database` session driver the person's session rows are deleted right away
     *
     * `$signedOutAt` is when the person signed out at the hub (the token's `signed_out_at`; default: now). A delivery that
     * comes late – a retry – therefore never ends a session the person started after signing out. The mark only moves forward.
     *
     * Idempotent: doing it twice changes nothing. Returns false when no local account has
     * this id – the caller answers the same either way, so nobody can ask whether somebody has an account.
     */
    public static function endSessions(string $sub, ?CarbonInterface $signedOutAt = null): bool
    {
        $user = self::findBySub($sub);

        if (! $user) {
            return false;
        }

        $at = $signedOutAt ?? now();
        $before = self::loggedOutAt($user);
        $user->forceFill([self::logoutColumn() => $before && $before->greaterThan($at) ? $before : $at]);

        if ($user instanceof Authenticatable && Schema::hasColumn($user->getTable(), $user->getRememberTokenName())) {
            $user->setRememberToken(Str::random(60));
        }

        $user->saveQuietly();

        if (config('session.driver') === 'database') {
            try {
                DB::connection(config('session.connection'))
                    ->table((string) config('session.table', 'sessions'))
                    ->where('user_id', $user->getKey())
                    ->delete();
            } catch (Throwable $e) {
                // The mark above already ends them on their next request.
            }
        }

        HubUserLoggedOut::dispatch($user, $sub);

        return true;
    }

    /** Level 2: the one user of this app. */
    public static function singleUser(): ?Model
    {
        $query = self::model()->newQuery();
        $id = config('hub-client.users.single_user_id');

        return $id ? $query->find($id) : $query->orderBy($query->getModel()->getKeyName())->first();
    }

    /**
     * "Mit nothing-to-do hub anmelden": the local user for this hub login.
     *
     * @throws AccountConflict when the login must not be matched to an account (see class doc)
     */
    public static function signIn(SocialiteUser $hubUser): Model
    {
        $sub = (string) $hubUser->getId();

        if ($user = self::findBySub($sub)) {
            return $user;
        }

        $email = $hubUser->getEmail();
        $existing = $email ? self::findByEmail($email) : null;

        if ($existing) {
            if (! self::mayLinkByEmail($existing, $hubUser)) {
                throw new AccountConflict(AccountConflict::EMAIL_TAKEN);
            }

            $existing->forceFill([self::column() => $sub])->save();
            Facades\Hub::forgetFamilyApps($sub);

            return $existing;
        }

        if (! config('hub-client.accounts.create', true)) {
            throw new AccountConflict(AccountConflict::NO_ACCOUNT);
        }

        $user = self::$creator ? (self::$creator)($hubUser) : self::newUser($hubUser);
        if (self::$creator) {
            self::markPasswordUnchosen($user);
        }
        $user->forceFill([self::column() => $sub])->save();
        Facades\Hub::forgetFamilyApps($sub);

        return $user;
    }

    /** Before 0.2 this linked by verified email; it is the same entry point with the safe rules now. */
    public static function resolve(SocialiteUser $hubUser): Model
    {
        return self::signIn($hubUser);
    }

    /**
     * A signed-in person connects their hub account to the account they are using.
     *
     * @throws AccountConflict
     */
    public static function connect(Authenticatable $user, SocialiteUser $hubUser): void
    {
        $sub = (string) $hubUser->getId();
        $owner = self::findBySub($sub);

        if ($owner && ! $owner->is($user)) {
            throw new AccountConflict(AccountConflict::SUB_TAKEN);
        }

        $current = self::subOf($user);
        if ($current !== null && $current !== $sub) {
            throw new AccountConflict(AccountConflict::OTHER_SUB);
        }

        $user->forceFill([self::column() => $sub])->save();
        Facades\Hub::forgetFamilyApps($sub);
    }

    /**
     * Cut the tie to the hub account. The person keeps their account and signs in with their own
     * password from now on – which is why a person without one can't do it yet.
     *
     * @throws AccountConflict
     */
    public static function disconnect(Authenticatable $user): void
    {
        if (self::subOf($user) === null) {
            throw new AccountConflict(AccountConflict::NOT_CONNECTED);
        }

        if (! self::hasLocalPassword($user)) {
            throw new AccountConflict(AccountConflict::NEEDS_PASSWORD);
        }

        $sub = self::subOf($user);
        $user->forceFill([self::column() => null])->save();
        Facades\Hub::forgetFamilyApps($sub);
    }

    /** Can this person sign in without the hub? */
    public static function hasLocalPassword(Authenticatable $user): bool
    {
        if (self::$passwordCheck) {
            return (bool) (self::$passwordCheck)($user);
        }

        if (! filled($user->getAuthPassword())) {
            return false;
        }

        $marker = (string) config('hub-client.accounts.password_unset_column', 'hub_password_unset');

        return ! ($user instanceof Model && $marker !== '' && (bool) $user->getAttribute($marker));
    }

    /** Call when the person chose a password themselves (set-password form, password reset). */
    public static function markPasswordSet(Authenticatable $user): void
    {
        $marker = (string) config('hub-client.accounts.password_unset_column', 'hub_password_unset');

        if ($user instanceof Model && $marker !== '' && $user->getAttribute($marker)) {
            $user->forceFill([$marker => false])->save();
        }
    }

    private static function findByEmail(string $email): ?Model
    {
        return self::model()->newQuery()->whereRaw('LOWER(email) = ?', [Str::lower($email)])->first();
    }

    /** Opt-in, both sides verified, and the local account isn't tied to a hub account yet. */
    private static function mayLinkByEmail(Model $existing, SocialiteUser $hubUser): bool
    {
        if (! config('hub-client.accounts.link_by_email', false)) {
            return false;
        }

        $raw = method_exists($hubUser, 'getRaw') ? $hubUser->getRaw() : [];
        $verifiedColumn = (string) config('hub-client.accounts.verified_at_column', 'email_verified_at');

        return ($raw['email_verified'] ?? false) === true
            && $existing->getAttribute(self::column()) === null
            && $verifiedColumn !== ''
            && $existing->getAttribute($verifiedColumn) !== null;
    }

    /**
     * An account a hub login created has no password its person chose, whatever the app's creator stored in the
     * password column. Without the marker a hub-only person could "disconnect" and lock themselves out.
     */
    private static function markPasswordUnchosen(Model $user): void
    {
        $marker = (string) config('hub-client.accounts.password_unset_column', 'hub_password_unset');

        if ($marker !== '' && Schema::hasColumn($user->getTable(), $marker) && ! $user->getAttribute($marker)) {
            $user->forceFill([$marker => true]);
        }
    }

    /** Default for a new account: name and email from the hub, a password nobody knows. */
    private static function newUser(SocialiteUser $hubUser): Model
    {
        $raw = method_exists($hubUser, 'getRaw') ? $hubUser->getRaw() : [];
        $email = $hubUser->getEmail();
        $user = self::model();
        $table = $user->getTable();

        $attributes = [
            'name' => $hubUser->getName() ?: Str::before((string) $email, '@'),
            'email' => $email,
            $user->getAuthPasswordName() => Hash::make(Str::random(40)),
        ];

        // The hub vouches for the address, so the app doesn't need to ask again.
        $verifiedColumn = (string) config('hub-client.accounts.verified_at_column', 'email_verified_at');
        if (($raw['email_verified'] ?? false) === true && $verifiedColumn !== '' && Schema::hasColumn($table, $verifiedColumn)) {
            $attributes[$verifiedColumn] = now();
        }

        // Nobody chose that password: remember it, so "disconnect" asks for a real one first.
        $marker = (string) config('hub-client.accounts.password_unset_column', 'hub_password_unset');
        if ($marker !== '' && Schema::hasColumn($table, $marker)) {
            $attributes[$marker] = true;
        }

        return $user->forceFill($attributes);
    }
}
