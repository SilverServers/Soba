<?php

declare(strict_types=1);

namespace Cms\Mail;

use Cms\Database\Database;
use Cms\Models\Option;
use Cms\Security\Sealed;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * THE SMTP SERVER MAIL GOES THROUGH, AND ITS LOGIN: config.php's `smtp`, or
 * the one typed on Settings → Email.
 *
 * ── config.php's IS THE ONE USED, when it has one ───────────────────────────
 *
 *     'smtp' => ['host' => …, 'port' => 587, 'encryption' => 'tls',
 *                'username' => …, 'password' => …],
 *
 * Settings → Email then names the server and asks for none of it. The login is
 * kept in that file alone, which no backup holds: a password saved on the
 * screen before is taken out of the database (`settle()`), because nothing
 * uses it any more. A block with no host is still the way mail goes, and
 * nothing is sent until it has one, rather than going another way unsaid.
 *
 * ── ONE TYPED ON THE SCREEN IS KEPT ENCRYPTED ───────────────────────────────
 * With the site's own `app_secret` (`Security\Sealed`), as an authenticator
 * app's secret is: a backup, or any other copy of the database, has nothing in
 * it to sign in with. Under another `app_secret` it no longer opens; nothing
 * is sent, the reason says why, and the screen asks for it again.
 *
 * One saved before it was encrypted is kept as it was typed. It works as it
 * is, and `settle()` encrypts it.
 */
final class Smtp
{
    /** Where Settings → Email keeps its password: `Sealed`, or as typed from before it was. */
    public const PASSWORD_KEY = 'smtp_password';

    /** Why a password cannot be kept, for the screen it was typed on. */
    public const NO_SECRET = 'The password can\'t be saved: config.php has no app_secret of its own to encrypt it with. Give it one, or name the server and its login there.';

    /** @param string|null $password null for one that no longer opens */
    private function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly string $encryption,
        public readonly string $username,
        private readonly ?string $password,
        /** Whether config.php names it, rather than Settings → Email. */
        public readonly bool $fromConfig,
    ) {
    }

    /**
     * The server in use; null when neither place names one, and mail goes
     * through the server's own mail program.
     *
     * @param array<string, mixed> $config config.php's
     */
    public static function inUse(array $config): ?self
    {
        return self::fromConfig($config) ?? self::saved();
    }

    /**
     * config.php's, or null when it has none. An encryption that is not one of
     * the two, or '' for none, is taken as tls, so that a mistyped one never
     * sends the password in the clear.
     *
     * @param array<string, mixed> $config
     */
    public static function fromConfig(array $config): ?self
    {
        $block = $config['smtp'] ?? null;
        if ($block === null || $block === false || $block === []) {
            return null;
        }
        $block = is_array($block) ? $block : [];
        $text  = static fn (string $key, string $none = ''): string => is_scalar($block[$key] ?? null) ? (string) $block[$key] : $none;

        return new self(trim($text('host')), (int) $text('port', '587'), self::encryption($text('encryption', 'tls')),
            trim($text('username')), $text('password'), true);
    }

    /** Settings → Email's, or null when it names no host. */
    public static function saved(): ?self
    {
        $kept = Option::getMany(['smtp_host' => '', 'smtp_port' => '587', 'smtp_encryption' => 'tls', 'smtp_username' => '', self::PASSWORD_KEY => '']);
        $host = trim((string) $kept['smtp_host']);
        if ($host === '') {
            return null;
        }
        $password = (string) $kept[self::PASSWORD_KEY];

        return new self($host, (int) $kept['smtp_port'], self::encryption((string) $kept['smtp_encryption']), (string) $kept['smtp_username'],
            Sealed::isSealed($password) ? Sealed::open($password) : $password, false);
    }

    private static function encryption(string $said): string
    {
        $said = strtolower(trim($said));

        return in_array($said, ['', 'ssl'], true) ? $said : 'tls';
    }

    /** The password saved on the screen no longer opens: `app_secret` is not the one it was kept with. */
    public function passwordLost(): bool
    {
        return $this->password === null;
    }

    /** Why nothing can be sent through it, in words a screen can show; '' when it can be tried. */
    public function problem(): string
    {
        if ($this->host === '') {
            return "config.php's smtp names no host";
        }

        return $this->passwordLost()
            ? "the SMTP password saved on Settings → Email no longer opens, because config.php's app_secret is not the one it was saved with: type it again there"
            : '';
    }

    /** The message made to go through it. */
    public function carry(PHPMailer $mail): void
    {
        $mail->isSMTP();
        $mail->Host       = $this->host;
        $mail->SMTPAuth   = true;
        $mail->Username   = $this->username;
        $mail->Password   = (string) $this->password;
        $mail->Port       = $this->port;
        $mail->SMTPSecure = match ($this->encryption) {
            'tls'   => PHPMailer::ENCRYPTION_STARTTLS,
            'ssl'   => PHPMailer::ENCRYPTION_SMTPS,
            default => '',
        };
    }

    /**
     * WHAT THE DATABASE KEEPS OF A PASSWORD, PUT RIGHT: one kept as typed is
     * encrypted, and one saved before config.php named the server is taken
     * out. Done before a backup is made (`Site\Backups`), after a message has
     * gone this way (`Mailer`), by the scheduled run (`admin/bin/run-due.php`)
     * and when Settings → Email is opened. Never throws; '' when there was
     * nothing to do.
     *
     * @param array<string, mixed> $config config.php's
     * @return string what was done, for the scheduled run to say
     */
    public static function settle(array $config): string
    {
        try {
            $was = (string) (Option::get(self::PASSWORD_KEY, '') ?? '');
            if ($was === '') {
                return '';
            }
            if (self::fromConfig($config)?->problem() === '') {
                $to   = '';
                $said = 'Took the SMTP password saved on Settings → Email out of the database: config.php names the server.';
            } elseif (!Sealed::isSealed($was) && Sealed::ready()) {
                $to   = Sealed::seal($was);
                $said = 'Encrypted the SMTP password saved on Settings → Email.';
            } else {
                return '';
            }
            // OVER WHAT WAS READ ONLY: one an administrator saved meanwhile stays.
            $put = Database::getInstance()->prepare('UPDATE options SET option_value = :to WHERE option_key = :k AND CAST(option_value AS BINARY) = CAST(:was AS BINARY)');
            $put->execute([':to' => $to, ':k' => self::PASSWORD_KEY, ':was' => $was]);

            return $put->rowCount() === 1 ? $said : '';
        } catch (\Throwable $e) {
            error_log('CMS mail: the saved SMTP password could not be put right: ' . $e->getMessage());

            return '';
        }
    }
}
