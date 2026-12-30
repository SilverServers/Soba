<?php

declare(strict_types=1);

namespace Cms\Mail;

use Cms\Models\Option;

/**
 * THE EMAILS A CUSTOMER OR A MEMBER GETS, AND WHAT EACH SAYS (Settings →
 * Email → Emails). Each is worded in four parts staff can change: its
 * subject, a heading over it, its opening words and its closing words, with
 * {words} filled in as it is sent. Between the opening and the closing is
 * what the email is for, which the CMS writes from what happened: the link
 * and how long it works, the receipt's lines, the booking's time, the note
 * staff wrote. So no wording can lose it. The signature stays the business's.
 *
 * ── THE CMS'S WORDING, UNTIL STAFF WRITE THEIR OWN ─────────────────────────
 * As the shop's and the theme's words are (`Commerce\Words`, `Site\Words`):
 * the wording each email has always had lives here, and an option holds only
 * what staff wrote (`email_{key}_{part}`); a part left blank is the CMS's,
 * so an install nobody has worded sends what it always sent, and Put back
 * is deleting the four. No email has a heading until it is given one.
 *
 * ── A WORD WITH NOTHING TO FILL IT ─────────────────────────────────────────
 * goes, with the space and a comma before it: "Hello {name}," to someone
 * who gave no name is "Hello,", as the emails always wrote it.
 *
 * Staff emails (a new order, a booking to confirm, a low stock, a sign-in
 * code) keep their own words: this is what customers and members read.
 */
final class Emails
{
    /** The parts staff word, in the order the screen asks for them. */
    public const PARTS = ['subject', 'heading', 'opening', 'closing'];

    public const MOST_LINE = 200;
    public const MOST_TEXT = 5000;

    /** What each word means, as the screen lists them. */
    public const WORDS = [
        'site'         => 'the Site title',
        'name'         => 'their name, as they gave it',
        'first name'   => 'the first word of their name',
        'order number' => 'the order\'s number, as its screen shows it',
        'total'        => 'the order\'s total',
        'next step'    => 'what happens next: the order made ready to send or to collect, or a thank-you when there is nothing to deliver',
        'progress'     => 'is on its way, has been collected or is complete, as the order was delivered',
        'refund'       => 'the amount refunded',
        'pay by'       => 'when the order is cancelled unless it is paid',
        'new address'  => 'the account\'s new email address',
        'course'       => 'the course\'s title',
        'offering'     => 'what was booked',
        'date'         => 'the booking\'s day',
        'time'         => 'the booking\'s start time',
        'rental'       => 'the rental\'s number',
        'pickup'       => 'the rental\'s pickup day',
        'return'       => 'the rental\'s return day',
        'due by'       => 'the time it is due back on its return day, as by 4:30 PM; nothing on a day with no time',
        'ticket'         => 'the ticket\'s number, as #482913',
        'ticket subject' => 'the ticket\'s subject',
        'replier'        => 'the name of whoever replied',
    ];

    /** The groups Settings → Email lists them in, in order, each its section's title (its mark: `Ui\Sections`, emails-{group}). */
    public const GROUPS = [
        'shop'     => 'Shop emails',
        'members'  => 'Member emails',
        'courses'  => 'Course emails',
        'bookings' => 'Booking emails',
        'rentals'  => 'Rental emails',
        'tickets'  => 'Ticket emails',
    ];

