<?php

declare(strict_types=1);

namespace Cms\Controllers\Admin;

use Cms\Auth\Auth;
use Cms\Database\Database;
use Cms\Ui\Theme;
use Cms\Ui\ThemeFile;

/**
 * SETTINGS → ADMIN THEMES: the admin theme builder.
 *
 * Every theme the site has is listed, the ones the CMS ships and the site's
 * own alike, and each can be edited, copied and deleted. A theme is its
 * colours (the page's, its text, borders, accent, alerts and title bands, the
 * top bar's and the sidebar's) with its logos for light and dark backgrounds,
 * and nothing else: no typeface, no corners, no sizes, and no switch for light
 * or dark, which its colours say. One
 * theme is in use: what an account wears until it chooses its own, and what
 * one that wore a deleted theme wears. It is the only one that cannot be
 * deleted, so a site always has a theme. A shipped theme the site deleted can
 * be put back as shipped.
 *
 * `admin/bin/admin-theme.php` does the same from a terminal, through the same
 * code (`Ui\ThemeFile`), so a theme made at a terminal is one an administrator
 * can open here, and the other way round.
 */
final class AdminThemeController
{
    public function index(array $vars = []): void
    {
        Auth::requireRole('admin');
        $this->renderList([], self::said($_GET), ['name' => '', 'from' => Theme::defaultKey()]);
    }

    /** A new theme of the site's own: a copy of the chosen one, under the name given. */
    public function create(array $vars = []): void
    {
        Auth::requireRole('admin');
        $from = (string) ($_POST['from'] ?? '');
        $name = trim((string) ($_POST['name'] ?? ''));
        $known = array_column(Theme::all(), 'label', 'key');
        if (!isset($known[$from])) {
            $this->renderList(['Choose a theme to start from.'], '', ['name' => $name, 'from' => Theme::defaultKey()]);
            return;
        }
        if ($name === '') {
            $name = 'Copy of ' . $known[$from];
        }
        $key = ThemeFile::keyFor($name);
        $errors = ThemeFile::create($key, mb_substr($name, 0, 60), $from);
        if ($errors !== []) {
            $this->renderList($errors, '', ['name' => $name, 'from' => $from]);
            return;
        }
        header('Location: ' . ADMIN_URL . '/settings/admin-themes/' . rawurlencode($key) . '?made=1', true, 303);
        exit;
    }

    public function edit(array $vars): void
    {
        Auth::requireRole('admin');
        $key = (string) ($vars['key'] ?? '');
        $def = ThemeFile::load($key);
        if ($def === null) {
            $this->notHere();
            return;
        }
        $this->renderEditor($key, $def, [], isset($_GET['saved']), isset($_GET['made']));
    }

    /** Save the editor's sheet as the theme's stylesheet; on a refusal nothing is written, and the sheet comes back as it was sent. */
    public function save(array $vars): void
    {
        Auth::requireRole('admin');
        $key = (string) ($vars['key'] ?? '');
        $def = ThemeFile::load($key);
        if ($def === null) {
            $this->notHere();
            return;
        }
        $def = self::fromPost($def, $_POST);
        $errors = ThemeFile::save($key, $def);
        if ($errors !== []) {
            $this->renderEditor($key, $def, $errors, false, false);
            return;
        }
        header('Location: ' . ADMIN_URL . '/settings/admin-themes/' . rawurlencode($key) . '?saved=1', true, 303);
        exit;
    }

    /** Make a theme the one in use: every account that has not chosen its own wears it. */
    public function useNow(array $vars): void
    {
        Auth::requireRole('admin');
        $key = (string) ($vars['key'] ?? '');
        $error = Theme::useNow($key);
        if ($error !== null) {
            $this->renderList([$error], '', ['name' => '', 'from' => Theme::defaultKey()]);
            return;
        }
        header('Location: ' . ADMIN_URL . '/settings/admin-themes?used=' . rawurlencode($key), true, 303);
        exit;
    }

    public function delete(array $vars): void
    {
        Auth::requireRole('admin');
        $key = (string) ($vars['key'] ?? '');
        $name = Theme::has($key) ? (string) Theme::get($key)['label'] : '';
        $error = ThemeFile::delete($key);
        if ($error !== null) {
            $this->renderList([$error], '', ['name' => '', 'from' => Theme::defaultKey()]);
            return;
        }
        header('Location: ' . ADMIN_URL . '/settings/admin-themes?deleted=' . rawurlencode($name), true, 303);
        exit;
    }

