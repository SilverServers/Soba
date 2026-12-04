<?php

declare(strict_types=1);

namespace Cms\Members;

use Cms\Database\Database;
use Cms\Security\AccountLock;
use Cms\Security\ClientIp;
use Cms\Security\Throttle;
use PDO;

/**
 * A MEMBER SIGNING IN WITH A PASSWORD, and the limits that make guessing it
 * worth nothing: the staff sign-in's, with their numbers (Security → Login
 * protection), counted in members' own rows (`member_sign_ins`,
 * `member_lockouts`, migration 152) so a visitor guessing here never shuts
 * staff out of the admin from the same address, and the other way round.
 *
 * ── AN ADDRESS ──────────────────────────────────────────────────────────────
 * As `Security\Throttle`: an address that fails `attempts` times inside
 * `Throttle::WINDOW_HOURS`, since its last sign-in or lock, is shut out for
 * `minutes`, or for `escalate_hours` once it has been shut out
 * `escalate_after` times in a day. While it is shut out no password is read.
 *
 * ── AN ACCOUNT ──────────────────────────────────────────────────────────────
 * As `Security\AccountLock`: an email that fails its own `attempts` times,
 * from any address, is locked for its `minutes` from every address that has
 * never signed in as it. An email with no member is locked the same way, so
 * the lock never says which are members'. A member whose account is locked is
 * emailed a link to choose a new password, which lifts the lock
 * (`Links::sendReset()`), and staff can lift it from the member's page.
 *
 * ── THE SAME ANSWER, AND THE SAME TIME ──────────────────────────────────────
 * A wrong password and an unknown address say the same, and an unknown one is
 * checked against a hash anyway, as `Auth::attempt()` does, so the clock does
 * not say which addresses have accounts either.
 */
final class SignIn
{
    public const WRONG     = 'That email address and password do not match.';
    public const SUSPENDED = 'This account is suspended. Please get in touch with us.';
    public const LOCKED    = 'Too many failed attempts on this account. Try again in {time}, or choose a new password from the link we have emailed.';

    /** Joins one address may make in an hour. */
    public const JOINS_PER_HOUR = 10;

    /** What counts against an address or an account: an attempt that tested a password. */
    private const FAILED = ['wrong', 'unknown'];

