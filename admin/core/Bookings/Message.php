<?php

declare(strict_types=1);

namespace Cms\Bookings;

use Cms\Mail\Mailer;
use Cms\SEO\Head;

/**
 * A MESSAGE TO EVERYONE BOOKED ON A DAY, OR AT ONE TIME OF IT (Bookings →
 * Calendar → Email everyone): for the weather, a late start or a change of
 * plan. Each person ticked gets their own copy, its words filled in for them
 * (`WORDS`), signed with the site's name, replies going to the site's
 * address, and their booking's history says so.
 *
 * ── CANCELLING THEM TOO ─────────────────────────────────────────────────────
 * A booking is cancelled only when its email went, since the email is how
 * they hear: a request is declined and the rest cancelled, neither with its
 * own email, since this one says it. Those whose order is paid are named, to
 * be refunded on their orders; and a start time nobody is left on is closed
 * that day, the subject its reason, so nobody else books it.
 */
final class Message
{
    public const MOST_SUBJECT = 200;
    public const MOST_TEXT    = 5000;

    /** The words filled in for each person, as they are written in a message. */
    public const WORDS = ['{name}', '{first name}', '{offering}', '{date}', '{time}'];

    /**
     * What is wrong with a message, in words; [] when nothing is.
     *
     * @param list<int> $ids
     * @return list<string>
     */
    public static function problems(array $ids, string $subject, string $text): array
    {
        $out = [];
        if ($ids === []) {
            $out[] = 'Tick at least one person to email.';
        }
        if ($subject === '' || mb_strlen($subject) > self::MOST_SUBJECT) {
            $out[] = $subject === '' ? 'Give the email a subject.' : 'Keep the subject under ' . self::MOST_SUBJECT . ' characters.';
        }
        if ($text === '' || mb_strlen($text) > self::MOST_TEXT) {
            $out[] = $text === '' ? 'Write the message.' : 'Keep the message under 5,000 characters.';
        }

        return $out;
    }

    /**
     * The message sent to those ticked among the people booked then (an id
     * from elsewhere is passed over), and cancelled when asked: what was
     * done, in a sentence, and whether any email failed.
     *
     * @param  list<int> $ids
     * @return array{said: string, failed: bool, sent: int, cancelled: int}
     */
    public static function send(string $day, ?string $time, array $ids, string $subject, string $text, bool $cancel, string $by): array
    {
        $site    = trim((string) (Head::globalTokens()['site_name'] ?? ''));
        $ticked  = array_values(array_filter(Board::people($day, $time), static fn (array $b): bool => in_array((int) $b['id'], $ids, true)));
        $sent    = 0;
        $done    = 0;
        $failed  = [];
        $kept    = [];
        $paid    = [];
        $touched = [];
        foreach ($ticked as $b) {
            $email = trim((string) $b['email']);
            if ($email === '') {
                continue;
            }
            $ok = Mailer::send([$email], self::fill($subject, $b), self::fill($text, $b) . ($site !== '' ? "\n\n" . $site : ''), ['reply_to' => Mailer::adminAddress()]);
            Booking::log((int) $b['id'], $ok ? 'Emailed, with everyone booked then: "' . $subject . '".'
                : 'The email to everyone booked then could not be sent to ' . $email . '. Check Settings → Email.', $by);
            $ok ? $sent++ : $failed[] = self::who($b);
            $touched[(string) $b['starts_at']] = true;
            if (!$cancel) {
                continue;
            }
            if (!$ok) {
                $kept[] = self::who($b);
                continue;
            }
            $why = (string) $b['status'] === 'requested' ? Staff::decline((int) $b['id'], $by, false) : Staff::cancel((int) $b['id'], $by, false);
            if ($why === null) {
                $done++;
                if ($b['paid']) {
                    $paid[] = self::who($b) . ' (order #' . (int) $b['order_id'] . ')';
                }
            }
        }

        // A TIME NOBODY IS LEFT ON CLOSES THAT DAY, so nobody else books it;
        // one with a booking still on it stays open, said by name.
        $closed  = [];
        $stillOn = [];
        if ($cancel && $done > 0) {
            foreach (array_keys($touched) as $at) {
                $left = count(Board::people($day, $at));
                $left === 0 ? $closed[] = $at : $stillOn[] = Schedule::timeName($at) . ' (' . $left . ($left === 1 ? ' booking' : ' bookings') . ' still on it)';
            }
            if ($closed !== []) {
                Schedule::closeOn($day, $closed, mb_substr($subject, 0, 255));
            }
        }

        $n    = static fn (int $k, string $one, string $many): string => $k . ' ' . ($k === 1 ? $one : $many);
        $said = 'Emailed ' . $n($sent, 'person', 'people') . '.';
        if ($cancel) {
            $said .= ' Cancelled ' . $n($done, 'booking', 'bookings')
                . ($closed !== [] ? ' and closed ' . implode(', ', array_map([Schedule::class, 'timeName'], $closed)) . ' that day' : '') . '.';
            if ($stillOn !== []) {
                $said .= ' Left open: ' . implode(', ', $stillOn) . '.';
            }
            if ($kept !== []) {
                $said .= ' Not cancelled, since the email did not go: ' . implode(', ', $kept) . '.';
            }
        }
        if ($paid !== []) {
            $said .= ' Paid, to refund on their orders: ' . implode(', ', $paid) . '.';
        }
        if ($failed !== []) {
            $said .= ' Not sent to ' . implode(', ', $failed) . ': check Settings → Email.';
        }

        return ['said' => $said, 'failed' => $failed !== [], 'sent' => $sent, 'cancelled' => $done];
    }

    /** A message's words filled in for one booking. @param array<string, mixed> $b */
    public static function fill(string $text, array $b): string
    {
        $name  = trim((string) $b['name']);
        $first = $name !== '' ? (string) preg_split('/\s+/', $name)[0] : '';

        return str_replace(self::WORDS, [$name, $first, (string) $b['title'], Schedule::dayName((string) $b['day']), Schedule::timeName((string) $b['starts_at'])], $text);
    }

    /** @param array<string, mixed> $b */
    private static function who(array $b): string
    {
        return trim((string) $b['name']) !== '' ? trim((string) $b['name']) : 'booking #' . (int) $b['id'];
    }
}
