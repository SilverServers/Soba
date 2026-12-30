<?php

declare(strict_types=1);

namespace Cms\Security;

use Cms\Database\Database;
use PDO;

/**
 * AN ACCOUNT'S PASSKEYS (migration 175) — one for each device it likes,
 * each with a name its owner gave it. A passkey signs in alone: no password,
 * no second step and no question, because it is two steps in one (the device,
 * and the fingerprint, face, screen lock or PIN that unlocks it) and cannot be
 * guessed. `WebAuthn` checks what a device sends; this keeps what it made and
 * holds each ceremony's challenge in the session, good once, for five minutes.
 *
 * What is kept is a public key: a copy of this table signs no one in. The
 * credential's id is kept with its SHA-256, which is what is looked up and
 * kept unique (an id may be up to 1,023 bytes, longer than an index takes).
 * The user handle is the account's own random 32 bytes, the same for each of
 * its passkeys, so a device holding two accounts' passkeys keeps them apart
 * without naming either account to it.
 *
 * Losing a device loses its passkey and nothing else: the password and every
 * other way in stay as they were.
 *
 * ── WHOSE ───────────────────────────────────────────────────────────────────
 * An account here is a user's of the admin, or, asked for with `MEMBERS`, a
 * member's of the site (migration 191), kept in a table of its own and never
 * mixed: a passkey of one is not a passkey of the other, and a challenge made
 * for one answers only there.
 */
final class Passkeys
{
    /** Whose a passkey is: someone's who signs in to the admin, or a member's of the site. */
    public const USERS   = 'users';
    public const MEMBERS = 'members';

    /** @var array<string, array{0: string, 1: string}> whose => [the table theirs are kept in, its column for the account] */
    private const KEPT = [
        self::USERS   => ['user_passkeys', 'user_id'],
        self::MEMBERS => ['member_passkeys', 'member_id'],
    ];

    public const NAME_MAX = 100;

    /** How long a ceremony's challenge stands: the browser is told the same. */
    public const SECONDS = 300;

    private const SESSION_KEY = 'cms_passkey';

    /** @var array<string, string> `?done=` => what the screen says after one is added or removed */
    public const DONE = [
        'passkey-on'      => 'The passkey is added. Sign in with it from the sign-in page.',
        'passkey-off'     => 'The passkey is removed. Your other browsers have been signed out.',
        'passkey-removed' => 'The passkey is removed, and this account has been signed out everywhere.',
    ];

    /** @var array<string, string> what passkeys.js says on the admin's own pages, by what it is for */
    public const SAID = [
        'expired' => 'This page had expired. Please reload it and try again.',
        'held'    => 'This device already has a passkey for your account.',
        'address' => 'This browser will not use a passkey at this address.',
        'cannot'  => 'This device cannot make a passkey this site takes.',
        'none'    => 'This device has no passkey this site takes.',
        'unmade'  => 'The passkey was not made. Try again.',
        'silent'  => 'The passkey did not answer. Try again.',
    ];

    /** How many of the admin's users have at least one. */
    public static function accounts(): int
    {
        return (int) Database::getInstance()->query('SELECT COUNT(DISTINCT user_id) FROM user_passkeys')->fetchColumn();
    }