    /**
     * Each email: its group, its name, who gets it and when, its words, and
     * the CMS's wording of its four parts. `switch`: the setting that turns
     * it off, and the screen that has it.
     */
    public const LIST = [
        'order-received' => [
            'group' => 'shop', 'label' => 'Order received',
            'when'  => 'To the customer as an order is placed, with how to pay when it is not paid yet; and when the shop sends it again. An order of rentals alone, or of bookings alone, sends theirs instead.',
            'words' => ['site', 'name', 'first name', 'order number', 'total'],
            'subject' => '{site} — order {order number}', 'heading' => '',
            'opening' => 'Thank you for your order.', 'closing' => '',
        ],
        'order-paid' => [
            'group' => 'shop', 'label' => 'Payment received',
            'when'  => 'To the customer when an order is paid, however it is paid. An order of rentals alone, or of bookings alone, sends theirs instead.',
            'words' => ['site', 'name', 'first name', 'order number', 'total', 'next step'],
            'switch' => ['commerce_mail_paid', 'settings/commerce', 'Settings → Shop'],
            'subject' => '{site} — order {order number}: payment received', 'heading' => '',
            'opening' => 'Your payment for order {order number} has arrived. {next step}', 'closing' => '',
        ],
        'order-sent' => [
            'group' => 'shop', 'label' => 'Order sent or complete',
            'when'  => 'To the customer when an order is marked complete: on its way, with its tracking; collected; or complete. Not for an order of rentals alone, or of bookings alone.',
            'words' => ['site', 'name', 'first name', 'order number', 'total', 'progress'],
            'switch' => ['commerce_mail_sent', 'settings/commerce', 'Settings → Shop'],
            'subject' => '{site} — order {order number} {progress}', 'heading' => '',
            'opening' => 'Order {order number} {progress}.', 'closing' => 'Thank you.',
        ],
        'order-refunded' => [
            'group' => 'shop', 'label' => 'Refund',
            'when'  => 'To the customer when a refund is recorded on their order.',
            'words' => ['site', 'name', 'first name', 'order number', 'total', 'refund'],
            'switch' => ['commerce_mail_refunded', 'settings/commerce', 'Settings → Shop'],
            'subject' => '{site} — order {order number}: {refund} refunded', 'heading' => '',
            'opening' => 'We have refunded {refund} for order {order number}.', 'closing' => '',
        ],
        'order-note' => [
            'group' => 'shop', 'label' => 'A note about an order',
            'when'  => 'To the customer when a note is written to them on their order, the note first.',
            'words' => ['site', 'name', 'first name', 'order number', 'total'],
            'subject' => '{site} — a note about order {order number}', 'heading' => '',
            'opening' => '', 'closing' => '',
        ],
        'order-reminder' => [
            'group' => 'shop', 'label' => 'Reminder to pay',
            'when'  => 'To the customer of an order still waiting for its payment, before it is cancelled.',
            'words' => ['site', 'name', 'first name', 'order number', 'total', 'pay by'],
            'subject' => '{site} — order {order number} is waiting for payment', 'heading' => '',
            'opening' => 'Order {order number} is still waiting for its payment. If none arrives by {pay by}, it will be cancelled and its items put back on sale.',
            'closing' => '',
        ],
        'order-payment-failed' => [
            'group' => 'shop', 'label' => 'Card payment did not go through',
            'when'  => 'To the customer when a card payment that Stripe was still confirming does not go through, with the link to pay again.',
            'words' => ['site', 'name', 'first name', 'order number', 'total'],
            'subject' => '{site} — order {order number}: the payment did not go through', 'heading' => '',
            'opening' => 'Your payment of {total} for order {order number} did not go through, so the order is still waiting for it. You can pay again from the order\'s page.',
            'closing' => '',
        ],
        'customer-link' => [
            'group' => 'shop', 'label' => 'Link to past orders',
            'when'  => 'To someone who has ordered and asks to see their orders, with a link to sign in.',
            'words' => ['site'],
            'subject' => '{site} — your link to sign in', 'heading' => '',
            'opening' => 'Follow this link to see your orders with {site}:',
            'closing' => 'If you did not ask for it, you can ignore this email: nobody can sign in without it.',
        ],
        'member-welcome' => [
            'group' => 'members', 'label' => 'Welcome',
            'when'  => 'To a visitor who makes an account, with a link to confirm their address.',
            'words' => ['site', 'name', 'first name'],
            'subject' => 'Welcome to {site}', 'heading' => '',
            'opening' => "Welcome to {site}, {name}.\n\nYour account is ready, and you are signed in. Please confirm this is your email address:",
            'closing' => 'Confirming shows you, in your account, anything you bought with this address before you joined.',
        ],
        'member-first-password' => [
            'group' => 'members', 'label' => 'Account made for them',
            'when'  => 'To a member added in the admin, with a link to choose their first password.',
            'words' => ['site', 'name', 'first name'],
            'subject' => '{site}: your account is ready', 'heading' => '',
            'opening' => "Hello {name},\n\nAn account with {site} is ready for you. Choose your password here to sign in:",
            'closing' => '',
        ],
        'member-confirm' => [
            'group' => 'members', 'label' => 'Confirm a new address',
            'when'  => 'To a member at the address they changed to, with a link to confirm it.',
            'words' => ['site', 'name', 'first name'],
            'subject' => '{site}: confirm your new email address', 'heading' => '',
            'opening' => 'Please confirm this is the new email address for your account with {site}:', 'closing' => '',
        ],
        'member-address-changed' => [
            'group' => 'members', 'label' => 'Address changed',
            'when'  => 'To a member\'s old address when their account\'s address changes.',
            'words' => ['site', 'name', 'first name', 'new address'],
            'subject' => '{site}: your account\'s email address changed', 'heading' => '',
            'opening' => 'The email address of your account with {site} has been changed to {new address}.',
            'closing' => 'If you did not change it, please reply to this email.',
        ],
        'member-reset' => [
            'group' => 'members', 'label' => 'Choose a new password',
            'when'  => 'To a member who asks to reset their password, with a link to choose a new one.',
            'words' => ['site', 'name', 'first name'],
            'subject' => '{site}: choose a new password', 'heading' => '',
            'opening' => 'Follow this link to choose a new password for your account with {site}:',
            'closing' => 'If you did not ask for it, you can ignore this email: your password stays as it is.',
        ],
        'member-locked' => [
            'group' => 'members', 'label' => 'Too many wrong passwords',
            'when'  => 'To a member when wrong passwords for their account pause signing in, with a link to choose a new one.',
            'words' => ['site', 'name', 'first name'],
            'subject' => '{site}: too many wrong passwords for your account', 'heading' => '',
            'opening' => "Someone has typed a wrong password for your account with {site} too many times, so signing in is paused for a while, except from places you have signed in from before.\n\nIf it was you, choose a new password here and you can sign in at once:",
            'closing' => 'If it was not, your password has not been guessed, and you can ignore this email.',
        ],
        'course-open' => [
            'group' => 'courses', 'label' => 'Course opened',
            'when'  => 'To a member when a course is opened to them: bought, free, or given in the admin with Email them ticked.',
            'words' => ['site', 'name', 'first name', 'course'],
            'subject' => '{site}: {course} is open to you', 'heading' => '',
            'opening' => "Hello {name},\n\nYou can open {course} now, signed in with this address:", 'closing' => '',
        ],
        'booking-requested' => [
            'group' => 'bookings', 'label' => 'Booking request received',
            'when'  => 'To the customer as they send a booking that waits to be confirmed, with how to pay for it. An order with anything else in it sends Order received instead.',
            'words' => ['site', 'name', 'first name', 'offering', 'date', 'time'],
            'subject' => '{site} — booking request received: {offering}, {date}, {time}', 'heading' => '',
            'opening' => 'Thank you: we have your booking request.', 'closing' => '',
        ],
        'booking-confirmed' => [
            'group' => 'bookings', 'label' => 'Booking confirmed',
            'when'  => 'To the customer when their booking is confirmed: paid for, or confirmed in the admin.',
            'words' => ['site', 'name', 'first name', 'offering', 'date', 'time'],
            'subject' => '{site} — booking confirmed: {offering}, {date}, {time}', 'heading' => '',
            'opening' => 'Your booking is confirmed.', 'closing' => '',
        ],
        'booking-paid' => [
            'group' => 'bookings', 'label' => 'Booking paid',
            'when'  => 'To the customer when a booking already confirmed is paid, as a receipt.',
            'words' => ['site', 'name', 'first name', 'offering', 'date', 'time'],
            'switch' => ['commerce_mail_paid', 'settings/commerce', 'Settings → Shop'],
            'subject' => '{site} — payment received: {offering}, {date}, {time}', 'heading' => '',
            'opening' => 'Thank you: we have your payment.', 'closing' => '',
        ],
        'booking-declined' => [
            'group' => 'bookings', 'label' => 'Booking declined',
            'when'  => 'To the customer when their request is declined with Email them ticked.',
            'words' => ['site', 'name', 'first name', 'offering', 'date', 'time'],
            'subject' => '{site} — booking declined: {offering}, {date}, {time}', 'heading' => '',
            'opening' => 'We are sorry: we cannot take this booking.', 'closing' => '',
        ],
        'booking-cancelled' => [
            'group' => 'bookings', 'label' => 'Booking cancelled',
            'when'  => 'To the customer when their booking is cancelled with Email them ticked.',
            'words' => ['site', 'name', 'first name', 'offering', 'date', 'time'],
            'subject' => '{site} — booking cancelled: {offering}, {date}, {time}', 'heading' => '',
            'opening' => 'Your booking is cancelled.', 'closing' => '',
        ],
        'booking-reminder' => [
            'group' => 'bookings', 'label' => 'Reminder',
            'when'  => 'To the customer before a confirmed booking, when Settings → Bookings sends one.',
            'words' => ['site', 'name', 'first name', 'offering', 'date', 'time'],
            'switch' => ['booking_reminder_days', 'settings/bookings', 'Settings → Bookings'],
            'subject' => '{site} — your booking: {offering}, {date}, {time}', 'heading' => '',
            'opening' => 'A reminder of your booking.', 'closing' => '',
        ],
        'booking-thanks' => [
            'group' => 'bookings', 'label' => 'Thank you',
            'when'  => 'To the customer the day after a booking that took place, when Settings → Bookings sends one, with the review link.',
            'words' => ['site', 'name', 'first name', 'offering', 'date', 'time'],
            'switch' => ['booking_thanks_days', 'settings/bookings', 'Settings → Bookings'],
            'subject' => '{site} — thank you: {offering}, {date}, {time}', 'heading' => '',
            'opening' => 'Thank you for coming.', 'closing' => '',
        ],
        'rental-confirmed' => [
            'group' => 'rentals', 'label' => 'Rental confirmed',
            'when'  => 'To the renter when a rental paid online is confirmed, with their signed copies.',
            'words' => ['site', 'name', 'first name', 'rental', 'pickup', 'return', 'due by'],
            'subject' => '{site} — rental {rental} confirmed: {pickup} to {return}', 'heading' => '',
            'opening' => 'Your rental is confirmed.', 'closing' => '',
        ],
        'rental-request-received' => [
            'group' => 'rentals', 'label' => 'Reservation request received',
            'when'  => 'To the renter as they send a reservation request, with their signed copies.',
            'words' => ['site', 'name', 'first name', 'rental', 'pickup', 'return', 'due by'],
            'subject' => '{site} — reservation request {rental} received', 'heading' => '',
            'opening' => 'Thank you: we have your reservation request.', 'closing' => '',
        ],
        'rental-request-confirmed' => [
            'group' => 'rentals', 'label' => 'Reservation confirmed',
            'when'  => 'To the renter when their reservation request is confirmed.',
            'words' => ['site', 'name', 'first name', 'rental', 'pickup', 'return', 'due by'],
            'subject' => '{site} — reservation {rental} confirmed: {pickup} to {return}', 'heading' => '',
            'opening' => 'Your reservation is confirmed.', 'closing' => '',
        ],
        'rental-request-declined' => [
            'group' => 'rentals', 'label' => 'Reservation declined',
            'when'  => 'To the renter when their reservation request is declined.',
            'words' => ['site', 'name', 'first name', 'rental', 'pickup', 'return', 'due by'],
            'subject' => '{site} — reservation {rental} declined', 'heading' => '',
            'opening' => 'We are sorry: we cannot take this reservation.', 'closing' => '',
        ],
        'rental-paid' => [
            'group' => 'rentals', 'label' => 'Rental paid',
            'when'  => 'To the renter when the fee of a reservation is paid, as at the counter: a receipt.',
            'words' => ['site', 'name', 'first name', 'rental', 'pickup', 'return', 'due by'],
            'switch' => ['commerce_mail_paid', 'settings/commerce', 'Settings → Shop'],
            'subject' => '{site} — rental {rental}: payment received', 'heading' => '',
            'opening' => 'Thank you: we have your payment.', 'closing' => '',
        ],
        'rental-moved' => [
            'group' => 'rentals', 'label' => 'Rental moved',
            'when'  => 'To the renter when their rental is moved to other days, unless Email the renter is unticked.',
            'words' => ['site', 'name', 'first name', 'rental', 'pickup', 'return', 'due by'],
            'subject' => '{site} — rental {rental} moved: {pickup} to {return}', 'heading' => '',
            'opening' => 'Your rental has been moved to other days.', 'closing' => '',
        ],
        'rental-pickup-reminder' => [
            'group' => 'rentals', 'label' => 'Pickup reminder',
            'when'  => 'To the renter the day before pickup, with the link to approve the deposit and what to bring.',
            'words' => ['site', 'name', 'first name', 'rental', 'pickup', 'return', 'due by'],
            'subject' => '{site} — your rental {rental} starts tomorrow, {pickup}', 'heading' => '',
            'opening' => 'A reminder: your rental starts tomorrow.', 'closing' => '',
        ],
        'rental-return-reminder' => [
            'group' => 'rentals', 'label' => 'Return reminder',
            'when'  => 'To the renter the day a rental is due back.',
            'words' => ['site', 'name', 'first name', 'rental', 'pickup', 'return', 'due by'],
            'subject' => '{site} — rental {rental} is due back today {due by}', 'heading' => '',
            'opening' => 'A reminder: your rental is due back today {due by}.', 'closing' => '',
        ],
        'rental-deposit-released' => [
            'group' => 'rentals', 'label' => 'Deposit released',
            'when'  => 'To the renter when everything is back in good order and the deposit is released or given back.',
            'words' => ['site', 'name', 'first name', 'rental', 'pickup', 'return', 'due by'],
            'subject' => '{site} — rental {rental}: your deposit is released', 'heading' => '',
            'opening' => 'Thank you for bringing everything back.', 'closing' => '',
        ],
        'rental-deposit-kept' => [
            'group' => 'rentals', 'label' => 'Deposit kept for damage',
            'when'  => 'To the renter when part of the deposit is kept for damage, with the reason.',
            'words' => ['site', 'name', 'first name', 'rental', 'pickup', 'return', 'due by'],
            'subject' => '{site} — rental {rental}: part of your deposit was kept', 'heading' => '',
            'opening' => 'Some of what you rented came back damaged.', 'closing' => '',
        ],
        'rental-deposit-refunded' => [
            'group' => 'rentals', 'label' => 'Deposit refunded',
            'when'  => 'To the renter when a deposit charged at pickup is refunded.',
            'words' => ['site', 'name', 'first name', 'rental', 'pickup', 'return', 'due by'],
            'subject' => '{site} — rental {rental}: your deposit is refunded', 'heading' => '',
            'opening' => 'Thank you for bringing everything back.', 'closing' => '',
        ],
        'rental-signed' => [
            'group' => 'rentals', 'label' => 'Signed copies',
            'when'  => 'To the renter when documents are signed at the counter, or on their rental\'s page after it is moved, with the signed copies.',
            'words' => ['site', 'name', 'first name', 'rental', 'pickup', 'return', 'due by'],
            'subject' => '{site} — rental {rental}: your signed copies', 'heading' => '',
            'opening' => 'Here are the documents you signed.', 'closing' => '',
        ],
        'rental-delivery-fee' => [
            'group' => 'rentals', 'label' => 'Delivery fee',
            'when'  => 'To the renter when the fee for a delivery is quoted, or changed.',
            'words' => ['site', 'name', 'first name', 'rental', 'pickup', 'return', 'due by'],
            'subject' => '{site} — rental {rental}: the fee for your delivery', 'heading' => '',
            'opening' => 'Here is the fee for your delivery.', 'closing' => '',
        ],
        'rental-agreement' => [
            'group' => 'rentals', 'label' => 'Rental agreement',
            'when'  => 'To the renter at check-out, with the rental agreement, and again when everything is back, with the readings back added.',
            'words' => ['site', 'name', 'first name', 'rental', 'pickup', 'return', 'due by'],
            'subject' => '{site} — rental {rental}: your rental agreement', 'heading' => '',
            'opening' => 'Here is your rental agreement.', 'closing' => '',
        ],
        'rental-charges' => [
            'group' => 'rentals', 'label' => 'Charges at return',
            'when'  => 'To the renter when the charges at a rental\'s return are settled: each charge, what the deposit covered and what is owed, with the rental agreement attached.',
            'words' => ['site', 'name', 'first name', 'rental', 'pickup', 'return', 'due by'],
            'subject' => '{site} — rental {rental}: what was charged at its return', 'heading' => '',
            'opening' => 'Everything is back. Here is what was charged at its return.', 'closing' => '',
        ],
        // THE SUBJECT KEEPS THE TICKET'S [#number]: one worded without it is
        // sent with it in front (`Tickets\TicketMail`), since the mailbox
        // reader knows a reply whose thread was lost by it.
        'ticket-opened' => [
            'group' => 'tickets', 'label' => 'Ticket opened',
            'when'  => 'To the customer as their ticket is opened by a form, or in the admin when Email them the ticket\'s link is ticked.',
            'words' => ['site', 'name', 'first name', 'ticket', 'ticket subject'],
            'subject' => '[{ticket}] {ticket subject}', 'heading' => '',
            'opening' => 'Thank you. Ticket {ticket} is open, and our answers will come to this address and to its page.', 'closing' => '',
        ],
        'ticket-reply' => [
            'group' => 'tickets', 'label' => 'A reply on a ticket',
            'when'  => 'To the customer when a reply is sent on their ticket in the admin.',
            'words' => ['site', 'name', 'first name', 'ticket', 'ticket subject', 'replier'],
            'subject' => 'Re: [{ticket}] {ticket subject}', 'heading' => '',
            'opening' => '', 'closing' => '',
        ],
        'ticket-links' => [
            'group' => 'tickets', 'label' => 'Their tickets\' links',
            'when'  => 'To an address that asked for its tickets on the ticket pages, when there are any under it.',
            'words' => ['site', 'name', 'first name'],
            'subject' => '{site} — your tickets', 'heading' => '',
            'opening' => 'Here are the links to your tickets.', 'closing' => '',
        ],
    ];

