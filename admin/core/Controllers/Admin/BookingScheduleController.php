<?php

declare(strict_types=1);

namespace Cms\Controllers\Admin;

use Cms\Auth\Auth;
use Cms\Bookings\Offering;
use Cms\Bookings\Schedule;
use Cms\Helpers\Dates;
use Cms\Helpers\Url;

/**
 * BOOKINGS → SCHEDULE — when things run (`Bookings\Schedule`): the seasons,
 * the changes over a span of days, and one-off times, for whoever runs the
 * shop. Every save keeps the bookable times in step, and Preview shows what
 * a save would do first: times added, removed, closed, and the bookings on
 * a time it would close.
 *
 *   GET  /admin/bookings/schedule                         seasons, changes and one-off times
 *   GET  /admin/bookings/schedule/seasons/new             a season to add
 *   POST /admin/bookings/schedule/seasons                 added, or previewed
 *   GET  /admin/bookings/schedule/seasons/{id}            a season
 *   POST /admin/bookings/schedule/seasons/{id}            changed, or previewed
 *   POST /admin/bookings/schedule/seasons/{id}/delete     gone
 *   GET  /admin/bookings/schedule/changes/new             a change to add
 *   POST /admin/bookings/schedule/changes                 added, or previewed
 *   GET  /admin/bookings/schedule/changes/{id}            a change
 *   POST /admin/bookings/schedule/changes/{id}            changed, or previewed
 *   POST /admin/bookings/schedule/changes/{id}/delete     gone
 *   POST /admin/bookings/schedule/one-offs                a one-off time added
 *   POST /admin/bookings/schedule/one-offs/{id}/delete    a one-off time nobody booked, taken away
 *
 * The front controller checks every POST's token.
 */
class BookingScheduleController
{
    /** Who runs the schedule: the role that runs the shop (`Ui\AdminMenu::admits()`). */
    public const ROLE = 'shop_manager';

    private const SAID = 'booking_schedule_said';

    public function index(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        Schedule::inStep();
        $seasons   = Schedule::seasons();
        $changes   = Schedule::changes();
        $oneOffs   = Schedule::oneOffs(Dates::today());
        $offerings = Offering::all();
        $said      = $this->takeSaid();
        // FROM A REQUEST'S SCREEN (`Bookings\Request`): its offering and its day, filled in.
        $asked     = static fn (string $key): string => is_string($_GET[$key] ?? null) ? (string) $_GET[$key] : '';
        $oneOff    = ['offering_id' => ctype_digit($asked('offering')) ? $asked('offering') : '',
                      'day' => Schedule::isDay($asked('day')) ? $asked('day') : '', 'at' => '', 'groups' => '1'];
        $oneOffError = null;

        $this->render('schedule', compact('seasons', 'changes', 'oneOffs', 'offerings', 'said', 'oneOff', 'oneOffError'), 'Schedule');
    }

    // ── Seasons ──────────────────────────────────────────────────────────────

    public function newSeason(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $this->seasonForm(null, ['opens_on' => '', 'closes_on' => '', 'weekdays' => [1, 2, 3, 4, 5], 'times' => [], 'typed' => [], 'bad' => []], [], null);
    }

    public function showSeason(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $season = $this->season($vars);
        $season['typed'] = $this->typedFrom($season['times']);
        $season['bad']   = [];
        $this->seasonForm((int) $season['id'], $season, [], null);
    }

    public function storeSeason(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $this->saveSeason(null);
    }

    public function updateSeason(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $this->saveSeason((int) $this->season($vars)['id']);
    }

    public function deleteSeason(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $season = $this->season($vars);
        $done   = Schedule::deleteSeason((int) $season['id']);
        $this->say('The season from ' . Schedule::dayName($season['opens_on']) . ' to ' . Schedule::dayName($season['closes_on']) . ' is deleted. ' . Schedule::said($done), $done);
        $this->redirect(Url::admin('bookings/schedule'));
    }

    private function saveSeason(?int $id): void
    {
        $season = Schedule::readSeason($_POST);
        $errors = Schedule::seasonProblems($season, $id);
        if ($errors !== []) {
            http_response_code(422);
            $this->seasonForm($id, $season, $errors, null);
            return;
        }
        if (!empty($_POST['preview'])) {
            $this->seasonForm($id, $season, [], Schedule::saveSeason($id, $season, true));
            return;
        }
        $done = Schedule::saveSeason($id, $season);
        $this->say(($id === null ? 'The season is added. ' : 'The season is saved. ') . Schedule::said($done), $done);
        $this->redirect(Url::admin('bookings/schedule'));
    }

    /**
     * @param array<string, mixed>      $season
     * @param array<string, string>     $errors
     * @param array<string, mixed>|null $preview what saving would do
     */
    private function seasonForm(?int $id, array $season, array $errors, ?array $preview): void
    {
        $this->render('season', compact('id', 'season', 'errors', 'preview'), $id === null ? 'Add a season' : 'Season');
    }

    // ── Changes ──────────────────────────────────────────────────────────────

    public function newChange(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $kind = (string) ($_GET['kind'] ?? 'closed');
        $this->changeForm(null, ['kind' => isset(Schedule::KINDS[$kind]) ? $kind : 'closed', 'starts_on' => '', 'ends_on' => '', 'weekdays' => [],
                                 'offering_id' => null, 'amount' => '', 'reason' => '', 'times' => [], 'typed' => [], 'bad' => []], [], null);
    }

