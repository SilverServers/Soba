<?php

declare(strict_types=1);

namespace Cms\Controllers\Admin;

use Cms\Auth\Auth;
use Cms\Bookings\Booking;
use Cms\Bookings\Book;
use Cms\Bookings\Offering;
use Cms\Bookings\Schedule;
use Cms\Bookings\Staff;
use Cms\ContentType\Registry;
use Cms\Helpers\Dates;
use Cms\Helpers\Url;
use Cms\Models\Order;

/**
 * BOOKINGS → BOOKINGS — every booking, each one's screen, and a booking staff
 * make themselves (`Bookings\Staff`), for whoever runs the shop.
 *
 *   GET  /admin/bookings                  the list: words, status, offering, days; 50 a page
 *   GET  /admin/bookings/new              a booking staff make: a day, its times, the party
 *   POST /admin/bookings/new              booked, or refused naming each rule it breaks
 *   POST /admin/bookings/new/time         another time added for it, a one-off
 *   GET  /admin/bookings/{id}             a booking: its time, customer, answers, history
 *   POST /admin/bookings/{id}/confirm     a request confirmed, its customer emailed
 *   POST /admin/bookings/{id}/decline     a request declined, its customer told if ticked
 *   POST /admin/bookings/{id}/cancel      cancelled, its customer told if ticked
 *   POST /admin/bookings/{id}/restore     a cancelled one requested again, the rules asked
 *   POST /admin/bookings/{id}/change      moved, or its party changed, the rules asked
 *   POST /admin/bookings/{id}/mark        arrived, a no-show, or undone
 *   POST /admin/bookings/{id}/email       its confirmation sent again
 *   POST /admin/bookings/{id}/note        a note in its history
 *
 * The front controller checks every POST's token.
 */
class BookingController
{
    /** Who: the role that runs the shop (`Ui\AdminMenu::admits()`). */
    public const ROLE = Staff::ROLE;

    private const SAID = 'booking_said';

    public function index(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        Schedule::inStep();
        $offerings = Offering::all();
        $status    = (string) ($_GET['status'] ?? '');
        // FROM TODAY UNTIL SAID OTHERWISE: the list opens on what is coming,
        // and an emptied From box shows every booking, latest first.
        $filters = [
            'q'        => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 120),
            'status'   => isset(Booking::STATUSES[$status]) ? $status : '',
            'offering' => (int) ($_GET['offering'] ?? 0),
            'from'     => array_key_exists('from', $_GET) ? $this->day((string) $_GET['from']) : Dates::today(),
            'to'       => $this->day((string) ($_GET['to'] ?? '')),
        ];
        $page  = ctype_digit((string) ($_GET['page'] ?? '')) ? max(1, (int) $_GET['page']) : 1;
        $found = Booking::search($filters, $page);
        $pages = max(1, (int) ceil($found['total'] / Booking::PER_PAGE));
        if ($page > $pages) {
            $page  = $pages;
            $found = Booking::search($filters, $page);
        }
        $requested = Booking::requested();
        $pageTitle = 'Bookings';

