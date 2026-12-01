<?php

declare(strict_types=1);

namespace Cms\Members;

use Cms\Commerce\Business;
use Cms\Database\Database;
use Cms\Helpers\Url;
use Cms\Mail\Emails;
use Cms\Mail\Mailer;
use Cms\Security\ClientIp;
use Cms\SEO\Head;
use PDO;

/**
 * THE LINKS A MEMBER IS EMAILED (`member_tokens`, migration 152): one to choose
 * a new password, and one to prove an address is theirs.
 *
 * ── KEPT AS A HASH, GOOD ONCE ───────────────────────────────────────────────
 * The token is 32 random bytes, mailed once and kept as its SHA-256. A link is
 * spent by the button on the page it opens, never by opening it, so a mail
 * scanner that follows links first spends nothing (`CustomerAccount` and the
 * staff reset do the same).
 *
 * ── HOW LONG, AND HOW OFTEN ─────────────────────────────────────────────────
 * A reset asked for is good for an hour; one sent because staff added the
 * member, or because their account was locked, for as long as the welcome's
 * confirm link, a week. Three links an hour to one address and five from one
 * place, counted from the links themselves, as the customer link's limits are.
 *
 * ── THE SAME ANSWER FOR EVERYONE ────────────────────────────────────────────
 * Asking for a reset answers the same whether the address is a member's or
 * not, and whether the limits held it back (`sendReset()` answers nothing).
 */
final class Links
{
    public const RESET_MINUTES = 60;
    public const LONG_DAYS     = 7;
    public const PER_EMAIL     = 3;
    public const PER_ADDRESS   = 5;

    /**
     * A link to choose a new password, to this address if it is a member's and
     * the limits allow. `$locked`: sent because the account was just locked,
     * which says so and lasts a week.
     */
    public static function sendReset(string $email, bool $locked = false): void
    {
        $member = Member::findByEmail($email);
        if ($member === null || !self::mayAsk((string) $member['email'])) {
            return;
        }
        $minutes = $locked ? self::LONG_DAYS * 1440 : self::RESET_MINUTES;
        $token   = self::make((int) $member['id'], 'reset', (string) $member['email'], $minutes);
        $mail    = self::compose($locked ? 'member-locked' : 'member-reset', $member, Url::page('account/reset/' . $token));

        Mailer::send([(string) $member['email']], $mail['subject'], $mail['text'], ['reply_to' => Mailer::adminAddress(), 'heading' => $mail['heading']]);
    }

    /**
     * One of a member's emails as it is sent, worded as Settings → Email →
     * Emails has it (`Mail\Emails`): its subject, heading and text, from the
     * member and the link it carries, with how long the link works. Its
     * preview and its test are written here too (`Mail\Samples`).
     *
     * @param array<string, mixed>  $member
     * @param array<string, string> $more   `new address`, for the old address's email
     * @return array{subject: string, heading: string, text: string}
     */
    public static function compose(string $key, array $member, string $link, array $more = []): array
    {
        $middle = match ($key) {
            'member-reset'                     => $link . "\n\n" . 'It works once, for ' . self::RESET_MINUTES . ' minutes.',
            'member-locked'                    => $link,
            'member-first-password'            => $link . "\n\n" . 'The link works once, for ' . self::LONG_DAYS . ' days.',
            'member-welcome', 'member-confirm' => $link . "\n\n" . 'The link works for ' . self::LONG_DAYS . ' days.',
            'member-address-changed'           => '',
            default                            => throw new \InvalidArgumentException('Not one of a member\'s emails: ' . $key),
        };
        $name   = trim((string) ($member['name'] ?? ''));
        $filled = Emails::fill($key, ['site' => self::site(), 'name' => $name, 'first name' => Emails::firstName($name)] + $more);

        return ['subject' => $filled['subject'], 'heading' => $filled['heading'], 'text' => Emails::text($filled, $middle, self::signature())];
    }

    /** For a member staff added: a link to choose their first password, good for a week. */
    public static function sendFirstPassword(int $memberId): bool
    {
        $member = Member::find($memberId);
        if ($member === null) {
            return false;
        }
        $token = self::make($memberId, 'reset', (string) $member['email'], self::LONG_DAYS * 1440);
        $mail  = self::compose('member-first-password', $member, Url::page('account/reset/' . $token));

        return Mailer::send([(string) $member['email']], $mail['subject'], $mail['text'], ['reply_to' => Mailer::adminAddress(), 'heading' => $mail['heading']]);
    }