    /** What the CMS writes between each email's opening and closing, as its screen says it. */
    public const MIDDLES = [
        'order-received'         => 'the order\'s lines and totals, how to pay it or that it is paid, where it goes and the customer\'s notes',
        'order-paid'             => 'the order\'s lines and totals and where it goes',
        'order-sent'             => 'the tracking when there is some, then the order\'s lines and totals and where it goes',
        'order-refunded'         => 'what was refunded, the tax in it and the reason, then the order\'s number and date',
        'order-note'             => 'the note written to them, then the order\'s lines and totals and where it goes',
        'order-reminder'         => 'how to pay, then the order\'s lines and totals and where it goes',
        'customer-link'          => 'the link, and how long it works',
        'member-welcome'         => 'the link to confirm the address, and how long it works',
        'member-first-password'  => 'the link to choose a password, and how long it works',
        'member-confirm'         => 'the link to confirm the address, and how long it works',
        'member-address-changed' => '',
        'member-reset'           => 'the link to choose a new password, and how long it works',
        'member-locked'          => 'the link to choose a new password',
        'course-open'            => 'the course\'s address',
        'booking-requested'      => 'what was asked for, when and for how many, its page, that it will be confirmed by email, what it comes to and how to pay',
        'booking-confirmed'      => 'what was booked, when and for how many, its page, and what it comes to and how it is paid',
        'booking-paid'           => 'what was booked, when and for how many, its page, and what was paid and how',
        'booking-declined'       => 'what was booked, when and for how many, and its page',
        'booking-cancelled'      => 'what was booked, when and for how many, and its page',
        'booking-reminder'       => 'what was booked, when and for how many, and its page',
        'booking-thanks'         => 'what was booked and when, and the review link when Settings → Bookings has one',
        'rental-confirmed'         => 'what is rented and for which days, what was paid and how, then the pickup or delivery, the deposit and the return, and the rental\'s page',
        'rental-request-received'  => 'what is asked for and for which days, what it is estimated to come to, that nothing has been charged, and the rental\'s page',
        'rental-request-confirmed' => 'what is rented and for which days, what it comes to and how it is paid, then the pickup or delivery, the deposit and the return, and the rental\'s page',
        'rental-paid'              => 'what is rented and for which days, what was paid and how, and the rental\'s page',
        'rental-request-declined'  => 'what was asked for and for which days, why when a reason is given, and the rental\'s page',
        'rental-moved'             => 'what is rented and for which days, the days it had, then the pickup or delivery, the deposit and the return, what to sign again, and the rental\'s page',
        'rental-pickup-reminder'   => 'what is rented and for which days, what it comes to when it is not paid yet, the pickup, the deposit and the link to approve it, and the rental\'s page',
        'rental-return-reminder'   => 'what is rented, that it is due back today and by when, and the rental\'s page',
        'rental-deposit-released'  => 'what was rented, that the deposit was released, and the rental\'s page',
        'rental-deposit-kept'      => 'what was rented, how much of the deposit was kept and why, and the rental\'s page',
        'rental-deposit-refunded'  => 'what was rented, that the deposit was refunded, and the rental\'s page',
        'rental-signed'            => 'what is rented, that the signed copies are attached, and the rental\'s page',
        'rental-delivery-fee'      => 'what is rented and for which days, the delivery\'s day and address, its fee and how it is paid, and the rental\'s page',
        'rental-agreement'         => 'what is rented and for which days, that the agreement is attached and when it is due back, or that everything is back, and the rental\'s page',
        'rental-charges'           => 'what was rented, each charge at its return, waived or not, the total, what the deposit covered and what is owed, that the agreement is attached, and the rental\'s page',
        'ticket-opened'            => 'the ticket\'s page, then the message they sent and its files',
        'ticket-reply'             => 'the reply and its files, then the ticket\'s page',
        'ticket-links'             => 'each ticket under the address: its number, subject, status and page',
    ];

