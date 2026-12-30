<?php

declare(strict_types=1);

namespace Cms\Bookings;

use Cms\Commerce\OrderMail;
use Cms\Helpers\Url;
use Cms\Mail\Emails;
use Cms\Mail\Mailer;
use Cms\Models\Order;
use Cms\SEO\Head;
use Cms\Site\Words;

/**
 * WHAT A BOOKING TELLS BY EMAIL. Its customer: that it is confirmed, with the
 * time, the party and its own page, where Add to calendar is; when staff tick
 * Email them, that it was declined or cancelled; a reminder before it and a
 * thank-you after it (`Reminders`). Staff: a request waiting for them, with
 * one-tap Confirm and Decline links (`Alert`). Sent from the change itself,
 * never from a screen, as an order's emails are, and never thrown: a booking
 * whose email could not go says so in its history. The customer's are worded
 * as Settings → Email → Emails has them (`Mail\Emails`), as the shop's are.
 *
 * ── ONE EMAIL AT EACH STEP, HOWEVER MANY WERE BOOKED ────────────────────────
 * Bookings confirmed together, by the order that paid for them, are in one
 * email, each with its time and its page, and so are requests sent together,
 * to the customer and to staff. An order of bookings alone sends none of its
 * own (`OrderMail::alone()`): these carry what it comes to and how it is paid,
 * and one paid after it was confirmed gets a receipt.
 */
final class BookingMail
{
    /** The bookings confirmed together, one customer's. @param list<array<string, mixed>> $bookings each from `Booking::find()` */
    public static function confirmed(array $bookings, string $by): bool
    {
        // WITH THE DOCUMENTS SIGNED FOR EACH, as its PDF (`Documents\Signing`).
        $files = [];
        foreach ($bookings as $booking) {
            foreach (\Cms\Documents\Signing::forBooking((int) $booking['id']) as $signature) {
                $bytes = \Cms\Documents\Signing::pdfBytes($signature);
                if ($bytes !== null) {
                    $files[] = ['name' => \Cms\Documents\Signing::fileName($signature), 'bytes' => $bytes, 'type' => 'application/pdf'];
                }
            }
        }

        return self::send($bookings, 'booking-confirmed', 'that it is confirmed', $by, '', $files);
    }

    /** Requests just sent, of an order that is its bookings alone. @param list<array<string, mixed>> $bookings */
    public static function requested(array $bookings, string $by): bool
    {
        return self::send($bookings, 'booking-requested', 'that the request was received', $by);
    }

    /**
     * The receipt of an order of bookings alone, paid with none of them left
     * to confirm by it. One cancelled since is left out, unless all are.
     *
     * @param list<array<string, mixed>> $bookings the order's
     */
    public static function paid(array $bookings, string $by): bool
    {
        $on = array_values(array_filter($bookings, static fn (array $b): bool => !in_array((string) $b['status'], ['cancelled', 'refunded'], true)));

        return self::send($on !== [] ? $on : $bookings, 'booking-paid', 'a receipt', $by);
    }

    /** A request staff declined. @param array<string, mixed> $booking */
    public static function declined(array $booking, string $by): bool
    {
        return self::send([$booking], 'booking-declined', 'that it is declined', $by);
    }

    /** A booking staff cancelled. @param array<string, mixed> $booking */
    public static function cancelled(array $booking, string $by): bool
    {
        return self::send([$booking], 'booking-cancelled', 'that it is cancelled', $by);
    }

    /** Before it, at the time Settings → Bookings says. @param array<string, mixed> $booking */
    public static function reminder(array $booking): bool
    {
        return self::send([$booking], 'booking-reminder', 'a reminder of it', 'Bookings');
    }

    /** After it, when Settings → Bookings sends one, with the review link when there is one. @param array<string, mixed> $booking */
    public static function thanks(array $booking, string $review): bool
    {
        return self::send([$booking], 'booking-thanks', 'thanks for coming', 'Bookings', $review);
    }

