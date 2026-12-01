<?php

declare(strict_types=1);

namespace Cms\Controllers\Admin;

use Cms\Auth\Auth;
use Cms\Bookings\Board;
use Cms\Bookings\Message;
use Cms\Bookings\Schedule;
use Cms\Bookings\Staff;
use Cms\Helpers\Dates;
use Cms\Helpers\Url;

/**
 * BOOKINGS → CALENDAR — the bookings day by day (`Bookings\Board`), for
 * whoever runs the shop: a day's times with who is booked and what is still
 * open, a week, the day sheet to run the day from, a message to everyone
 * booked, and a day or a time closed or reopened, or its groups changed.
 *
 *   GET  /admin/bookings/calendar              a day (?day=), and what needs you
 *   GET  /admin/bookings/calendar/week         the week around a day
 *   GET  /admin/bookings/calendar/sheet        the day sheet: arrived, no-show
 *   GET  /admin/bookings/calendar/sheet/print  the day sheet on paper
 *   POST /admin/bookings/calendar/sheet/mark   arrived, a no-show, or undone, from the sheet
 *   GET  /admin/bookings/calendar/email        a message to everyone booked on a day, or at one time (?time=)
 *   POST /admin/bookings/calendar/email        sent, and cancelled when asked
 *   GET  /admin/bookings/calendar/close        Close this day: its reason, and who is booked
 *   POST /admin/bookings/calendar/close        closed
 *   POST /admin/bookings/calendar/reopen       a day, or one time of it, reopened
 *   GET  /admin/bookings/calendar/time         one time on one day: its groups, its people, closing it
 *   POST /admin/bookings/calendar/time         its groups that day, or closed
 *
 * The front controller checks every POST's token.
 */
class BookingCalendarController
{
    /** Who: the role that runs the shop (`Ui\AdminMenu::admits()`). */
    public const ROLE = Staff::ROLE;

    private const SAID = 'booking_calendar_said';

    public function day(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $day   = $this->dayOf((string) ($_GET['day'] ?? ''));
        $board = Board::day($day);
        $needs = Board::needsYou();
        // NO SEASON THAT DAY: the next one's opening, to go to.
        $nextSeason = null;
        if ($board['plan']['season'] === null) {
            foreach (Schedule::seasons() as $season) {
                if ($season['opens_on'] > $day) {
                    $nextSeason = $season;
                    break;
                }
            }
        }
        $said      = $this->takeSaid();
        $pageTitle = 'Calendar';

        $this->render('calendar', compact('day', 'board', 'needs', 'nextSeason', 'said', 'pageTitle'));
    }

    public function week(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $day       = $this->dayOf((string) ($_GET['day'] ?? ''));
        $days      = Board::week($day);
        $pageTitle = 'Calendar';

        $this->render('calendar-week', compact('day', 'days', 'pageTitle'));
    }

    // ── The day sheet ────────────────────────────────────────────────────────

    public function sheet(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $day       = $this->dayOf((string) ($_GET['day'] ?? ''));
        $sheet     = Board::sheet($day);
        $said      = $this->takeSaid();
        $pageTitle = 'Day sheet';

        $this->render('sheet', compact('day', 'sheet', 'said', 'pageTitle'));
    }

    public function sheetPrint(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $day       = $this->dayOf((string) ($_GET['day'] ?? ''));
        $sheet     = Board::sheet($day);
        $pageTitle = 'Day sheet, ' . Schedule::dayName($day);

        require ROOT_PATH . '/admin/templates/bookings/sheet-print.php';
    }

    /** Arrived, a no-show, or undone, tapped on the sheet; back to that booking on it. */
    public function mark(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $id  = (int) ($_POST['booking_id'] ?? 0);
        $b   = \Cms\Bookings\Booking::find($id);
        $day = $b !== null ? (string) $b['day'] : $this->dayOf((string) ($_POST['day'] ?? ''));
        $why = $b !== null ? Staff::mark($id, (string) ($_POST['what'] ?? ''), $this->who()) : 'That booking is not there any more.';
        if ($why !== null) {
            $this->say($why, true);
        }
        $this->redirect(Url::admin('bookings/calendar/sheet') . '?day=' . $day . '#b-' . $id);
    }

    // ── Email everyone ───────────────────────────────────────────────────────

    public function emailForm(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $day    = $this->dayOf((string) ($_GET['day'] ?? ''));
        $time   = $this->timeOf((string) ($_GET['time'] ?? ''));
        $this->emailScreen($day, $time, null);
    }

    public function emailSend(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $day     = $this->dayOf((string) ($_POST['day'] ?? ''));
        $time    = $this->timeOf((string) ($_POST['time'] ?? ''));
        $ids     = array_values(array_unique(array_filter(array_map('intval', is_array($_POST['ids'] ?? null) ? $_POST['ids'] : []))));
        $subject = trim((string) preg_replace('/\s+/', ' ', (string) ($_POST['subject'] ?? '')));
        $text    = trim(str_replace("\r\n", "\n", (string) ($_POST['message'] ?? '')));
        $cancel  = !empty($_POST['cancel']);
        $errors  = Message::problems($ids, $subject, $text);
        if ($errors !== []) {
            $this->emailScreen($day, $time, ['ids' => $ids, 'subject' => $subject, 'message' => $text, 'cancel' => $cancel, 'errors' => $errors]);
            return;
        }
        $done = Message::send($day, $time, $ids, $subject, $text, $cancel, $this->who());
        $this->say($done['said'], $done['failed']);
        $this->redirect(Url::admin('bookings/calendar') . '?day=' . $day);
    }