    /** Put back a shipped theme the site deleted, as the CMS ships it. */
    public function putBack(array $vars): void
    {
        Auth::requireRole('admin');
        $key = (string) ($vars['key'] ?? '');
        $error = ThemeFile::putBack($key);
        if ($error !== null) {
            $this->renderList([$error], '', ['name' => '', 'from' => Theme::defaultKey()]);
            return;
        }
        header('Location: ' . ADMIN_URL . '/settings/admin-themes?back=' . rawurlencode($key), true, 303);
        exit;
    }

    /**
     * The editor's fields over a definition: its name, its logos and where
     * they stand, and each colour as typed; a field not sent keeps its value.
     * Nothing else a stylesheet holds is taken from a form: a typeface, a
     * shadow, an edge's width and rules of its own stay as the file has them,
     * and light or dark is worked out from the colours.
     *
     * @param array<string, mixed> $def
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function fromPost(array $def, array $post): array
    {
        foreach (ThemeFile::FIELDS as $field) {
            if (!isset($post[$field]) || !is_scalar($post[$field])) {
                continue;
            }
            $def[$field] = in_array($field, ThemeFile::NUMBERS, true) ? max(0, (int) $post[$field]) : trim((string) $post[$field]);
        }
        foreach (['root', 'nav', 'rail'] as $part) {
            foreach ((array) ($post[$part] ?? []) as $token => $value) {
                if (ThemeFile::isField($part, (string) $token) && is_string($value)) {
                    $def[$part][$token] = trim($value);
                }
            }
        }
        return $def;
    }

    /**
     * How many accounts wear each theme: their own choice, and every account
     * that has none on the one in use.
     *
     * @return array<string, int>
     */
    private static function wearers(): array
    {
        $out = [];
        try {
            $rows = Database::getInstance()->query('SELECT theme_preset, COUNT(*) AS n FROM users GROUP BY theme_preset')->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return [];
        }
        foreach ($rows as $row) {
            $key = Theme::resolve(['theme_preset' => $row['theme_preset']]);
            $out[$key] = ($out[$key] ?? 0) + (int) $row['n'];
        }
        return $out;
    }

    /**
     * What the list says after something was done, from the address it came
     * back to: a theme deleted, put in use or put back.
     *
     * @param array<string, mixed> $get
     */
    private static function said(array $get): string
    {
        $inUse = (string) Theme::get(Theme::defaultKey())['label'];
        if (isset($get['deleted']) && is_string($get['deleted']) && $get['deleted'] !== '') {
            return $get['deleted'] . ' was deleted. Accounts that wore it now wear ' . $inUse . ', the theme in use.';
        }
        if (isset($get['used']) && is_string($get['used']) && $get['used'] === Theme::defaultKey()) {
            return $inUse . ' is now the theme in use: every account that has not chosen its own wears it.';
        }
        if (isset($get['back']) && is_string($get['back']) && Theme::has($get['back'])) {
            return Theme::get($get['back'])['label'] . ' was put back, as the CMS ships it.';
        }
        return '';
    }

    private function notHere(): void
    {
        http_response_code(404);
        $this->renderList(['There is no theme by that name.'], '', ['name' => '', 'from' => Theme::defaultKey()]);
    }

    /**
     * @param list<string>          $errors
     * @param array<string, string> $form
     */
    private function renderList(array $errors, string $said, array $form): void
    {
        $user        = Auth::user();
        $pageTitle   = 'Admin themes';
        $currentPage = 'settings-admin-themes';
        $themes      = Theme::all();
        $inUse       = Theme::defaultKey();
        $offered     = array_column(Theme::offered(), 'key');
        $wearers     = self::wearers();
        $named       = Theme::named();
        $removed     = Theme::removed();

        ob_start();
        require ROOT_PATH . '/admin/templates/settings/admin-themes.php';
        $pageContent = ob_get_clean();
        require ROOT_PATH . '/admin/templates/layout.php';
    }

    /**
     * @param array<string, mixed> $def
     * @param list<string>         $errors
     */
    private function renderEditor(string $key, array $def, array $errors, bool $saved, bool $made): void
    {
        $user        = Auth::user();
        $pageTitle   = (string) $def['name'] . ' · Admin themes';
        $currentPage = 'settings-admin-themes';
        $offered     = in_array($key, array_column(Theme::offered(), 'key'), true);
        $inUse       = $key === Theme::defaultKey();
        $shipped     = in_array($key, Theme::SHIPPED, true);
        $changed     = ThemeFile::exists($key);
        $unreadable  = $errors === [] ? ThemeFile::unreadable($key, $def) : [];

        ob_start();
        require ROOT_PATH . '/admin/templates/settings/admin-theme.php';
        $pageContent = ob_get_clean();
        require ROOT_PATH . '/admin/templates/layout.php';
    }
}