    /**
     * One of a booking's emails to its customer as it is sent, worded as
     * Settings → Email → Emails has it (`Mail\Emails`): what was booked, when
     * and for how many, its page (Add to calendar is there), and after a
     * thank-you the review link when there is one; signed with the site's name.
     * Several booked together each say theirs, the soonest first, which is the
     * one the subject names; and an order of bookings alone, what it comes to
     * and how it is paid (`OrderMail::money()`), signed as its receipt is.
     *
     * @param list<array<string, mixed>>      $bookings
     * @param array<string, mixed>|null       $order a preview's own order, else read
     * @param list<array<string, mixed>>|null $items and its lines
     * @return array{subject: string, heading: string, text: string}
     */
    public static function compose(string $key, array $bookings, string $review = '', ?array $order = null, ?array $items = null): array
    {
        $pageLine = match ($key) {
            'booking-confirmed', 'booking-reminder' => 'Its page, where you can add it to your calendar:',
            'booking-requested', 'booking-paid', 'booking-declined', 'booking-cancelled' => 'Its page:',
            'booking-thanks'                        => null,
            default                                 => throw new \InvalidArgumentException('Not one of a booking\'s emails: ' . $key),
        };
        usort($bookings, static fn (array $a, array $b): int => [(string) $a['day'], (string) $a['starts_at']] <=> [(string) $b['day'], (string) $b['starts_at']]);
        $first = $bookings[0];
        $when  = static fn (array $b): string => Words::plainly(static fn (): string => Book::when(['day' => (string) $b['day'], 'starts_at' => (string) $b['starts_at']]));
        $each  = array_map(static fn (array $b): string => (string) $b['title'] . "\n"
            . $when($b) . ', for ' . (int) $b['party'] . ((int) $b['party'] === 1 ? ' person' : ' people')
            . ($pageLine !== null ? "\n\n" . $pageLine . "\n" . Booking::pageUrl($b) : ''), $bookings);

        // THE ORDER'S OWN WORDS, on the emails that stand in for its own.
        $money = '';
        if (in_array($key, ['booking-requested', 'booking-confirmed', 'booking-paid'], true)) {
            $id      = (int) ($first['order_id'] ?? 0);
            $order ??= $id > 0 && OrderMail::alone($id) === 'bookings' ? Order::find($id) : null;
            $money   = $order === null ? '' : OrderMail::money($order, $items,
                'What is owed is taken in person' . ($key === 'booking-requested' ? ', once ' . (count($bookings) === 1 ? 'it is' : 'they are') . ' confirmed.' : '.'));
        }
        $middle = implode("\n\n", $each)
                . ($key === 'booking-requested' ? "\n\n" . 'We will confirm ' . (count($bookings) === 1 ? 'it' : 'them') . ', or say why we cannot, by email.' : '')
                . ($money !== '' ? "\n\n" . $money : '')
                . ($pageLine === null && $review !== '' ? "\n\n" . 'If you have a moment, a review helps others find us:' . "\n" . $review : '');
        $site   = (string) (Head::globalTokens()['site_name'] ?? '');
        $name   = trim((string) $first['name']);
        $more   = count($bookings) - 1;
        $filled = Emails::fill($key, ['site' => $site, 'name' => $name, 'first name' => Emails::firstName($name),
            'offering' => (string) $first['title'] . ($more > 0 ? ' and ' . $more . ' more' : ''),
            'date' => Words::plainly(static fn (): string => Schedule::dayName((string) $first['day'])),
            'time' => Words::plainly(static fn (): string => Schedule::timeName((string) $first['starts_at']))]);

        return ['subject' => $filled['subject'], 'heading' => $filled['heading'], 'text' => Emails::text($filled, $middle, $money !== '' ? OrderMail::footer() : $site)];
    }

