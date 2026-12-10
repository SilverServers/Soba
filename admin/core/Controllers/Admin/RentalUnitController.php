<?php

declare(strict_types=1);

namespace Cms\Controllers\Admin;

use Cms\Auth\Auth;
use Cms\ContentType\Registry;
use Cms\Helpers\Url;
use Cms\Rentals\Settings;
use Cms\Rentals\Units;

/**
 * A UNIT OUT OF SERVICE FOR A SPAN OF DAYS (`Rentals\Units`): one screen for
 * a unit, reached from its item's Units card and from its row on Rentals →
 * Calendar. It lists the unit's spans that have not ended, each with Back in
 * service, and takes a first day, a last day and a reason for one more.
 *
 * A span over the days of a rental already confirmed or out is not kept the
 * first time: the screen names each such rental, and Put out of service anyway
 * keeps it past exactly those (`Units::anywayToken()`), as a staff rental's
 * Rent anyway goes past the rules it was shown.
 *
 * One of the counter's steps (`Settings::MANAGER`, `service`): an
 * administrator's, and a Shop manager's where Settings → Rentals lets them.
 * Whatever is done, staff land on the unit's screen, which says what happened.
 */
class RentalUnitController
{
    private const SAID = 'rental_unit_said';

    /** GET /admin/rentals/units/{id}/service — the unit's days out of service. */
    public function show(array $vars = []): void
    {
        $unit = $this->unit((int) ($vars['id'] ?? 0));
        $this->screen($unit, ['first' => '', 'last' => '', 'reason' => ''], [], null);
    }

    /**
     * POST /admin/rentals/units/service — a span given (`unit`, `first`,
     * `last`, `reason`): kept, or the screen again saying why not, or naming
     * the rentals it covers until `anyway` comes back with it.
     */
    public function out(array $vars = []): void
    {
        $unit = $this->unit((int) ($_POST['unit'] ?? 0));
        $form = ['first' => trim((string) ($_POST['first'] ?? '')), 'last' => trim((string) ($_POST['last'] ?? '')), 'reason' => trim((string) ($_POST['reason'] ?? ''))];
        $why  = Units::refusal($unit['id'], $form['first'], $form['last'], $form['reason']);
        if ($why !== null) {
            http_response_code(422);
            $this->screen($unit, $form, [$why], null);
            return;
        }
        $promised = Units::promised($unit['id'], $form['first'], $form['last']);
        $token    = Units::anywayToken($unit['id'], $form['first'], $form['last'], array_column($promised, 'id'));
        if ($promised !== [] && !hash_equals($token, (string) ($_POST['anyway'] ?? ''))) {
            http_response_code(422);
            $this->screen($unit, $form, [], ['rentals' => $promised, 'token' => $token]);
            return;
        }
        $user = Auth::user();
        $why  = Units::outOfService($unit['id'], $form['first'], $form['last'], $form['reason'], $user !== null ? (int) $user['id'] : null);
        if ($why !== null) {
            http_response_code(422);
            $this->screen($unit, $form, [$why], null);
            return;
        }
        $this->said($unit, $unit['title'] . ' ' . $unit['number'] . ' is out of service ' . Units::spanWords($form['first'], $form['last']) . '.');
    }

    /** POST /admin/rentals/outages/{id}/back — a span ended early: its days that have passed kept, the rest free. */
    public function back(array $vars = []): void
    {
        $span = Units::outage((int) ($vars['id'] ?? 0));
        $unit = $this->unit($span !== null ? $span['unit_id'] : 0);
        $was  = Units::backInService((int) $span['id']);
        $this->said($unit, $was !== null ? $unit['title'] . ' ' . $unit['number'] . ' is back in service.'
            : 'That span had already ended.');
    }

    /**
     * The unit, once the account may take the step; the site's rentals with
     * why not when it may not, and not found for a unit there is none of.
     *
     * @return array{id: int, number: string, post_id: int, post_type: string, title: string, retired: bool}
     */
    private function unit(int $id): array
    {
        Auth::requireRole(RentalController::ROLE);
        if (!Settings::lets('service')) {
            $_SESSION[RentalController::SAID] = ['text' => Settings::MANAGER['service'] . ' is an administrator\'s step here (Settings → Rentals).', 'refused' => true];
            header('Location: ' . Url::admin('rentals'), true, 303);
            exit;
        }
        $unit = Units::find($id);
        if ($unit === null) {
            http_response_code(404);
            require ROOT_PATH . '/admin/templates/404.php';
            exit;
        }

        return $unit;
    }

    /**
     * WHERE STAFF CAME FROM, kept through the screen's own posts: the item's
     * editor (`item`) or the calendar at a week (`calendar:2026-12-07`), the
     * calendar when nothing is said.
     *
     * @param array{post_id: int, post_type: string, title: string} $unit
     * @return array{key: string, url: string, label: string}
     */
    private function backTo(array $unit): array
    {
        $key = (string) ($_POST['back'] ?? $_GET['back'] ?? '');
        if ($key === 'item') {
            $slug = Registry::get($unit['post_type'])['admin_slug'] ?? null;
            if ($slug !== null) {
                return ['key' => 'item', 'url' => Url::admin($slug . '/' . $unit['post_id'] . '/edit'), 'label' => $unit['title']];
            }
        }
        $from = preg_match('/^calendar:(\d{4}-\d{2}-\d{2})$/', $key, $m) === 1 ? $m[1] : '';

        return ['key' => $from !== '' ? 'calendar:' . $from : 'calendar', 'url' => Url::admin('rentals/calendar') . ($from !== '' ? '?from=' . $from : ''), 'label' => 'Calendar'];
    }

    /**
     * @param array<string, mixed>                                                  $unit
     * @param array{first: string, last: string, reason: string}                   $form
     * @param list<string>                                                          $errors
     * @param array{rentals: list<array<string, mixed>>, token: string}|null       $anyway
     */
    private function screen(array $unit, array $form, array $errors, ?array $anyway): void
    {
        $back    = $this->backTo($unit);
        $spans   = Units::outages((int) $unit['id']);
        $said    = $_SESSION[self::SAID] ?? null;
        unset($_SESSION[self::SAID]);
        $said    = is_string($said) ? $said : null;
        $pageTitle   = $unit['title'] . ' ' . $unit['number'] . ': out of service';
        $currentPage = 'rentals/calendar';
        require ROOT_PATH . '/admin/templates/rentals/unit.php';
    }

    /** @param array<string, mixed> $unit */
    private function said(array $unit, string $text): never
    {
        $_SESSION[self::SAID] = $text;
        header('Location: ' . Units::serviceUrl((int) $unit['id'], $this->backTo($unit)['key']), true, 303);
        exit;
    }
}