    /** @var array<string, array<string, string>> wording being tried, not saved, by email (`trying()`) */
    private static array $trying = [];

    /** Whether the site has what a group's emails are for, as the admin's menu shows its screens. */
    public static function groupShown(string $group): bool
    {
        return match ($group) {
            'shop'     => \Cms\ContentType\Registry::withArchetype('product') !== [] && \Cms\Helpers\Modules::enabled('commerce'),
            'members'  => \Cms\Members\Member::inUse(),
            'courses'  => \Cms\Content\Courses::courseTypes() !== [],
            'bookings' => \Cms\Bookings\Offering::types() !== [],
            'rentals'  => \Cms\Rentals\Item::types() !== [],
            'tickets'  => \Cms\Tickets\Tickets::inUse(),
            default    => false,
        };
    }

    /** The emails this site sends, by group, each group the site has. @return array<string, list<string>> */
    public static function shown(): array
    {
        $out = [];
        foreach (self::GROUPS as $group => $_) {
            if (self::groupShown($group)) {
                $out[$group] = array_keys(array_filter(self::LIST, static fn (array $e): bool => $e['group'] === $group));
            }
        }

        return $out;
    }

    /** Whether an email is one of these. */
    public static function exists(string $key): bool
    {
        return isset(self::LIST[$key]);
    }