    /**
     * Requests told to staff at `$to`, one customer's sent together in one
     * email: who, when, what they answered, and each one's one-tap links and
     * its screen. An order of bookings alone tells staff in no other email, so
     * what it comes to and what the customer wrote are on this one. Replies go
     * to the customer.
     *
     * @param list<array<string, mixed>>                          $bookings
     * @param array<int, array{confirm: string, decline: string}> $links each booking's, by its id
     */
    public static function alert(array $bookings, string $to, array $links): bool
    {
        $first = $bookings[0];
        $one   = count($bookings) === 1;
        $site  = (string) (Head::globalTokens()['site_name'] ?? '');
        $name  = trim((string) $first['name']) !== '' ? trim((string) $first['name']) : 'Booking #' . (int) $first['id'];
        $when  = static fn (array $b): string => Words::plainly(static fn (): string => Book::when(['day' => (string) $b['day'], 'starts_at' => (string) $b['starts_at']]));
        $what  = static fn (array $b): string => (string) $b['title'] . "\n" . $when($b) . ', for ' . (int) $b['party'] . ((int) $b['party'] === 1 ? ' person' : ' people') . "\n";
        $said  = static function (array $b): string {
            $lines   = [];
            $answers = json_decode((string) ($b['answers'] ?? ''), true);
            foreach (is_array($answers) ? $answers : [] as $answer) {
                if (is_array($answer)) {
                    $lines[] = (string) ($answer['label'] ?? '') . ': ' . (string) ($answer['value'] ?? '');
                }
            }

            return $lines !== [] ? implode("\n", $lines) . "\n" : '';
        };
        $acts  = static fn (array $b): string => 'Confirm it: ' . $links[(int) $b['id']]['confirm'] . "\n" . 'Decline it: ' . $links[(int) $b['id']]['decline'] . "\n";
        $opens = static fn (array $b): string => 'Its screen:' . "\n" . Url::admin('bookings/' . (int) $b['id']) . "\n";
        $id    = (int) ($first['order_id'] ?? 0);
        $order = $id > 0 && OrderMail::alone($id) === 'bookings' ? Order::find($id) : null;
        $note  = trim((string) ($order['customer_note'] ?? ''));
        $about = $name . "\n" . implode(' · ', array_filter([trim((string) $first['email']), trim((string) $first['phone'])])) . "\n";
        $also  = ($order !== null ? "\n" . OrderMail::money($order, null, 'What is owed is taken in person.') . "\n" : '')
               . ($note !== '' ? "\n" . 'THEIR NOTES' . "\n" . $note . "\n" : '');
        $asks  = 'Each link asks before it does anything, works for 72 hours, and stops working once the booking changes.' . "\n\n";
        $body  = $one
            ? 'A booking request waits for you to confirm or decline it.' . "\n\n" . $what($first) . $about
              . ($said($first) !== '' ? "\n" . $said($first) : '') . $also . "\n" . $acts($first) . $asks . $opens($first)
            : count($bookings) . ' booking requests wait for you to confirm or decline them.' . "\n\n" . $about . $also . "\n"
              . implode("\n", array_map(static fn (array $b): string => $what($b) . $said($b) . $acts($b) . $opens($b), $bookings)) . "\n" . trim($asks) . "\n";
        $email = trim((string) $first['email']);
        $sent  = Mailer::send([$to], ($site !== '' ? $site . ' — ' : '') . ($one ? 'booking request: ' . (string) $first['title'] . ', ' . $when($first) : count($bookings) . ' booking requests') . ', ' . $name, $body,
            filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? ['reply_to' => $email, 'reply_to_name' => $name] : []);
        foreach ($bookings as $b) {
            Booking::log((int) $b['id'], $sent ? 'Emailed ' . $to . ' to confirm or decline it.'
                : 'The email asking ' . $to . ' to confirm or decline it could not be sent. Check Settings → Email.', 'Bookings');
        }

        return $sent;
    }

    /**
     * An email to the customer of one booking, or of several made together
     * (`compose()`); each one's history says whether it went.
     *
     * @param list<array<string, mixed>>                              $bookings
     * @param list<array{name: string, bytes: string, type: string}> $files attached (`Mailer::send()`'s `attachments`)
     */
    private static function send(array $bookings, string $key, string $said, string $by, string $review = '', array $files = []): bool
    {
        $email = trim((string) ($bookings[0]['email'] ?? ''));
        if ($email === '') {
            return false;
        }
        $mail = self::compose($key, $bookings, $review);
        $sent = Mailer::send([$email], $mail['subject'], $mail['text'], ['reply_to' => Mailer::adminAddress(), 'heading' => $mail['heading'], 'attachments' => $files]);
        foreach ($bookings as $b) {
            Booking::log((int) $b['id'], $sent ? 'Emailed ' . $email . ' ' . $said . ($files !== [] ? ', with ' . count($files) . ' signed cop' . (count($files) === 1 ? 'y' : 'ies') : '') . '.'
                : 'The email telling ' . $email . ' ' . $said . ' could not be sent. Check Settings → Email.', $by);
        }

        return $sent;
    }
}
