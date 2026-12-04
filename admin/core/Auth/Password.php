<?php

declare(strict_types=1);

namespace Cms\Auth;

/**
 * Every password the CMS keeps: an account's, a member's and a page's.
 *
 * bcrypt reads only a password's first 72 bytes, so two passphrases that
 * share them would open the same account. A password is therefore hashed as
 * the base64 of its HMAC-SHA384, 64 characters that stand for every byte of it
 * and hold no NUL, and that is what bcrypt hashes. The key is fixed: it keeps
 * this digest apart from any other use of SHA-384, and a hash stays good when
 * a site moves. Each hash starts with PREFIX, which tells it from a plain
 * bcrypt hash.
 *
 * A plain bcrypt hash, as the CMS made every one before, still opens:
 * `verify()` checks it as it was made, and `needsRehash()` says so, the moment
 * the password is in hand at a sign-in, so the caller stores `hash()` in its
 * place.
 */
final class Password
{
    /** What every hash this class makes starts with. */
    public const PREFIX = '$cms';

    /** The HMAC's fixed key. */
    private const KEY = 'cms-sha384';

    public static function hash(string $password): string
    {
        return self::PREFIX . password_hash(self::digest($password), PASSWORD_BCRYPT);
    }

    /**
     * Whether the password opens the hash. Anything that is not a hash, such
     * as an account's first-sign-in mark or an empty column, opens for nothing.
     */
    public static function verify(string $password, string $hash): bool
    {
        if (str_starts_with($hash, self::PREFIX)) {
            return password_verify(self::digest($password), substr($hash, strlen(self::PREFIX)));
        }

        return password_verify($password, $hash);
    }

    /**
     * Whether a hash the password has just opened should be stored again as
     * `hash()` makes one now: a plain one from before, or one at an older cost.
     */
    public static function needsRehash(string $hash): bool
    {
        return !str_starts_with($hash, self::PREFIX)
            || password_needs_rehash(substr($hash, strlen(self::PREFIX)), PASSWORD_BCRYPT);
    }

    /** Whether a value brought in from elsewhere is a hash `verify()` can open. */
    public static function isHash(string $hash): bool
    {
        $inner = str_starts_with($hash, self::PREFIX) ? substr($hash, strlen(self::PREFIX)) : $hash;

        return password_get_info($inner)['algo'] !== null;
    }

    /**
     * A hash at today's cost that no password opens, checked in place of a
     * real one so an address with no password takes as long to refuse.
     */
    public static function decoy(): string
    {
        return self::PREFIX . '$2y$' . sprintf('%02d', PASSWORD_BCRYPT_DEFAULT_COST) . '$' . str_repeat('.', 53);
    }

    private static function digest(string $password): string
    {
        return base64_encode(hash_hmac('sha384', $password, self::KEY, true));
    }
}