    /**
     * Whether its setting has it off, when it has one: the reminder and the
     * thank-you are off when Settings → Bookings sends none.
     */
    public static function isOff(string $key): bool
    {
        $switch = self::LIST[$key]['switch'] ?? null;
        if ($switch === null) {
            return false;
        }

        return match ($switch[0]) {
            \Cms\Bookings\Reminders::DAYS_KEY        => \Cms\Bookings\Reminders::settings()['days'] === 0,
            \Cms\Bookings\Reminders::THANKS_DAYS_KEY => \Cms\Bookings\Reminders::settings()['thanks_days'] === 0,
            default                                  => (Option::get($switch[0]) ?? '1') !== '1',
        };
    }

    /** What staff wrote for an email, part by part; '' where they wrote nothing. @return array<string, string> */
    public static function own(string $key): array
    {
        $keys = [];
        foreach (self::PARTS as $part) {
            $keys['email_' . $key . '_' . $part] = '';
        }
        $got = Option::getMany($keys);
        $out = [];
        foreach (self::PARTS as $part) {
            $out[$part] = (string) ($got['email_' . $key . '_' . $part] ?? '');
        }

        return $out;
    }

    /** Whether staff have worded it. */
    public static function edited(string $key): bool
    {
        return array_filter(self::own($key), static fn (string $v): bool => trim($v) !== '') !== [];
    }

