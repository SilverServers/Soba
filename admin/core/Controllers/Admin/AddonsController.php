<?php

declare(strict_types=1);

namespace Cms\Controllers\Admin;

use Cms\Addons\Addons;
use Cms\Auth\Auth;

/**
 * TOOLS → ADD-ONS (`Addons\Addons`): every folder in admin/addons/, Active
 * or Inactive, with Activate, Deactivate and
 * Delete on its row and the same three for several at once. Administrators
 * only. An add-on arrives as a folder (by FTP, the host's file manager or
 * SSH); this screen never takes code through an upload, so a stolen password
 * cannot put code on the server.
 *
 *   GET  /admin/tools/addons                     the list
 *   POST /admin/tools/addons/{name}/activate     activate one
 *   POST /admin/tools/addons/{name}/deactivate   deactivate one
 *   POST /admin/tools/addons/{name}/delete       delete an inactive one and all it kept
 *   POST /admin/tools/addons/bulk                one of the three for each ticked
 */
final class AddonsController
{
    /** What a row's and the bulk bar's actions do, by the word in the address. */
    private const ACTIONS = ['activate' => 'activated', 'deactivate' => 'deactivated', 'delete' => 'deleted'];

    public function index(array $vars = []): void
    {
        Auth::requireRole('admin');
        // AN ACTIVE ADD-ON WHOSE FOLDER IS GONE is left out of every request
        // without a word (`Addons::loaded()`); here it is deactivated, and said.
        $gone = array_map(static fn (string $name): string => $name . ' is deactivated: its folder, admin/addons/' . $name . '/, is not there.',
            Addons::forgetMissing());
        // ONE WHOSE MIGRATION STOPPED was deactivated where it stopped
        // (`Database\Migrator::run()`), on whatever request or update ran it.
        foreach (Addons::takeStopped() as $name => $why) {
            $gone[] = $name . ' is deactivated: ' . $why;
        }
        $this->render($gone, self::said($_GET));
    }

    /** POST /admin/tools/addons/{name}/{action} */
    public function act(array $vars = []): void
    {
        Auth::requireRole('admin');
        $this->run((string) ($vars['action'] ?? ''), [(string) ($vars['name'] ?? '')]);
    }

    /** POST /admin/tools/addons/bulk: `bulk_action` for each of `names[]`. */
    public function bulk(array $vars = []): void
    {
        Auth::requireRole('admin');
        $action = (string) ($_POST['bulk_action'] ?? '');
        $names  = array_values(array_unique(array_map('strval', (array) ($_POST['names'] ?? []))));
        if (!isset(self::ACTIONS[$action]) || $names === []) {
            $this->render(['Choose an action and at least one add-on.'], '');
            return;
        }
        $this->run($action, $names);
    }

    /**
     * Do `$action` to each, in order. Every refusal is shown on the list with
     * its add-on's name and why; when all went through, the list says so.
     *
     * @param list<string> $names
     */
    private function run(string $action, array $names): void
    {
        if (!isset(self::ACTIONS[$action])) {
            $this->render(['There is no such action.'], '');
            return;
        }
        $done   = [];
        $errors = [];
        foreach ($names as $name) {
            $label = (string) (Addons::found()[$name]['manifest']['name'] ?? $name);
            $why   = match ($action) {
                'activate'   => Addons::activate($name),
                'deactivate' => Addons::deactivate($name),
                'delete'     => Addons::delete($name),
            };
            if ($why === null) {
                $done[] = $label;
            } else {
                $errors[] = $label . ': ' . $why;
            }
        }
        if ($errors !== []) {
            $this->render($errors, $done !== [] ? self::sentence($action, $done) : '');
            return;
        }
        header('Location: ' . ADMIN_URL . '/tools/addons?' . http_build_query([self::ACTIONS[$action] => implode("\n", $done)]), true, 303);
        exit;
    }

    /**
     * What was just done, from the address it came back to.
     *
     * @param array<string, mixed> $get
     */
    private static function said(array $get): string
    {
        foreach (self::ACTIONS as $action => $past) {
            if (isset($get[$past]) && is_string($get[$past]) && $get[$past] !== '') {
                return self::sentence($action, array_slice(explode("\n", $get[$past]), 0, 50));
            }
        }

        return '';
    }

    /** @param list<string> $labels */
    private static function sentence(string $action, array $labels): string
    {
        $who = count($labels) === 1 ? $labels[0] : count($labels) . ' add-ons';

        return $who . (count($labels) === 1 ? ' is ' : ' are ') . self::ACTIONS[$action] . '.';
    }

    /** @param list<string> $errors */
    private function render(array $errors, string $said): void
    {
        Addons::reset();
        $addons      = Addons::found();
        $release     = Addons::release();
        $pageTitle   = 'Add-ons';
        $currentPage = 'addons';
        require ROOT_PATH . '/admin/templates/tools/addons.php';
    }
}
