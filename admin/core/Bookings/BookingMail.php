<?php

declare(strict_types=1);

namespace Cms\Bookings;

use Cms\Helpers\Url;
use Cms\Mail\Emails;
use Cms\Mail\Mailer;
use Cms\SEO\Head;

/**
 * WHAT A BOOKING TELLS BY EMAIL. Its customer: that it is confirmed, with the
 * time, the party and its own page, where Add to calendar is; when staff tick
 * Email them, that it was declined or cancelled; a reminder before it and a
 * thank-you after it (`Reminders`). Staff: a request waiting for them, with
 * one-tap Confirm and Decline links (`Alert`). Sent from the change itself,
 * never from a screen, as an order's emails are, and never thrown: a booking
 * whose email could not go says so in its history. The customer's are worded
 * as Settings → Email → Emails has them (`Mail\Emails`), as the shop's are.
 */
final class BookingMail
{
    /** @param array<string, mixed> $booking from `Booking::find()` */
    public static function confirmed(array $booking, string $by): bool
    {
        return self::send($booking, 'booking-confirmed', 'that it is confirmed', $by);
    }

    /** A request staff declined. @param array<string, mixed> $booking */
    public static function declined(array $booking, string $by): bool
    {
        return self::send($booking, 'booking-declined', 'that it is declined', $by);
    }

    /** A booking staff cancelled. @param array<string, mixed> $booking */
    public static function cancelled(array $booking, string $by): bool
    {
        return self::send($booking, 'booking-cancelled', 'that it is cancelled', $by);
    }

    /** Before it, at the time Settings → Bookings says. @param array<string, mixed> $booking */
    public static function reminder(array $booking): bool
    {
        return self::send($booking, 'booking-reminder', 'a reminder of it', 'Bookings');
    }

    /** After it, when Settings → Bookings sends one, with the review link when there is one. @param array<string, mixed> $booking */
    public static function thanks(array $booking, string $review): bool
    {
        return self::send($booking, 'booking-thanks', 'thanks for coming', 'Bookings', $review);
    }

    /**
     * One of a booking's emails to its customer as it is sent, worded as
     * Settings → Email → Emails has it (`Mail\Emails`): what was booked, when
     * and for how many, its page (Add to calendar is there), and after a
     * thank-you the review link when there is one; signed with the site's name.
     *
     * @param array<string, mixed> $booking
     * @return array{subject: string, heading: string, text: string}
     */
    public static function compose(string $key, array $booking, string $review = ''): array
    {
        $pageLine = match ($key) {
            'booking-confirmed', 'booking-reminder' => 'Its page, where you can add it to your calendar:',
            'booking-declined', 'booking-cancelled' => 'Its page:',
            'booking-thanks'                        => null,
            default                                 => throw new \InvalidArgumentException('Not one of a booking\'s emails: ' . $key),
        };
        $party  = (int) $booking['party'];
        $middle = (string) $booking['title'] . "\n"
                . Book::when(['day' => (string) $booking['day'], 'starts_at' => (string) $booking['starts_at']]) . ', for ' . $party . ($party === 1 ? ' person' : ' people')
                . ($pageLine !== null ? "\n\n" . $pageLine . "\n" . Booking::pageUrl($booking) : '')
                . ($pageLine === null && $review !== '' ? "\n\n" . 'If you have a moment, a review helps others find us:' . "\n" . $review : '');
        $site   = (string) (Head::globalTokens()['site_name'] ?? '');
        $name   = trim((string) $booking['name']);
        $filled = Emails::fill($key, ['site' => $site, 'name' => $name, 'first name' => Emails::firstName($name), 'offering' => (string) $booking['title'],
            'date' => Schedule::dayName((string) $booking['day']), 'time' => Schedule::timeName((string) $booking['starts_at'])]);

        return ['subject' => $filled['subject'], 'heading' => $filled['heading'], 'text' => Emails::text($filled, $middle, $site)];
    }

    /**
     * A request told to staff at `$to`: who, when, what they answered, and
     * the one-tap links, with its screen. Replies go to the customer.
     *
     * @param array<string, mixed> $booking
     */
    public static function alert(array $booking, string $to, string $confirmUrl, string $declineUrl): bool
    {
        $when    = Book::when(['day' => (string) $booking['day'], 'starts_at' => (string) $booking['starts_at']]);
        $party   = (int) $booking['party'];
        $site    = (string) (Head::globalTokens()['site_name'] ?? '');
        $name    = trim((string) $booking['name']) !== '' ? trim((string) $booking['name']) : 'Booking #' . (int) $booking['id'];
        $answers = json_decode((string) ($booking['answers'] ?? ''), true);
        $lines   = [];
        foreach (is_array($answers) ? $answers : [] as $answer) {
            if (is_array($answer)) {
                $lines[] = (string) ($answer['label'] ?? '') . ': ' . (string) ($answer['value'] ?? '');
            }
        }
        $body = 'A booking request waits for you to confirm or decline it.' . "\n\n"
              . (string) $booking['title'] . "\n"
              . $when . ', for ' . $party . ($party === 1 ? ' person' : ' people') . "\n"
              . $name . "\n"
              . implode(' · ', array_filter([trim((string) $booking['email']), trim((string) $booking['phone'])])) . "\n"
              . ($lines !== [] ? "\n" . implode("\n", $lines) . "\n" : '')
              . "\n" . 'Confirm it: ' . $confirmUrl . "\n"
              . 'Decline it: ' . $declineUrl . "\n"
              . 'Each link asks before it does anything, works for 72 hours, and stops working once the booking changes.' . "\n\n"
              . 'Its screen:' . "\n" . Url::admin('bookings/' . (int) $booking['id']) . "\n";
        $email = trim((string) $booking['email']);
        $sent  = Mailer::send([$to], ($site !== '' ? $site . ' — ' : '') . 'booking request: ' . (string) $booking['title'] . ', ' . $when . ', ' . $name, $body,
            filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? ['reply_to' => $email, 'reply_to_name' => $name] : []);
        Booking::log((int) $booking['id'], $sent ? 'Emailed staff at ' . $to . ' to confirm or decline it.'
            : 'The email asking staff at ' . $to . ' to confirm or decline it could not be sent. Check Settings → Email.', 'Bookings');

        return $sent;
    }

    /**
     * An email to a booking's customer (`compose()`); its history says
     * whether it went.
     *
     * @param array<string, mixed> $booking
     */
    private static function send(array $booking, string $key, string $said, string $by, string $review = ''): bool
    {
        $email = trim((string) $booking['email']);
        if ($email === '') {
            return false;
        }
        $mail = self::compose($key, $booking, $review);
        $sent = Mailer::send([$email], $mail['subject'], $mail['text'], ['reply_to' => Mailer::adminAddress(), 'heading' => $mail['heading']]);
        Booking::log((int) $booking['id'], $sent ? 'Emailed ' . $email . ' ' . $said . '.' : 'The email telling ' . $email . ' ' . $said . ' could not be sent. Check Settings → Email.', $by);

        return $sent;
    }
}