    /**
     * @return array{member: array<string, mixed>|null, error: string|null}
     */
    public static function attempt(string $email, string $password): array
    {
        $email = Member::normal($email);
        $key   = ClientIp::key();

        $lock = self::addressLock($key);
        if ($lock !== null) {
            self::record(null, $email, $key, 'locked');
            return ['member' => null, 'error' => Throttle::message($lock)];
        }
        $lock = self::accountLock($email, $key);
        if ($lock !== null) {
            self::record(null, $email, $key, 'locked');
            return ['member' => null, 'error' => self::lockMessage($lock)];
        }

        $stmt = Database::getInstance()->prepare('SELECT id, password_hash, status FROM members WHERE email = :e');
        $stmt->execute([':e' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false || (string) $row['password_hash'] === '') {
            \Cms\Auth\Password::verify($password, self::decoy());
            $id = $row === false ? null : (int) $row['id'];
            self::record($id, $email, $key, 'unknown');

            return ['member' => null, 'error' => self::failed($email, $id, $key)];
        }

        $id   = (int) $row['id'];
        $hash = (string) $row['password_hash'];
        if (!\Cms\Auth\Password::verify($password, $hash)) {
            self::record($id, $email, $key, 'wrong');

            return ['member' => null, 'error' => self::failed($email, $id, $key)];
        }
        if ((string) $row['status'] !== 'active') {
            self::record($id, $email, $key, 'suspended');

            return ['member' => null, 'error' => self::SUSPENDED];
        }
        if (\Cms\Auth\Password::needsRehash($hash)) {
            Member::setPassword($id, $password);
        }
        self::record($id, $email, $key, 'ok');

        return ['member' => Member::find($id), 'error' => null];
    }

    /** A sign-in that did not test a password here, by an emailed link, counted as one. */
    public static function signedInByLink(int $memberId, string $email): void
    {
        self::record($memberId, Member::normal($email), ClientIp::key(), 'ok');
    }

    /** Whether this address may make another account this hour; counted when it does (`joined()`). */
    public static function mayJoin(): bool
    {
        $stmt = Database::getInstance()->prepare(
            "SELECT COUNT(*) FROM member_sign_ins
              WHERE ip_key = :k AND outcome = 'joined' AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR"
        );
        $stmt->execute([':k' => ClientIp::key()]);

        return (int) $stmt->fetchColumn() < self::JOINS_PER_HOUR;
    }

    public static function joined(int $memberId, string $email): void
    {
        self::record($memberId, Member::normal($email), ClientIp::key(), 'joined');
    }

    /**
     * The lock on an account's email in force now, from any address — for the
     * member's page, where staff lift it.
     *
     * @return array<string, mixed>|null
     */
    public static function lockOn(string $email): ?array
    {
        $stmt = Database::getInstance()->prepare(
            "SELECT * FROM member_lockouts
              WHERE email = :e AND ip_key = '' AND lifted_at IS NULL AND until_at > UTC_TIMESTAMP()
              ORDER BY until_at DESC LIMIT 1"
        );
        $stmt->execute([':e' => Member::normal($email)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** The account's lock lifted, by staff or by a new password. Returns whether one was. */
    public static function lift(string $email, ?int $memberId): bool
    {
        $email = Member::normal($email);
        $stmt  = Database::getInstance()->prepare(
            "UPDATE member_lockouts SET lifted_at = UTC_TIMESTAMP()
              WHERE email = :e AND ip_key = '' AND lifted_at IS NULL AND until_at > UTC_TIMESTAMP()"
        );
        $stmt->execute([':e' => $email]);
        if ($stmt->rowCount() === 0) {
            return false;
        }
        self::record($memberId, $email, '', 'account_lifted');

        return true;
    }

    /** The page's words for an account's lock, with the time left in them. */
    public static function lockMessage(array $lock): string
    {
        return str_replace('{time}', Throttle::duration(Throttle::minutesLeft($lock)), self::LOCKED);
    }

    /**
     * After a failure that tested a password: lock the address, or the
     * account, when it used up the last attempt; the words to show either way.
     */
    private static function failed(string $email, ?int $memberId, string $key): string
    {
        $t = Throttle::settings();
        if ($t['enabled'] && self::addressFailures($key) >= $t['attempts']) {
            return Throttle::message(self::lockAddress($key, $t));
        }
        $a = AccountLock::settings();
        if ($a['enabled'] && $email !== '' && self::accountFailures($email) >= $a['attempts']) {
            return self::lockMessage(self::lockAccount($email, $memberId, $a['minutes']));
        }

        return self::WRONG;
    }

    /** @return array<string, mixed>|null */
    private static function addressLock(string $key): ?array
    {
        if (!Throttle::settings()['enabled']) {
            return null;
        }
        $stmt = Database::getInstance()->prepare(
            "SELECT * FROM member_lockouts
              WHERE ip_key = :k AND email = '' AND lifted_at IS NULL AND until_at > UTC_TIMESTAMP()
              ORDER BY until_at DESC LIMIT 1"
        );
        $stmt->execute([':k' => $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * The account's lock FOR THIS ADDRESS: none from an address that has signed
     * in as it before, as `AccountLock::lockFor()` has it.
     *
     * @return array<string, mixed>|null
     */
    private static function accountLock(string $email, string $key): ?array
    {
        if (!AccountLock::settings()['enabled'] || $email === '') {
            return null;
        }
        $lock = self::lockOn($email);
        if ($lock === null) {
            return null;
        }
        $known = Database::getInstance()->prepare(
            "SELECT 1 FROM member_sign_ins WHERE email = :e AND ip_key = :k AND outcome = 'ok' LIMIT 1"
        );
        $known->execute([':e' => $email, ':k' => $key]);

        return $known->fetchColumn() !== false ? null : $lock;
    }

    private static function addressFailures(string $key): int
    {
        $stmt = Database::getInstance()->prepare(
            "SELECT COUNT(*) FROM member_sign_ins
              WHERE ip_key = :k AND outcome IN ('wrong', 'unknown')
                AND created_at > UTC_TIMESTAMP() - INTERVAL " . (int) Throttle::WINDOW_HOURS . " HOUR
                AND id > (SELECT COALESCE(MAX(id), 0) FROM member_sign_ins
                           WHERE ip_key = :k2 AND outcome IN ('ok', 'address_locked'))"
        );
        $stmt->execute([':k' => $key, ':k2' => $key]);

        return (int) $stmt->fetchColumn();
    }

    private static function accountFailures(string $email): int
    {
        $stmt = Database::getInstance()->prepare(
            "SELECT COUNT(*) FROM member_sign_ins
              WHERE email = :e AND outcome IN ('wrong', 'unknown')
                AND created_at > UTC_TIMESTAMP() - INTERVAL " . (int) Throttle::WINDOW_HOURS . " HOUR
                AND id > (SELECT COALESCE(MAX(id), 0) FROM member_sign_ins
                           WHERE email = :e2 AND outcome IN ('ok', 'account_locked', 'account_lifted'))"
        );
        $stmt->execute([':e' => $email, ':e2' => $email]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @param array{attempts: int, minutes: int, escalate_after: int, escalate_hours: int} $s
     * @return array<string, mixed>
     */
    private static function lockAddress(string $key, array $s): array
    {
        $db      = Database::getInstance();
        $minutes = $s['minutes'];
        if ($s['escalate_after'] > 0) {
            $recent = $db->prepare(
                "SELECT COUNT(*) FROM member_lockouts
                  WHERE ip_key = :k AND email = '' AND locked_at > UTC_TIMESTAMP() - INTERVAL 1 DAY"
            );
            $recent->execute([':k' => $key]);
            if ((int) $recent->fetchColumn() >= $s['escalate_after']) {
                $minutes = $s['escalate_hours'] * 60;
            }
        }

        return self::lock($key, '', self::addressFailures($key), $minutes, 'address_locked', null);
    }

    /** @return array<string, mixed> */
    private static function lockAccount(string $email, ?int $memberId, int $minutes): array
    {
        $lock = self::lock('', $email, self::accountFailures($email), $minutes, 'account_locked', $memberId);
        if ($memberId !== null) {
            Links::sendReset($email, true);
        }

        return $lock;
    }

    /** @return array<string, mixed> */
    private static function lock(string $key, string $email, int $attempts, int $minutes, string $outcome, ?int $memberId): array
    {
        $db = Database::getInstance();
        $db->prepare(
            'INSERT INTO member_lockouts (ip_key, email, attempts, until_at)
             VALUES (:k, :e, :n, UTC_TIMESTAMP() + INTERVAL ' . (int) $minutes . ' MINUTE)'
        )->execute([':k' => $key, ':e' => $email, ':n' => $attempts]);
        $id = (int) $db->lastInsertId();
        // THE COUNT STARTS AGAIN AFTER A LOCK, as the staff limits' does: the
        // row is what `addressFailures()` and `accountFailures()` count after.
        self::record($memberId, $email, $key, $outcome);

        $stmt = $db->prepare('SELECT * FROM member_lockouts WHERE id = :id');
        $stmt->execute([':id' => $id]);

        return (array) $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private static function record(?int $memberId, string $email, string $key, string $outcome): void
    {
        Database::getInstance()->prepare(
            'INSERT INTO member_sign_ins (member_id, email, ip_key, outcome) VALUES (:m, :e, :k, :o)'
        )->execute([':m' => $memberId, ':e' => mb_substr($email, 0, Member::EMAIL_MAX), ':k' => $key, ':o' => $outcome]);
    }

    /** A hash of the cost a real one has, for an address with no password to check. */
    private static function decoy(): string
    {
        $real = Database::getInstance()->query("SELECT password_hash FROM members WHERE password_hash <> '' LIMIT 1")->fetchColumn();

        return is_string($real) && $real !== '' ? $real : \Cms\Auth\Password::decoy();
    }
}