    /**
     * Its wording as it sends: staff's own part by part, else the CMS's; or,
     * while it is being tried (`trying()`), as it was typed.
     *
     * @return array<string, string>
     */
    public static function wording(string $key): array
    {
        $own = self::$trying[$key] ?? self::own($key);
        $out = [];
        foreach (self::PARTS as $part) {
            $text       = str_replace(["\r\n", "\r"], "\n", (string) ($own[$part] ?? ''));
            $out[$part] = trim($text) !== '' ? $text : (string) (self::LIST[$key][$part] ?? '');
        }

        return $out;
    }

    /**
     * What `$fn` returns while an email is worded as typed, not saved: its
     * preview, written by its own sender as a real one is.
     *
     * @param array<string, string> $typed
     */
    public static function trying(string $key, array $typed, callable $fn): mixed
    {
        self::$trying[$key] = $typed;
        try {
            return $fn();
        } finally {
            unset(self::$trying[$key]);
        }
    }

    /**
     * Its four parts with their words filled in, from what happened.
     *
     * @param array<string, string>      $values word => what fills it
     * @param array<string, string>|null $wording the wording to fill, else as it sends
     * @return array{subject: string, heading: string, opening: string, closing: string}
     */
    public static function fill(string $key, array $values, ?array $wording = null): array
    {
        $wording ??= self::wording($key);
        $out = [];
        foreach (self::PARTS as $part) {
            $out[$part] = self::words((string) ($wording[$part] ?? ''), $values);
        }

        return $out;
    }

