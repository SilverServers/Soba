<?php

declare(strict_types=1);

namespace Cms\Controllers\Admin;

use Cms\Auth\Auth;
use Cms\Security\Csrf;
use Cms\Ui\AdminMenu;
use Cms\Ui\ColumnArrangement;

/**
 * APPEARANCE → ADMIN MENU: the admin's column as the site's administrator
 * arranges it (`Ui\ColumnArrangement`), for everyone or for one role.
 *
 * Each row of the column, shown or hidden, with a label of the site's, at the
 * top level or under a heading, in the order wanted; headings added, renamed,
 * moved and taken away; which types + New offers and which count tiles the
 * dashboard shows; and the CMS's column put back, whole or a heading at a
 * time. With nothing saved the column is the CMS's, exactly as before.
 *
 * Administrators', unless config.php grants it to another role
 * (`Auth::GRANTABLE`, 'admin_menu'). Where admin/config/admin-menu.php
 * arranges the column (`Site\Column`), the screen says that file is in charge
 * and offers nothing to change.
 */
final class ColumnController
{
    /** The screen's address. */
    private const PATH = '/appearance/admin-menu';

    public function index(array $vars = []): void
    {
        Auth::requireCan('admin_menu');

        $for          = $this->for($_GET['for'] ?? null);
        $forLabels    = self::forLabels();
        $fileInCharge = \Cms\Site\Column::rows() !== null;
        $catalogue    = AdminMenu::catalogue();
        $stored       = ColumnArrangement::stored();
        $own          = $for === 'everyone' ? $stored['everyone'] : ($stored['roles'][$for] ?? null);
        // WHAT THE LIST STARTS FROM: this tab's own, else everyone's for a
        // role, else the CMS's column.
        $from         = $own ?? ($for !== 'everyone' ? $stored['everyone'] : null);
        $items        = $from !== null ? ColumnArrangement::merged($from, $catalogue) : ColumnArrangement::defaultItems($catalogue);
        $newOff       = (array) ($from['new_off'] ?? []);
        $tilesOff     = (array) ($from['tiles_off'] ?? []);
        $choices      = ColumnArrangement::choices();
        $rows         = self::rows($catalogue);
        $groups       = [];
        foreach ($catalogue['groups'] as $group) {
            $groups[(string) $group['id']] = $group;
        }
        $roleOwns = array_keys($stored['roles']);
        $done     = is_string($_GET['done'] ?? null) ? (string) $_GET['done'] : '';
        $pageTitle   = 'Admin menu';
        $currentPage = 'admin-menu';

        require ROOT_PATH . '/admin/templates/appearance/admin-menu.php';
    }

    public function save(array $vars = []): void
    {
        Auth::requireCan('admin_menu');
        if (!Csrf::validate()) {
            http_response_code(400);
            exit('Invalid request.');
        }
        $for = $this->for($_POST['for'] ?? null);
        // THE FILE IS IN CHARGE: nothing here is drawn, so nothing is kept.
        if (\Cms\Site\Column::rows() !== null) {
            $this->back($for, '');
        }

        $catalogue = AdminMenu::catalogue();
        $action    = is_string($_POST['action'] ?? null) ? (string) $_POST['action'] : 'save';
        $list      = static fn (string $name): array => array_values(array_filter((array) ($_POST[$name] ?? []), 'is_string'));
        $posted    = ColumnArrangement::fromPost((string) ($_POST['items_json'] ?? ''), $catalogue, $list('new_on'), $list('tiles_on'));

        if ($action === 'everyone' && $for !== 'everyone') {
            // THIS ROLE'S OWN GOES: it has everyone's again.
            ColumnArrangement::put($for, null);
            $this->back($for, 'everyone');
        }
        if ($action === 'default') {
            // THE CMS'S COLUMN, WHOLE. For everyone, nothing kept; for a role
            // while everyone has an arrangement, the CMS's column as its own.
            $stored = ColumnArrangement::stored();
            if ($for === 'everyone' || $stored['everyone'] === null) {
                ColumnArrangement::put($for, null);
            } else {
                ColumnArrangement::put($for, ['items' => ColumnArrangement::defaultItems($catalogue),
                    'known' => ColumnArrangement::ids($catalogue), 'new_off' => [], 'tiles_off' => []]);
            }
            $this->back($for, 'default');
        }
        if (str_starts_with($action, 'heading:')) {
            // ONE HEADING PUT BACK, the rest of the list as it was posted.
            $group = substr($action, strlen('heading:'));
            $posted['items'] = ColumnArrangement::putBack($posted['items'], $group, $catalogue);
            ColumnArrangement::put($for, $posted);
            $this->back($for, 'heading:' . $group);
        }

        ColumnArrangement::put($for, $posted);
        $this->back($for, 'saved');
    }

    /**
     * Each row of the column for the screen: its own words, mark and
     * address, its place in the CMS's column, and the roles that may open it,
     * for the preview.
     *
     * @param array{lead: list<array<string, mixed>>, groups: list<array<string, mixed>>} $catalogue
     * @return array<string, array{label: string, icon: string, href: string, place: string, roles: list<string>}>
     */
    private static function rows(array $catalogue): array
    {
        $out   = [];
        $add   = static function (array $row, string $place) use (&$out): void {
            $roles = [];
            foreach (array_keys(Auth::ROLE_LEVELS) as $role) {
                if (AdminMenu::opensAs($role, (array) $row['door'], $role === 'course_author' ? -1 : 0)) {
                    $roles[] = $role;
                }
            }
            $out[(string) $row['id']] = ['label' => (string) $row['label'], 'icon' => (string) $row['icon'],
                'href' => (string) $row['href'], 'place' => $place, 'roles' => $roles];
        };
        foreach ($catalogue['lead'] as $row) {
            $add($row, 'the top of the column');
        }
        foreach ($catalogue['groups'] as $group) {
            foreach ($group['rows'] as $row) {
                $add($row, (string) $group['label']);
            }
        }

        return $out;
    }

    /** Everyone, then each role, highest first, by its name. */
    private static function forLabels(): array
    {
        return ['everyone' => 'Everyone'] + Auth::ROLE_LABELS;
    }

    /** Who a request arranges for: a role, or everyone. */
    private function for(mixed $for): string
    {
        return is_string($for) && isset(self::forLabels()[$for]) ? $for : 'everyone';
    }

    private function back(string $for, string $done): never
    {
        header('Location: ' . ADMIN_URL . self::PATH . '?for=' . rawurlencode($for) . ($done !== '' ? '&done=' . rawurlencode($done) : ''));
        exit;
    }
}
