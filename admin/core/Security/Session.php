<?php

declare(strict_types=1);

namespace Cms\Security;

/**
 * When a PHP session runs — kept by this name, because a
 * site's own tools call `Session::begin(true)`, and `Site\Tools` opens a
 * tool's session through it.
 *
 *   begin($admin)  at bootstrap: start one for the admin, or resume the one a
 *                  visitor already carries (their cookie says they have one)
 *   ensure()       start one now, if none is running and it still can
 *   keepFor($s)    before either: a session lives as long as the site says,
 *                  whatever the server's own timer is set to
 *
 * The front controller starts a session on every request. Making an anonymous
 * public page start none would move every lazy caller — CSRF, the captcha, the
 * password gate, the shop, and the sign-in pages wherever the sign-in address
 * has moved — onto `ensure()`.
 */
final class Session
{
    /**
     * A SESSION LASTS AS LONG AS THE SITE SAYS (`session_lifetime`).
     *
     * PHP deletes a session unused for `session.gc_maxlifetime`, 24 minutes
     * as it ships, so somebody signed in for two hours was signed out over a
     * long phone call, and what they had typed went with it. Raising that here
     * is half of it. The other half is WHERE they are kept: in the server's
     * shared folder the shortest limit of any site there, or a timer of the
     * server's own, deletes everybody's. So they are kept in a folder of the
     * CMS's own, out of the web's reach, swept by this site's limit alone.
     *
     * NOBODY IS SIGNED OUT BY THE MOVE: a session the browser names and this
     * folder has not is brought over from where the server kept it.
     *
     * A server that keeps its sessions some other way (a database, a cache),
     * that does not let a site choose the folder, or whose folder here cannot
     * be written, is left as it is. So is a run from the command line, whose
     * sessions are its own, and a development server started with a folder.
     */
    public static function keepFor(int $seconds): void
    {
        if (session_status() !== PHP_SESSION_NONE) {
            return;
        }
        ini_set('session.gc_maxlifetime', (string) max($seconds, (int) ini_get('session.gc_maxlifetime')));
        $was = (string) ini_get('session.save_path');
        if (ini_get('session.save_handler') !== 'files' || PHP_SAPI === 'cli' || (PHP_SAPI === 'cli-server' && $was !== '')) {
            return;
        }
        $dir = ROOT_PATH . '/sessions';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return;
        }
        if (!is_writable($dir) || ini_set('session.save_path', $dir) === false) {
            return;
        }
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "# Who is signed in. Never served.\nRequire all denied\n");
        }
        // NOBODY ELSE SWEEPS IT: a server whose timer does the sweeping has
        // PHP's own turned off, and its timer does not know this folder.
        if ((int) ini_get('session.gc_probability') < 1) {
            ini_set('session.gc_probability', '1');
            ini_set('session.gc_divisor', '100');
        }
        self::bring($was, $dir);
    }

    /**
     * The browser's session, moved from the server's folder into this one.
     * MOVED, not copied: a copy left behind would sign its browser in again
     * after they had signed out.
     */
    private static function bring(string $from, string $dir): void
    {
        $id = (string) ($_COOKIE[session_name()] ?? '');
        if (preg_match('/^[A-Za-z0-9,-]{22,256}$/D', $id) !== 1 || is_file($dir . '/sess_' . $id)) {
            return;
        }
        // "N;MODE;/folder": N folders deep, one for each of the id's first letters.
        $parts = explode(';', $from);
        $old   = (string) array_pop($parts) ?: sys_get_temp_dir();
        for ($i = 0, $deep = min(8, (int) ($parts[0] ?? 0)); $i < $deep; $i++) {
            $old .= '/' . $id[$i];
        }
        $old .= '/sess_' . $id;
        if (@is_file($old) && !is_link($old) && @fileowner($old) === @fileowner($dir)) {
            @rename($old, $dir . '/sess_' . $id);
        }
    }

    /** At bootstrap: resume a session the visitor already has, or start one for the admin. */
    public static function begin(bool $adminRequest): void
    {
        if ($adminRequest || isset($_COOKIE[session_name()])) {
            self::ensure();
        }
    }

    /** Start the session now if it is not running. Returns whether it is running. */
    public static function ensure(): bool
    {
        $status = session_status();
        if ($status === PHP_SESSION_ACTIVE) {
            return true;
        }
        if ($status === PHP_SESSION_DISABLED || headers_sent()) {
            return false;
        }

        if (!session_start()) {
            return false;
        }

        return true;
    }
}