    /**
     * An email's text: its opening, what the CMS writes for it, its closing
     * and the signature, a blank line between each.
     *
     * @param array{opening: string, closing: string} $filled
     */
    public static function text(array $filled, string $middle, string $signature): string
    {
        $parts = array_filter([trim($filled['opening'], "\n"), trim($middle, "\n"), trim($filled['closing'], "\n"), trim($signature, "\n")],
            static fn (string $p): bool => trim($p) !== '');

        return implode("\n\n", $parts) . "\n";
    }

    /**
     * A text's words filled in, in one pass, so what fills a word (a name
     * someone typed) is never read for words itself; a word with nothing to
     * fill it goes, with the space and a comma before it.
     *
     * @param array<string, string> $values
     */
    public static function words(string $text, array $values): string
    {
        return (string) preg_replace_callback('/(,? ?)\{([^{}\n]{1,40})\}/u', static function (array $m) use ($values): string {
            if (!array_key_exists($m[2], $values)) {
                return $m[0];
            }
            $value = (string) $values[$m[2]];

            return $value === '' ? '' : $m[1] . $value;
        }, $text);
    }

    /** The words a text holds that this email does not have. @return list<string> */
    public static function unknown(string $key, string $text): array
    {
        preg_match_all('/\{([^{}\n]{1,40})\}/u', $text, $m);
        $known = self::LIST[$key]['words'] ?? [];

        return array_values(array_unique(array_filter($m[1], static fn (string $w): bool => !in_array($w, $known, true))));
    }