    public function showChange(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $change = $this->change($vars);
        $change['typed'] = $this->typedFrom($change['times']);
        $change['bad']   = [];
        $this->changeForm((int) $change['id'], $change, [], null);
    }

    public function storeChange(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $this->saveChange(null);
    }

    public function updateChange(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $this->saveChange((int) $this->change($vars)['id']);
    }

    public function deleteChange(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $change = $this->change($vars);
        $done   = Schedule::deleteChange((int) $change['id']);
        $this->say('The change from ' . Schedule::dayName($change['starts_on']) . ' to ' . Schedule::dayName($change['ends_on']) . ' is deleted. ' . Schedule::said($done), $done);
        $this->redirect(Url::admin('bookings/schedule'));
    }

    private function saveChange(?int $id): void
    {
        $change = Schedule::readChange($_POST);
        $errors = Schedule::changeProblems($change);
        if ($errors !== []) {
            http_response_code(422);
            $this->changeForm($id, $change, $errors, null);
            return;
        }
        if (!empty($_POST['preview'])) {
            $this->changeForm($id, $change, [], Schedule::saveChange($id, $change, true));
            return;
        }
        $done = Schedule::saveChange($id, $change);
        $this->say(($id === null ? 'The change is added. ' : 'The change is saved. ') . Schedule::said($done), $done);
        $this->redirect(Url::admin('bookings/schedule'));
    }

    /**
     * @param array<string, mixed>      $change
     * @param array<string, string>     $errors
     * @param array<string, mixed>|null $preview what saving would do
     */
    private function changeForm(?int $id, array $change, array $errors, ?array $preview): void
    {
        $offerings = Offering::all();
        $this->render('change', compact('id', 'change', 'errors', 'preview', 'offerings'), $id === null ? 'Add a change' : 'Change');
    }

    // ── One-off times ────────────────────────────────────────────────────────

    public function addOneOff(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $oneOff = [
            'offering_id' => (string) ($_POST['offering_id'] ?? ''),
            'day'         => trim((string) ($_POST['day'] ?? '')),
            'at'          => trim((string) ($_POST['at'] ?? '')),
            'groups'      => trim((string) ($_POST['groups'] ?? '1')),
        ];
        $groups = ctype_digit($oneOff['groups']) ? (int) $oneOff['groups'] : 0;
        $made   = Schedule::addOneOff((int) $oneOff['offering_id'], $oneOff['day'], $oneOff['at'], $groups);
        if (is_string($made)) {
            http_response_code(422);
            Schedule::inStep();
            $seasons     = Schedule::seasons();
            $changes     = Schedule::changes();
            $oneOffs     = Schedule::oneOffs(Dates::today());
            $offerings   = Offering::all();
            $said        = null;
            $oneOffError = $made;
            $this->render('schedule', compact('seasons', 'changes', 'oneOffs', 'offerings', 'said', 'oneOff', 'oneOffError'), 'Schedule');
            return;
        }
        $offering = Offering::find((int) $oneOff['offering_id']);
        $this->say('A one-off time is added: ' . (string) ($offering['title'] ?? '') . ' on ' . Schedule::dayName($oneOff['day'])
            . ' at ' . Schedule::timeName((string) Schedule::time($oneOff['at'])) . '.', null);
        $this->redirect(Url::admin('bookings/schedule'));
    }

    public function removeOneOff(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $why = Schedule::removeOneOff((int) ($vars['id'] ?? 0));
        $this->say($why ?? 'The one-off time is taken away.', null);
        $this->redirect(Url::admin('bookings/schedule'));
    }

    // ── Plumbing ─────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function season(array $vars): array
    {
        $season = Schedule::season((int) ($vars['id'] ?? 0));
        if ($season === null) {
            $this->notFound();
        }

        return $season;
    }

    /** @return array<string, mixed> */
    private function change(array $vars): array
    {
        $change = Schedule::change((int) ($vars['id'] ?? 0));
        if ($change === null) {
            $this->notFound();
        }

        return $change;
    }

    /**
     * A record's times as its form's rows.
     *
     * @param  array<string, int> $times
     * @return list<array{at: string, groups: string}>
     */
    private function typedFrom(array $times): array
    {
        $rows = [];
        foreach ($times as $time => $atOnce) {
            $rows[] = ['at' => substr($time, 0, 5), 'groups' => (string) $atOnce];
        }

        return $rows;
    }

    /** @param array<string, mixed> $data */
    private function render(string $template, array $data, string $pageTitle): void
    {
        extract($data);
        $currentPage = 'bookings/schedule';
        require ROOT_PATH . '/admin/templates/bookings/' . $template . '.php';
    }

    /** A line for the next page, and the bookings a closed time leaves holding places, if any. */
    private function say(string $text, ?array $done): void
    {
        $_SESSION[self::SAID] = ['text' => trim($text), 'affected' => (array) ($done['affected'] ?? [])];
    }

    /** @return array{text: string, affected: list<array<string, mixed>>}|null */
    private function takeSaid(): ?array
    {
        $said = $_SESSION[self::SAID] ?? null;
        unset($_SESSION[self::SAID]);

        return is_array($said) ? $said : null;
    }

    private function notFound(): never
    {
        http_response_code(404);
        require ROOT_PATH . '/admin/templates/404.php';
        exit;
    }

    private function redirect(string $url): never
    {
        header('Location: ' . $url, true, 303);
        exit;
    }
}