    /**
     * The account's passkeys, oldest first, without their keys.
     *
     * @return list<array{id: int, name: string, created_at: string, last_used_at: string|null}>
     */
    public static function of(int $accountId, string $whose = self::USERS): array
    {
        [$table, $account] = self::KEPT[$whose];
        $stmt = Database::getInstance()->prepare(
            "SELECT id, name, created_at, last_used_at FROM {$table} WHERE {$account} = :u ORDER BY id"
        );
        $stmt->execute([':u' => $accountId]);

        return array_map(static fn (array $row): array => [
            'id'           => (int) $row['id'],
            'name'         => (string) $row['name'],
            'created_at'   => (string) $row['created_at'],
            'last_used_at' => $row['last_used_at'] !== null ? (string) $row['last_used_at'] : null,
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * What `navigator.credentials.create()` is given to add a passkey to the
     * signed-in account, its challenge kept in this session.
     *
     * @param array<string, mixed> $user the account: its id, `username`, what it signs in as, and `display_name`
     * @return array<string, mixed>
     */
    public static function creationOptions(array $user, string $whose = self::USERS): array
    {
        [$table, $account] = self::KEPT[$whose];
        $id     = (int) $user['id'];
        $handle = self::handleOf($id, $whose) ?? random_bytes(32);
        $_SESSION[self::SESSION_KEY] = [
            'for'       => 'create',
            'whose'     => $whose,
            'user'      => $id,
            'handle'    => WebAuthn::b64u($handle),
            'challenge' => WebAuthn::b64u($challenge = random_bytes(32)),
            'until'     => time() + self::SECONDS,
        ];

        $stmt = Database::getInstance()->prepare("SELECT credential_id FROM {$table} WHERE {$account} = :u ORDER BY id");
        $stmt->execute([':u' => $id]);

        $name = (string) $user['username'];
        $shown = trim((string) ($user['display_name'] ?? ''));

        return [
            'challenge'              => WebAuthn::b64u($challenge),
            'rp'                     => ['id' => WebAuthn::rpId(), 'name' => (string) \Cms\SEO\Head::globalTokens()['site_name']],
            'user'                   => ['id' => WebAuthn::b64u($handle), 'name' => $name, 'displayName' => $shown !== '' ? $shown : $name],
            'pubKeyCredParams'       => array_map(static fn (int $alg): array => ['type' => 'public-key', 'alg' => $alg], WebAuthn::ALGORITHMS),
            'timeout'                => self::SECONDS * 1000,
            'attestation'            => 'none',
            // A passkey: kept on the device, found without a name typed, and
            // unlocked by its owner, not just touched.
            'authenticatorSelection' => ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required'],
            // One for each device: a device that already holds one for this
            // account says so rather than making a second.
            'excludeCredentials'     => array_map(static fn (string $cred): array => ['type' => 'public-key', 'id' => WebAuthn::b64u($cred)],
                $stmt->fetchAll(PDO::FETCH_COLUMN)),
        ];
    }

    /**
     * Keep the passkey a device has just made for the signed-in account, under
     * the name its owner gave it.
     *
     * @param array<string, mixed> $user the account row
     * @param array<string, mixed> $post the browser's answer: id, client_data, attestation
     * @return array{0: int|null, 1: string} the new passkey's id or null, and the log's detail
     */
    public static function add(array $user, array $post, string $name, string $whose = self::USERS): array
    {
        [$table, $account] = self::KEPT[$whose];
        $ceremony = self::spend('create', $whose);
        $name     = trim($name);
        if ($ceremony === null || (int) $ceremony['user'] !== (int) $user['id']) {
            return [null, 'old or wrong challenge'];
        }
        if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
            return [null, 'no name'];
        }

        $rawId      = WebAuthn::fromB64u((string) ($post['id'] ?? ''));
        $clientData = WebAuthn::fromB64u((string) ($post['client_data'] ?? ''));
        $object     = WebAuthn::fromB64u((string) ($post['attestation'] ?? ''));
        $challenge  = WebAuthn::fromB64u((string) $ceremony['challenge']);
        $handle     = WebAuthn::fromB64u((string) $ceremony['handle']);
        if ($rawId === null || $clientData === null || $object === null || $challenge === null || $handle === null) {
            return [null, 'unreadable'];
        }

        try {
            $made = WebAuthn::verifyCreation($clientData, $object, $challenge);
        } catch (PasskeyRefused $e) {
            return [null, $e->getMessage()];
        }
        // The id the browser gave is the one the device signed into its data.
        if (!hash_equals($made['id'], $rawId)) {
            return [null, 'unreadable'];
        }

        try {
            Database::getInstance()->prepare(
                "INSERT INTO {$table} ({$account}, name, credential_hash, credential_id, user_handle, public_key, algorithm, sign_count, created_at)
                 VALUES (:u, :name, :hash, :cred, :handle, :pem, :alg, :count, UTC_TIMESTAMP())"
            )->execute([
                ':u'      => (int) $user['id'],
                ':name'   => $name,
                ':hash'   => hash('sha256', $made['id'], true),
                ':cred'   => $made['id'],
                ':handle' => $handle,
                ':pem'    => $made['pem'],
                ':alg'    => $made['alg'],
                ':count'  => $made['count'],
            ]);
        } catch (\PDOException $e) {
            // The one key here that can be taken already: the credential's.
            if ((string) $e->getCode() === '23000') {
                return [null, 'already kept'];
            }
            throw $e;
        }

        return [(int) Database::getInstance()->lastInsertId(), 'added “' . $name . '”'];
    }

    /**
     * What `navigator.credentials.get()` is given on the sign-in page. No
     * account is named: the device offers the passkeys it holds for this site.
     *
     * @return array<string, mixed>
     */
    public static function requestOptions(string $whose = self::USERS): array
    {
        $challenge = random_bytes(32);
        $_SESSION[self::SESSION_KEY] = [
            'for'       => 'get',
            'whose'     => $whose,
            'challenge' => WebAuthn::b64u($challenge),
            'until'     => time() + self::SECONDS,
        ];

        return [
            'challenge'        => WebAuthn::b64u($challenge),
            'rpId'             => WebAuthn::rpId(),
            'timeout'          => self::SECONDS * 1000,
            'userVerification' => 'required',
            'allowCredentials' => [],
        ];
    }

    /**
     * The account a sign-in's answer proves, or why it proves none: `user` is
     * the account signed in, or null; `owner` the account whose passkey it
     * named, where one did, so a refusal is logged against it; `detail` the
     * passkey's name, or what was wrong.
     *
     * @param array<string, mixed> $post id, client_data, authenticator_data, signature, user_handle
     * @return array{user: int|null, owner: int|null, detail: string}
     */
    public static function signIn(array $post, string $whose = self::USERS): array
    {
        [$table, $account] = self::KEPT[$whose];
        $refused = static fn (string $why, ?int $owner = null): array => ['user' => null, 'owner' => $owner, 'detail' => $why];

        $ceremony = self::spend('get', $whose);
        if ($ceremony === null) {
            return $refused('old or wrong challenge');
        }

        $rawId      = WebAuthn::fromB64u((string) ($post['id'] ?? ''));
        $clientData = WebAuthn::fromB64u((string) ($post['client_data'] ?? ''));
        $authData   = WebAuthn::fromB64u((string) ($post['authenticator_data'] ?? ''));
        $signature  = WebAuthn::fromB64u((string) ($post['signature'] ?? ''));
        $challenge  = WebAuthn::fromB64u((string) $ceremony['challenge']);
        if ($rawId === null || $clientData === null || $authData === null || $signature === null || $challenge === null) {
            return $refused('unreadable');
        }

        $stmt = Database::getInstance()->prepare(
            "SELECT id, {$account} AS account, name, user_handle, public_key, sign_count FROM {$table} WHERE credential_hash = :hash"
        );
        $stmt->execute([':hash' => hash('sha256', $rawId, true)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return $refused('not a passkey of this site');
        }
        $owner = (int) $row['account'];
        $named = ' (“' . $row['name'] . '”)';
        // The device names the account it made the passkey for; it must be
        // the account that keeps it.
        $said = (string) ($post['user_handle'] ?? '');
        if ($said !== '' && WebAuthn::fromB64u($said) !== (string) $row['user_handle']) {
            return $refused('another account’s passkey' . $named, $owner);
        }

        try {
            $count = WebAuthn::verifyAssertion($clientData, $authData, $signature, $challenge,
                (string) $row['public_key'], (int) $row['sign_count']);
        } catch (PasskeyRefused $e) {
            return $refused($e->getMessage() . $named, $owner);
        }

        // Kept only if it still goes up from what was read: two sign-ins
        // racing with one counter cannot both pass.
        $update = Database::getInstance()->prepare(
            "UPDATE {$table} SET sign_count = :count, last_used_at = UTC_TIMESTAMP()
              WHERE id = :id AND (sign_count < :above OR :zero = 0)"
        );
        $update->execute([':count' => $count, ':id' => (int) $row['id'], ':above' => $count, ':zero' => $count]);
        if ($count !== 0 && $update->rowCount() !== 1) {
            return $refused('counter went back' . $named, $owner);
        }

        return ['user' => $owner, 'owner' => $owner, 'detail' => '“' . $row['name'] . '”'];
    }

    /**
     * Remove one of an account's passkeys. Its name, or null when the account
     * has no such passkey.
     */
    public static function remove(int $accountId, int $passkeyId, string $whose = self::USERS): ?string
    {
        [$table, $account] = self::KEPT[$whose];
        $pdo  = Database::getInstance();
        $stmt = $pdo->prepare("SELECT name FROM {$table} WHERE id = :id AND {$account} = :u");
        $stmt->execute([':id' => $passkeyId, ':u' => $accountId]);
        $name = $stmt->fetchColumn();
        if ($name === false) {
            return null;
        }
        $pdo->prepare("DELETE FROM {$table} WHERE id = :id AND {$account} = :u")->execute([':id' => $passkeyId, ':u' => $accountId]);

        return (string) $name;
    }

    /** The name a browser is suggested for a new passkey: the browser and system it is on, as the security log says it. */
    public static function suggestedName(): string
    {
        return mb_substr(SecurityLog::browser(SecurityLog::agent()), 0, self::NAME_MAX);
    }

    /** The account's own user handle, from a passkey it has; null before its first. */
    private static function handleOf(int $accountId, string $whose): ?string
    {
        [$table, $account] = self::KEPT[$whose];
        $stmt = Database::getInstance()->prepare("SELECT user_handle FROM {$table} WHERE {$account} = :u ORDER BY id LIMIT 1");
        $stmt->execute([':u' => $accountId]);
        $handle = $stmt->fetchColumn();

        return $handle === false ? null : (string) $handle;
    }

    /**
     * This session's ceremony of the kind asked, for whom it was asked, taken
     * out of the session whatever happens next, so a challenge answers once.
     *
     * @return array<string, mixed>|null
     */
    private static function spend(string $for, string $whose): ?array
    {
        $ceremony = $_SESSION[self::SESSION_KEY] ?? null;
        unset($_SESSION[self::SESSION_KEY]);
        if (!is_array($ceremony) || ($ceremony['for'] ?? '') !== $for || ($ceremony['whose'] ?? '') !== $whose
            || (int) ($ceremony['until'] ?? 0) < time()) {
            return null;
        }

        return $ceremony;
    }
}