    /**
     * What is wrong with wording as typed, in words; [] when nothing is.
     *
     * @param array<string, string> $typed part => text
     * @return list<string>
     */
    public static function problems(string $key, array $typed): array
    {
        $out   = [];
        $names = ['subject' => 'The subject', 'heading' => 'The heading', 'opening' => 'The opening', 'closing' => 'The closing'];
        foreach (self::PARTS as $part) {
            $text = (string) ($typed[$part] ?? '');
            $line = in_array($part, ['subject', 'heading'], true);
            if ($line && preg_match('/[\r\n]/', $text) === 1) {
                $out[] = $names[$part] . ' is one line.';
            }
            if (mb_strlen($text) > ($line ? self::MOST_LINE : self::MOST_TEXT)) {
                $out[] = $names[$part] . ' is longer than ' . number_format($line ? self::MOST_LINE : self::MOST_TEXT) . ' characters.';
            }
            foreach (self::unknown($key, $text) as $word) {
                $out[] = $names[$part] . ' has {' . $word . '}, which this email does not fill in. Its words: '
                    . implode(', ', array_map(static fn (string $w): string => '{' . $w . '}', self::LIST[$key]['words'])) . '.';
            }
        }

        return $out;
    }

    /**
     * Save staff's wording: each part as typed, or the CMS's when it is
     * blank or the same as the CMS's. Refused, nothing saved, when anything
     * is wrong; the problems, in words.
     *
     * @param array<string, string> $typed
     * @return list<string>
     */
    public static function save(string $key, array $typed): array
    {
        $problems = self::problems($key, $typed);
        if ($problems !== []) {
            return $problems;
        }
        foreach (self::PARTS as $part) {
            $text = str_replace(["\r\n", "\r"], "\n", (string) ($typed[$part] ?? ''));
            $text = in_array($part, ['subject', 'heading'], true) ? trim($text) : trim($text, "\n");
            if (trim($text) === '' || $text === (string) self::LIST[$key][$part]) {
                Option::delete('email_' . $key . '_' . $part);
            } else {
                Option::set('email_' . $key . '_' . $part, $text);
            }
        }

        return [];
    }

    /** Put back the CMS's wording. */
    public static function reset(string $key): void
    {
        foreach (self::PARTS as $part) {
            Option::delete('email_' . $key . '_' . $part);
        }
    }

    /** The first word of a name, as {first name} has it. */
    public static function firstName(string $name): string
    {
        $name = trim($name);

        return $name !== '' ? (string) preg_split('/\s+/u', $name)[0] : '';
    }
}