    /**
     * A link proving the member's address. `$welcome`: the email a new member
     * gets, which says hello first; otherwise it confirms a changed address.
     */
    public static function sendConfirm(int $memberId, bool $welcome): bool
    {
        $member = Member::find($memberId);
        if ($member === null) {
            return false;
        }
        $token = self::make($memberId, 'confirm', (string) $member['email'], self::LONG_DAYS * 1440);
        $mail  = self::compose($welcome ? 'member-welcome' : 'member-confirm', $member, Url::page('account/confirm/' . $token));

        return Mailer::send([(string) $member['email']], $mail['subject'], $mail['text'], ['reply_to' => Mailer::adminAddress(), 'heading' => $mail['heading']]);
    }

    /** Told at the old address that the account's address changed, with the new one named. */
    public static function tellOldAddress(string $old, string $new): void
    {
        $mail = self::compose('member-address-changed', Member::findByEmail($new) ?? [], '', ['new address' => $new]);
        Mailer::send([$old], $mail['subject'], $mail['text'], ['reply_to' => Mailer::adminAddress(), 'heading' => $mail['heading']]);
    }

    /**
     * The unspent, unexpired link a token names, with its member's id and the
     * address it was sent to, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function find(string $token, string $purpose): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }
        $stmt = Database::getInstance()->prepare(
            'SELECT t.id, t.member_id, t.email FROM member_tokens t JOIN members m ON m.id = t.member_id
              WHERE t.token_hash = :h AND t.purpose = :p AND t.used_at IS NULL AND t.expires_at > UTC_TIMESTAMP()'
        );
        $stmt->execute([':h' => hash('sha256', $token), ':p' => $purpose]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** Spend a link. False when it was spent already, by another request in the same instant. */
    public static function spend(int $id): bool
    {
        $stmt = Database::getInstance()->prepare('UPDATE member_tokens SET used_at = UTC_TIMESTAMP() WHERE id = :id AND used_at IS NULL');
        $stmt->execute([':id' => $id]);

        return $stmt->rowCount() === 1;
    }

    /** Every reset link of the member's still out, spent: a password chosen any way ends them. */
    public static function forgetResets(int $memberId): void
    {
        Database::getInstance()->prepare(
            "UPDATE member_tokens SET used_at = UTC_TIMESTAMP() WHERE member_id = :m AND purpose = 'reset' AND used_at IS NULL"
        )->execute([':m' => $memberId]);
    }

    private static function mayAsk(string $email): bool
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT SUM(email = :e), SUM(ip_key = :ip) FROM member_tokens
              WHERE purpose = \'reset\' AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR'
        );
        $stmt->execute([':e' => $email, ':ip' => ClientIp::key()]);
        [$byEmail, $byIp] = array_map('intval', (array) $stmt->fetch(PDO::FETCH_NUM));

        return $byEmail < self::PER_EMAIL && $byIp < self::PER_ADDRESS;
    }

    private static function make(int $memberId, string $purpose, string $email, int $minutes): string
    {
        $token = bin2hex(random_bytes(32));
        Database::getInstance()->prepare(
            'INSERT INTO member_tokens (member_id, purpose, token_hash, email, ip_key, expires_at)
             VALUES (:m, :p, :h, :e, :ip, UTC_TIMESTAMP() + INTERVAL ' . (int) $minutes . ' MINUTE)'
        )->execute([
            ':m' => $memberId, ':p' => $purpose, ':h' => hash('sha256', $token),
            ':e' => Member::normal($email), ':ip' => ClientIp::key(),
        ]);

        return $token;
    }

    /** The site's name, as its emails name it. */
    public static function site(): string
    {
        return (string) (Head::globalTokens()['site_name'] ?? '');
    }

    /** The business's lines under an email, or the site's name. */
    public static function signature(): string
    {
        $lines = Business::lines();

        return $lines !== [] ? implode("\n", $lines) : self::site();
    }
}