    /** @param array<string, mixed>|null $typed the form as it was sent, refused */
    private function emailScreen(string $day, ?string $time, ?array $typed): void
    {
        $people    = Board::people($day, $time);
        $pageTitle = 'Email everyone';

        $this->render('email', compact('day', 'time', 'people', 'typed', 'pageTitle'));
    }

    // ── A day closed or reopened; one time ───────────────────────────────────

    public function closeForm(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $day       = $this->dayOf((string) ($_GET['day'] ?? ''));
        $affected  = Schedule::closeOn($day, [], '', true)['affected'];
        $pageTitle = 'Close this day';

        $this->render('close-day', compact('day', 'affected', 'pageTitle'));
    }

    public function close(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $day  = $this->dayOf((string) ($_POST['day'] ?? ''));
        $done = Schedule::closeOn($day, [], (string) ($_POST['reason'] ?? ''));
        $n    = count($done['affected']);
        $this->say('Closed ' . Schedule::dayName($day) . '.' . ($n > 0 ? ' ' . $n . ($n === 1 ? ' booking is' : ' bookings are')
            . ' still on it: move or cancel each once you have talked to them.' : ''));
        $this->redirect(Url::admin('bookings/calendar') . '?day=' . $day);
    }

    public function reopen(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $day  = $this->dayOf((string) ($_POST['day'] ?? ''));
        $time = $this->timeOf((string) ($_POST['time'] ?? ''));
        Schedule::reopen($day, $time);
        $this->say($time !== null ? 'Reopened ' . Schedule::timeName($time) . ' on ' . Schedule::dayName($day) . '.' : 'Reopened ' . Schedule::dayName($day) . '.');
        $this->redirect(Url::admin('bookings/calendar') . '?day=' . $day);
    }

    public function timeForm(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $day  = $this->dayOf((string) ($_GET['day'] ?? ''));
        $time = $this->timeOf((string) ($_GET['time'] ?? ''));
        $this->timeScreen($day, $time, null);
    }

    public function timeSave(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $day  = $this->dayOf((string) ($_POST['day'] ?? ''));
        $time = $this->timeOf((string) ($_POST['time'] ?? ''));
        if ($time === null) {
            $this->redirect(Url::admin('bookings/calendar') . '?day=' . $day);
        }
        if ((string) ($_POST['do'] ?? '') === 'close') {
            Schedule::closeOn($day, [$time], (string) ($_POST['reason'] ?? ''));
            $this->say('Closed ' . Schedule::timeName($time) . ' on ' . Schedule::dayName($day) . '.');
            $this->redirect(Url::admin('bookings/calendar') . '?day=' . $day);
        }
        $groups = trim((string) ($_POST['groups'] ?? ''));
        $done   = ctype_digit($groups) ? Schedule::groupsOn($day, $time, (int) $groups) : 'Groups at once is from 1 to ' . Schedule::MOST_AT_ONCE . '.';
        if (is_string($done)) {
            $this->timeScreen($day, $time, ['groups' => $groups, 'error' => $done]);
            return;
        }
        $this->say(Schedule::timeName($time) . ' on ' . Schedule::dayName($day) . ' can start ' . (int) $groups . ((int) $groups === 1 ? ' group' : ' groups') . ' at once.');
        $this->redirect(Url::admin('bookings/calendar') . '?day=' . $day);
    }

    /** @param array<string, string>|null $refused the groups typed, and why they were refused */
    private function timeScreen(string $day, ?string $time, ?array $refused): void
    {
        $board = Board::day($day);
        $slot  = null;
        foreach ($board['times'] as $t) {
            if ($t['starts_at'] === $time) {
                $slot = $t;
            }
        }
        if ($slot === null) {
            $this->say('That time is not on ' . Schedule::dayName($day) . '.', true);
            $this->redirect(Url::admin('bookings/calendar') . '?day=' . $day);
        }
        $plan      = $board['plan'];
        $pageTitle = Schedule::timeName((string) $time) . ', ' . Schedule::dayName($day);

        $this->render('time', compact('day', 'slot', 'plan', 'refused', 'pageTitle'));
    }

    // ── Plumbing ─────────────────────────────────────────────────────────────

    /** A day typed as YYYY-MM-DD, else today. */
    private function dayOf(string $typed): string
    {
        $typed = trim($typed);

        return Schedule::isDay($typed) ? $typed : Dates::today();
    }

    /** A start time as the times keep it (HH:MM:SS), or null. */
    private function timeOf(string $typed): ?string
    {
        return preg_match('/^\d{2}:\d{2}:\d{2}$/', trim($typed)) === 1 ? trim($typed) : null;
    }

    /** @param array<string, mixed> $data */
    private function render(string $template, array $data): void
    {
        extract($data);
        $currentPage = 'bookings/calendar';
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