        $this->render('list', compact('offerings', 'filters', 'found', 'page', 'pages', 'requested'));
    }

    // ── A booking staff make ─────────────────────────────────────────────────

    public function create(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $day = $this->day((string) ($_GET['day'] ?? '')) ?: Dates::today();
        $this->newForm($day, ['time' => (string) (int) ($_GET['time'] ?? 0), 'party' => '1', 'name' => '', 'email' => '', 'phone' => '',
            'status' => 'confirmed', 'tell' => '1'], [], null, null);
    }

    public function store(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $day   = $this->day((string) ($_POST['day'] ?? '')) ?: Dates::today();
        $typed = [
            'time'   => (string) (int) ($_POST['time'] ?? 0),
            'party'  => trim((string) ($_POST['party'] ?? '')),
            'name'   => trim((string) ($_POST['name'] ?? '')),
            'email'  => trim((string) ($_POST['email'] ?? '')),
            'phone'  => trim((string) ($_POST['phone'] ?? '')),
            'status' => (string) ($_POST['status'] ?? '') === 'requested' ? 'requested' : 'confirmed',
            'tell'   => !empty($_POST['tell']) ? '1' : '',
        ];
        $errors = [];
        if ((int) $typed['time'] < 1 || Book::time((int) $typed['time']) === null) {
            $errors['time'] = 'Choose a time.';
        }
        if (!ctype_digit($typed['party']) || (int) $typed['party'] < 1 || (int) $typed['party'] > Staff::MOST_PARTY) {
            $errors['party'] = 'Give how many people, from 1 to ' . Staff::MOST_PARTY . '.';
        }
        if ($typed['name'] === '') {
            $errors['name'] = 'Give the name it is booked under.';
        }
        if ($typed['email'] !== '' && filter_var($typed['email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'That is not an email address.';
        }
        if ($errors !== []) {
            $this->newForm($day, $typed, $errors, null, null);
            return;
        }
        $done = Staff::book((int) $typed['time'], (int) $typed['party'], ['name' => $typed['name'], 'email' => $typed['email'], 'phone' => $typed['phone']],
            $typed['status'] === 'confirmed', $typed['tell'] === '1', $this->who(), (string) ($_POST['anyway'] ?? ''));
        if ($done['id'] === null) {
            $this->newForm($day, $typed, [], $done, null);
            return;
        }
        $this->say('Booked.');
        $this->redirect(Url::admin('bookings/' . $done['id']));
    }

    /** Another time for the booking being made: a one-off time of an offering, on the day shown. */
    public function addTime(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $day   = $this->day((string) ($_POST['day'] ?? '')) ?: Dates::today();
        $other = ['offering_id' => (string) (int) ($_POST['offering_id'] ?? 0), 'at' => trim((string) ($_POST['at'] ?? ''))];
        $added = Schedule::addOneOff((int) $other['offering_id'], $day, $other['at'], 1);
        if (is_string($added)) {
            $this->newForm($day, ['time' => '0', 'party' => '1', 'name' => '', 'email' => '', 'phone' => '', 'status' => 'confirmed', 'tell' => '1'],
                [], null, ['typed' => $other, 'error' => $added]);
            return;
        }
        $this->redirect(Url::admin('bookings/new') . '?' . http_build_query(['day' => $day, 'time' => $added]));
    }

    /**
     * @param array<string, string>      $typed
     * @param array<string, string>      $errors  field => why
     * @param array<string, mixed>|null  $refused `Staff::book()`'s, when it broke a rule
     * @param array<string, mixed>|null  $other   the Another time form, when it was refused
     */
    private function newForm(string $day, array $typed, array $errors, ?array $refused, ?array $other): void
    {
        $times     = Staff::dayTimes($day);
        $offerings = array_values(array_filter(Offering::all(), [Offering::class, 'isScheduled']));
        $pageTitle = 'New booking';

        $this->render('new', compact('day', 'typed', 'errors', 'refused', 'other', 'times', 'offerings'));
    }

    // ── One booking ──────────────────────────────────────────────────────────

    public function show(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $this->screen($this->booking($vars), null);
    }

    /** GET /admin/bookings/{id}/documents/{sid} — one of its signed copies, as its PDF. */
    public function document(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $b         = $this->booking($vars);
        $signature = \Cms\Documents\Signing::find((int) ($vars['sid'] ?? 0));
        if ($signature === null || (int) $signature['booking_id'] !== (int) $b['id'] || ($bytes = \Cms\Documents\Signing::pdfBytes($signature)) === null) {
            http_response_code(404);
            require ROOT_PATH . '/admin/templates/404.php';
            exit;
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . \Cms\Documents\Signing::fileName($signature) . '"');
        \Cms\Http\Cache::noStore(true);
        echo $bytes;
    }

    public function confirm(array $vars = []): void
    {
        $b = $this->acting($vars);
        $this->done($b, Staff::confirm((int) $b['id'], $this->who()), 'Confirmed.');
    }

    public function decline(array $vars = []): void
    {
        $b = $this->acting($vars);
        $this->done($b, Staff::decline((int) $b['id'], $this->who(), !empty($_POST['tell'])), 'Declined.');
    }

    public function cancel(array $vars = []): void
    {
        $b = $this->acting($vars);
        $this->done($b, Staff::cancel((int) $b['id'], $this->who(), !empty($_POST['tell'])), 'Cancelled.');
    }

    public function email(array $vars = []): void
    {
        $b = $this->acting($vars);
        $this->done($b, Staff::resend((int) $b['id'], $this->who()), 'Emailed again.');
    }

    public function mark(array $vars = []): void
    {
        $b    = $this->acting($vars);
        $what = (string) ($_POST['what'] ?? '');
        $this->done($b, Staff::mark((int) $b['id'], $what, $this->who()), match ($what) {
            'arrived' => 'Marked arrived.',
            'no_show' => 'Marked a no-show.',
            default   => 'Undone.',
        });
    }

    public function note(array $vars = []): void
    {
        $b = $this->acting($vars);
        $this->done($b, Staff::note((int) $b['id'], (string) ($_POST['note'] ?? ''), $this->who()), 'Note added.');
    }

    public function restore(array $vars = []): void
    {
        $b    = $this->acting($vars);
        $done = Staff::restore((int) $b['id'], $this->who(), (string) ($_POST['anyway'] ?? ''));
        if (!$done['done']) {
            $this->screen($b, ['what' => 'restore', 'broken' => $done['broken'], 'token' => $done['token'], 'typed' => []]);
            return;
        }
        $this->done($b, null, 'Restored: requested again.');
    }

    public function change(array $vars = []): void
    {
        $b     = $this->acting($vars);
        $typed = ['time' => (string) (int) ($_POST['time'] ?? 0), 'party' => trim((string) ($_POST['party'] ?? '')),
                  'day' => $this->day((string) ($_POST['day'] ?? '')) ?: (string) $b['day']];
        $party = ctype_digit($typed['party']) ? (int) $typed['party'] : 0;
        $done  = Staff::change((int) $b['id'], (int) $typed['time'], $party, $this->who(), (string) ($_POST['anyway'] ?? ''));
        if (!$done['done']) {
            $this->screen($b, ['what' => 'change', 'broken' => $done['broken'], 'token' => $done['token'], 'typed' => $typed]);
            return;
        }
        $this->done($b, null, 'Saved.');
    }

    /**
     * The booking's screen; with a restore or a change refused, the rules it
     * broke, the token past them and the move form as typed.
     *
     * @param array<string, mixed>      $booking
     * @param array<string, mixed>|null $refused
     */
    private function screen(array $booking, ?array $refused): void
    {
        $id      = (int) $booking['id'];
        $history = Booking::history($id);
        $order   = $booking['order_id'] !== null ? Order::find((int) $booking['order_id']) : null;
        $said    = $this->takeSaid();
        // THE MOVE FORM'S DAY: the one asked for, else the booking's own.
        $moveDay   = $refused !== null && isset($refused['typed']['day']) ? (string) $refused['typed']['day']
                   : ($this->day((string) ($_GET['day'] ?? '')) ?: (string) $booking['day']);
        $moveTimes = in_array((string) $booking['status'], ['requested', 'confirmed'], true)
            ? Staff::dayTimes($moveDay, (int) $booking['offering_id'], $id) : [];
        $offering  = Offering::find((int) $booking['offering_id']);
        $type      = $offering !== null ? Registry::get((string) $offering['post_type']) : null;
        $editUrl   = $type !== null ? Url::admin($type['admin_slug'] . '/' . (int) $booking['offering_id'] . '/edit') : null;
        $pageTitle = (string) $booking['title'] . ', ' . Staff::when($booking);

        $this->render('show', compact('booking', 'history', 'order', 'said', 'refused', 'moveDay', 'moveTimes', 'editUrl'));
    }

    // ── Plumbing ─────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function booking(array $vars): array
    {
        $b = Booking::find((int) ($vars['id'] ?? 0));
        if ($b === null) {
            http_response_code(404);
            require ROOT_PATH . '/admin/templates/404.php';
            exit;
        }

        return $b;
    }

    /** @return array<string, mixed> the booking a POST acts on, for whoever may */
    private function acting(array $vars): array
    {
        Auth::requireRole(self::ROLE);

        return $this->booking($vars);
    }

    /** Back to the booking, saying what was done, or why it was not. */
    private function done(array $b, ?string $why, string $ok): never
    {
        $this->say($why ?? $ok, $why !== null);
        $this->redirect(Url::admin('bookings/' . (int) $b['id']));
    }

    /** A day typed as YYYY-MM-DD, or ''. */
    private function day(string $typed): string
    {
        $typed = trim($typed);

        return Schedule::isDay($typed) ? $typed : '';
    }

    /** @param array<string, mixed> $data */
    private function render(string $template, array $data): void
    {
        extract($data);
        $pageTitle   = $pageTitle ?? 'Bookings';
        $currentPage = 'bookings';
        require ROOT_PATH . '/admin/templates/bookings/' . $template . '.php';
    }

    private function say(string $text, bool $refused = false): void
    {
        $_SESSION[self::SAID] = ['text' => $text, 'refused' => $refused];
    }

    /** @return array{text: string, refused: bool}|null */
    private function takeSaid(): ?array
    {
        $said = $_SESSION[self::SAID] ?? null;
        unset($_SESSION[self::SAID]);

        return is_array($said) ? ['text' => (string) ($said['text'] ?? ''), 'refused' => !empty($said['refused'])] : null;
    }

    private function who(): string
    {
        $user = Auth::user();

        return (string) ($user['name'] ?? $user['username'] ?? '');
    }

    private function redirect(string $url): never
    {
        header('Location: ' . $url, true, 303);
        exit;
    }
}
