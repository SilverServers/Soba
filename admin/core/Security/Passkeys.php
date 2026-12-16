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
 */
final class Passkeys
{
    public const NAME_MAX = 100;

    /** How long a ceremony's challenge stands: the browser is told the same. */
    public const SECONDS = 300;

    private const SESSION_KEY = 'cms_passkey';

    /**
     * The account's passkeys, oldest first, without their keys.
     *
     * @return list<array{id: int, name: string, created_at: string, last_used_at: string|null}>
     */
    public static function of(int $userId): array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT id, name, created_at, last_used_at FROM user_passkeys WHERE user_id = :u ORDER BY id'
        );
        $stmt->execute([':u' => $userId]);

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
     * @param array<string, mixed> $user the account row
     * @return array<string, mixed>
     */
    public static function creationOptions(array $user): array
    {
        $id     = (int) $user['id'];
        $handle = self::handleOf($id) ?? random_bytes(32);
        $_SESSION[self::SESSION_KEY] = [
            'for'       => 'create',
            'user'      => $id,
            'handle'    => WebAuthn::b64u($handle),
            'challenge' => WebAuthn::b64u($challenge = random_bytes(32)),
            'until'     => time() + self::SECONDS,
        ];

        $stmt = Database::getInstance()->prepare('SELECT credential_id FROM user_passkeys WHERE user_id = :u ORDER BY id');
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
    public static function add(array $user, array $post, string $name): array
    {
        $ceremony = self::spend('create');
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
                'INSERT INTO user_passkeys (user_id, name, credential_hash, credential_id, user_handle, public_key, algorithm, sign_count, created_at)
                 VALUES (:u, :name, :hash, :cred, :handle, :pem, :alg, :count, UTC_TIMESTAMP())'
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
    public static function requestOptions(): array
    {
        $challenge = random_bytes(32);
        $_SESSION[self::SESSION_KEY] = [
            'for'       => 'get',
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
    public static function signIn(array $post): array
    {
        $refused = static fn (string $why, ?int $owner = null): array => ['user' => null, 'owner' => $owner, 'detail' => $why];

        $ceremony = self::spend('get');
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
            'SELECT id, user_id, name, user_handle, public_key, sign_count FROM user_passkeys WHERE credential_hash = :hash'
        );
        $stmt->execute([':hash' => hash('sha256', $rawId, true)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return $refused('not a passkey of this site');
        }
        $owner = (int) $row['user_id'];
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
            'UPDATE user_passkeys SET sign_count = :count, last_used_at = UTC_TIMESTAMP()
              WHERE id = :id AND (sign_count < :above OR :zero = 0)'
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
    public static function remove(int $userId, int $passkeyId): ?string
    {
        $pdo  = Database::getInstance();
        $stmt = $pdo->prepare('SELECT name FROM user_passkeys WHERE id = :id AND user_id = :u');
        $stmt->execute([':id' => $passkeyId, ':u' => $userId]);
        $name = $stmt->fetchColumn();
        if ($name === false) {
            return null;
        }
        $pdo->prepare('DELETE FROM user_passkeys WHERE id = :id AND user_id = :u')->execute([':id' => $passkeyId, ':u' => $userId]);

        return (string) $name;
    }

    /** The name a browser is suggested for a new passkey: the browser and system it is on, as the security log says it. */
    public static function suggestedName(): string
    {
        return mb_substr(SecurityLog::browser(SecurityLog::agent()), 0, self::NAME_MAX);
    }

    /** The account's own user handle, from a passkey it has; null before its first. */
    private static function handleOf(int $userId): ?string
    {
        $stmt = Database::getInstance()->prepare('SELECT user_handle FROM user_passkeys WHERE user_id = :u ORDER BY id LIMIT 1');
        $stmt->execute([':u' => $userId]);
        $handle = $stmt->fetchColumn();

        return $handle === false ? null : (string) $handle;
    }

    /**
     * This session's ceremony of the kind asked, taken out of the session
     * whatever happens next, so a challenge answers once.
     *
     * @return array<string, mixed>|null
     */
    private static function spend(string $for): ?array
    {
        $ceremony = $_SESSION[self::SESSION_KEY] ?? null;
        unset($_SESSION[self::SESSION_KEY]);
        if (!is_array($ceremony) || ($ceremony['for'] ?? '') !== $for || (int) ($ceremony['until'] ?? 0) < time()) {
            return null;
        }

        return $ceremony;
    }
}
