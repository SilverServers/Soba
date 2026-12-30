<?php

declare(strict_types=1);

namespace Cms\Members;

use Cms\Database\Database;
use Cms\Http\Cache;
use Cms\Security\ClientIp;
use Cms\Security\SecurityLog;
use PDO;

/**
 * WHERE A MEMBER IS SIGNED IN — a cookie of its own and a row per browser
 * (migration 152), never the PHP session.
 *
 * ── APART FROM STAFF ────────────────────────────────────────────────────────
 * The admin's sign-in lives in the PHP session, and signing out of the admin
 * empties it (`Auth::logout()`). A member's lives in `cms_member`: 32 random
 * bytes, kept as their SHA-256 in `member_sessions`. So a staff log-out on the
 * same browser leaves a member signed in, and nothing a member's cookie holds
 * is ever read by `Auth`.
 *
 * ── A ROW IS THE SESSION'S RIGHT TO EXIST ───────────────────────────────────
 * The row is read with the member on each request that asks who is signed in.
 * Deleting it signs that browser out on its next click: what signing out does,
 * and what a new password, a suspension and a deleted account do to every
 * browser but the one that asked.
 *
 * ── HOW LONG ────────────────────────────────────────────────────────────────
 * Thirty days from the browser's last visit, the cookie sent again as the row
 * is touched (once a minute at most), so a member who comes back weekly stays
 * signed in, and one who stopped coming is signed out a month later.
 *
 * ── AND NEVER KEPT FOR ANYONE ELSE ──────────────────────────────────────────
 * A page answered to a browser carrying the cookie may name its member, so it
 * is sent `no-store, private` (`begin()`), as a public page answered to a
 * signed-in account is (the front controller).
 */
final class Session
{
    public const COOKIE = 'cms_member';

    /** Days from the last visit before a browser is signed out. */
    public const DAYS = 30;

    /** `last_seen_at` is written at most this often, in seconds. */
    private const TOUCH_EVERY = 60;

    /** @var array<string, mixed>|null */
    private static ?array $member = null;

    private static bool $read = false;

    /** The front controller's call, before anything is printed. */
    public static function begin(): void
    {
        if (self::token() !== null && !headers_sent()) {
            Cache::noStore(true);
        }
    }

    /**
     * The member this browser is signed in as, or null. A suspended member, a
     * row that is gone or a visit after `DAYS` is nobody, and its cookie is
     * cleared.
     *
     * @return array<string, mixed>|null
     */
    public static function member(): ?array
    {
        if (self::$read) {
            return self::$member;
        }
        self::$read = true;
        $token      = self::token();
        if ($token === null) {
            return null;
        }
        try {
            $stmt = Database::getInstance()->prepare(
                'SELECT s.id AS session_id, s.last_seen_at, m.id
                   FROM member_sessions s JOIN members m ON m.id = s.member_id
                  WHERE s.token_hash = :h AND m.status = \'active\'
                    AND s.last_seen_at > UTC_TIMESTAMP() - INTERVAL ' . self::DAYS . ' DAY'
            );
            $stmt->execute([':h' => hash('sha256', $token)]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            error_log('Members: ' . $e->getMessage());
            return null;
        }
        if ($row === false) {
            self::forgetCookie();
            return null;
        }
        if (strtotime((string) $row['last_seen_at'] . ' UTC') < time() - self::TOUCH_EVERY) {
            Database::getInstance()->prepare('UPDATE member_sessions SET last_seen_at = UTC_TIMESTAMP() WHERE id = :id')
                ->execute([':id' => (int) $row['session_id']]);
            self::sendCookie($token);
        }
        self::$member = Member::find((int) $row['id']);

        return self::$member;
    }

    /**
     * Sign this browser in as `$memberId`: a new token, so one carried before
     * cannot ride along, and the sign-in stamped on the member.
     */
    public static function start(int $memberId): void
    {
        $old = self::token();
        if ($old !== null) {
            Database::getInstance()->prepare('DELETE FROM member_sessions WHERE token_hash = :h')
                ->execute([':h' => hash('sha256', $old)]);
        }
        $token = bin2hex(random_bytes(32));
        $db    = Database::getInstance();
        $db->prepare(
            'INSERT INTO member_sessions (member_id, token_hash, ip, user_agent) VALUES (:m, :h, :ip, :ua)'
        )->execute([
            ':m'  => $memberId,
            ':h'  => hash('sha256', $token),
            ':ip' => ClientIp::get(),
            ':ua' => mb_substr((string) SecurityLog::agent(), 0, 255),
        ]);
        $db->prepare('UPDATE members SET last_sign_in_at = UTC_TIMESTAMP() WHERE id = :id')->execute([':id' => $memberId]);
        $_COOKIE[self::COOKIE] = $token;
        self::sendCookie($token);
        self::$read   = false;
        self::$member = null;
        if (!headers_sent()) {
            Cache::noStore(true);
        }
    }

    /** Sign this browser out: its row gone, its cookie cleared. */
    public static function end(): void
    {
        $token = self::token();
        if ($token !== null) {
            Database::getInstance()->prepare('DELETE FROM member_sessions WHERE token_hash = :h')
                ->execute([':h' => hash('sha256', $token)]);
        }
        self::forgetCookie();
        self::$read   = true;
        self::$member = null;
    }

    /** Every other browser the member is signed in on, signed out. Returns how many. */
    public static function endOthers(int $memberId): int
    {
        $token = self::token();
        $stmt  = Database::getInstance()->prepare(
            'DELETE FROM member_sessions WHERE member_id = :m AND token_hash <> :h'
        );
        $stmt->execute([':m' => $memberId, ':h' => $token !== null ? hash('sha256', $token) : '']);

        return $stmt->rowCount();
    }

    /** Every browser the member is signed in on, this one too. Returns how many. */
    public static function endAll(int $memberId): int
    {
        $stmt = Database::getInstance()->prepare('DELETE FROM member_sessions WHERE member_id = :m');
        $stmt->execute([':m' => $memberId]);

        return $stmt->rowCount();
    }

    /** How many browsers the member is signed in on now. */
    public static function count(int $memberId): int
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT COUNT(*) FROM member_sessions
              WHERE member_id = :m AND last_seen_at > UTC_TIMESTAMP() - INTERVAL ' . self::DAYS . ' DAY'
        );
        $stmt->execute([':m' => $memberId]);

        return (int) $stmt->fetchColumn();
    }

    /** Forget what this request has read, for a caller that changed it. */
    public static function reset(): void
    {
        self::$read   = false;
        self::$member = null;
    }

    /** The cookie's token when it has the shape of one, else null. */
    private static function token(): ?string
    {
        $t = $_COOKIE[self::COOKIE] ?? null;

        return is_string($t) && preg_match('/^[a-f0-9]{64}$/', $t) === 1 ? $t : null;
    }

    private static function sendCookie(string $token): void
    {
        if (headers_sent()) {
            return;
        }
        setcookie(self::COOKIE, $token, [
            'expires'  => time() + self::DAYS * 86400,
            'path'     => '/',
            'secure'   => !empty($_SERVER['HTTPS']),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private static function forgetCookie(): void
    {
        unset($_COOKIE[self::COOKIE]);
        if (headers_sent()) {
            return;
        }
        setcookie(self::COOKIE, '', [
            'expires'  => time() - 42000,
            'path'     => '/',
            'secure'   => !empty($_SERVER['HTTPS']),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}
