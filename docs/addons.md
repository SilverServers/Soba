# Writing an add-on

An add-on is a folder of your own code that adds screens to the admin, pages to the public site, files and tables, without changing a file of the CMS. It is installed by putting its folder in `admin/addons/`, and turned on and off on Tools → Add-ons. Updates never touch it: an update package that carries anything in `admin/addons/` is refused, and the folder, its data, its public files and its tables are left exactly as they were.

The CMS has no hooks. An add-on cannot change what the CMS's own screens or pages do; it adds its own beside them, through the sockets below, and calls the CMS through one class, `Cms\Addons\Addon`. That class is kept from release to release, and a change to it is named in the release text. Code that reaches into the CMS's other classes does so at its own risk.

## The folder

```
admin/addons/notice-board/
├── addon.php            what the add-on is: required
├── admin.php            a screen's entry (any name, named in addon.php)
├── public.php           a public page's entry (any name, named in addon.php)
├── assets/              files its screens load: CSS, scripts, pictures, fonts
├── migrations/          its tables: 001_notices.sql, 002_….sql, run in name order
└── uninstall.sql        run when it is deleted: drop its tables
```

The folder's name is the add-on's name in the CMS: lower-case letters, digits and hyphens, beginning with a letter, at most 50 characters. Nothing else in the folder is ever served: only what an entry prints and what is in `assets/`.

## addon.php

It returns an array, and does nothing else. Nothing may come before `<?php`: a file with a blank line or a byte-order mark first is never run, and Tools → Add-ons says why. Whatever it prints is thrown away, and an error in it is shown on its row instead of stopping the site. Only an active add-on's addon.php is read on a request, and every one on Tools → Add-ons.

```php
<?php

declare(strict_types=1);

return [
    'name'         => 'Notice board',
    'description'  => 'Short notices written in the admin and shown at /notices.',
    'version'      => '1.0.0',
    'author'       => 'Your name',
    'author_url'   => 'https://example.com',
    'url'          => 'https://example.com/notice-board',
    'requires'     => '0.8.6',
    'requires_php' => '8.2',
    'screens'      => [
        ['label' => 'Notices', 'path' => 'notices', 'icon' => 'note-sticky', 'role' => 'editor', 'frame' => true, 'entry' => 'admin.php'],
    ],
    'public'       => [
        'notices' => 'public.php',
    ],
    'site_text'    => [
        'Notices' => [
            'closed' => ['Closed notices', 'The heading over the old ones', 'Avis clos'],
            'left'   => ['{n} days left', 'Beside a notice that ends'],
        ],
    ],
];
```

| Key | |
|---|---|
| `name` | Required. What Tools → Add-ons calls it. |
| `version` | Required. Numbers with dots, such as `1.0.0`, with an optional suffix (`2.0.0-beta.1`). |
| `description` | One line under its name. |
| `author`, `author_url` | Who wrote it, and a web address for them. |
| `url` | Its own web page, shown as Visit its site. |
| `requires` | The earliest release of the CMS it runs on. On an older one it cannot be activated, and its row says why. |
| `requires_php` | The earliest PHP it runs on. |
| `screens` | Its admin screens: a list, one array each (below). |
| `public` | Its public pages: each address it answers, and the file in its folder that answers it. |
| `site_text` | The words its public pages print, for the site to change on Settings → Site text (below). |

A key the CMS does not know is noted on its row and otherwise ignored, so a misspelt key is seen. An address in `author_url` or `url` that is not a web address is dropped.

## Screens

Each screen is a site tool's row with the file that answers it:

| Key | |
|---|---|
| `label` | Required. Its name in the sidebar and on Tools. |
| `path` | Required. Its address, `/admin/tools/{path}`: lower-case letters, digits and hyphens. Not one of the CMS's own Tools pages, and not one a site tool or another add-on has. |
| `entry` | Required. The PHP file in its folder that answers, such as `admin.php` or `screens/notices.php`. |
| `role` | Who may open it: `author`, `editor` or `admin` (the default), or a higher role. The sidebar shows it only to them. |
| `icon` | Its icon in the sidebar, by the name of one the admin draws. |
| `place` | `tools` (the default) puts it in the sidebar under Tools; `top` puts it among the lead rows under Dashboard. |
| `frame` | `true` draws it inside the admin's frame (below). Without it, the entry prints its whole page. |
| `csrf` | `false` only for an address another service posts to, such as a webhook, which then checks its sender itself. |

Every address under `/admin/tools/{path}/` goes to its entry, which serves what it will, with the admin's door in front of it: the sign-in, the role, the addresses Security → Protection blocks, the admin's headers, and a line in Security → Activity and alerts → Changes for each POST that changes the database. Every POST must carry the form token (`Addon::tokenField()` in a form, or the `X-CSRF-Token` header from a script); one without it is refused before the entry runs.

A screen with `'frame' => true` returns its page and the CMS draws it in the frame, with its sidebar row lit and its lines from `Addon::flash()` above it. Its markup uses the admin's own classes (`form-card`, `label`, `input`, `btn`, `list` and the rest) and its template functions, such as `h()` and `icon()`:

```php
<?php

declare(strict_types=1);

use Cms\Addons\Addon;

$db = Addon::db();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $body = trim((string) ($_POST['body'] ?? ''));
    if ($body !== '') {
        $db->prepare('INSERT INTO addon_notice_board_notices (body, created_at) VALUES (:b, NOW())')->execute([':b' => $body]);
        Addon::flash('The notice is up.');
    }
    header('Location: ' . Addon::url(), true, 303);
    exit;
}

$items = '';
foreach ($db->query('SELECT body FROM addon_notice_board_notices ORDER BY id DESC')->fetchAll(PDO::FETCH_COLUMN) as $body) {
    $items .= '<li>' . h((string) $body) . '</li>';
}
$html = '<ul>' . $items . '</ul>'
    . '<form method="post" action="' . h(Addon::url()) . '">' . Addon::tokenField()
    . '<label class="label" for="nb-body">A new notice</label><input class="input" id="nb-body" name="body">'
    . '<button class="btn btn--primary" type="submit">Put it up</button></form>';

return Addon::page('Notices', $html, ['subtitle' => 'Shown at ' . Addon::pageUrl()]);
```

A screen without the frame prints its own page. `Addon::appearance()` gives it the signed-in user's admin theme (the values for `<html>`, the stylesheets, and `style`, rules to print in a `<style>` after them, which keep a button to the accent of a site's own theme), and `Addon::flashes()` its lines, so it can look like the admin.

What it prints is sent as it is in either case, so a screen's own actions can answer with JSON from the same entry.

### Its assets

The CMS serves its screens' `assets/` folder at `/admin/tools/{path}/assets/…`, to whoever may open the screen: CSS, scripts, JSON, text, pictures, fonts, PDFs, audio and video, by their extension, and nothing else (never PHP, never a dot file, never a path that climbs out). `Addon::asset('board.css')` gives the address with the file's version in it, so the browser keeps it a year and fetches it again when it changes.

## Public pages

`'public' => ['notices' => 'public.php']` hands `/notices` and every address under it to `public.php`, through the CMS's front controller. The address is lower-case letters, digits and hyphens, beginning with a letter, and it must be free: Activate refuses one the CMS answers itself, a folder or file in `www/`, a Content Type's or taxonomy's address, a top-level page's, an address the site's own router serves, or another add-on's. While the add-on is active, pages, types, taxonomies and redirects refuse its address in turn. On a site whose own router sits in front of the CMS, the CMS claims it there too (`Site\Front::owns()`).

`Addon::rest()` is what follows the address: `''` at `/notices`, `2026/spring` at `/notices/2026/spring/`. It is the visitor's text: check it before using it. `Addon::notFound()` answers a plain 404 for anything it does not serve. A public page is sent with the headers every public page has; it is never in the admin's frame, and draws its own page.

`Addon::user()` tells a public page who is signed in to the admin, if anyone, without starting a session for visitors who have none. A public page's own form checks its token with `Addon::tokenValid()`.

## The words it prints

A heading, a button or a message on a public page is a phrase the site's owner can reword and translate, on Settings → Site text, beside the CMS's own and the theme's. List each under `site_text` in groups, and print it with `Addon::say()`:

```php
<h2><?= Addon::say('closed') ?></h2>
<p><?= Addon::say('left', ['n' => $days]) ?></p>
```

A phrase is its English, where a visitor sees it, and its French; the last two can be left out, and for other languages the third is a list (`['fr' => 'Avis clos', 'es' => 'Avisos cerrados']`). Its key is lower-case letters, digits and `_`, and a name in braces is filled in from the second argument. `Addon::say()` gives the site's own wording for the page's language, else the one that ships, escaped. A row that is not a phrase is left out, and the add-on's row on Tools → Add-ons says which. What a site typed is kept while the add-on is deactivated, and deleted with it.

## Files

| | Where | Served |
|---|---|---|
| `Addon::data('shares/a.json')` | `admin/addon-data/{name}/`, outside the web root | Never, except by its own code |
| `Addon::files('notices.txt')` | `www/site/addons/{name}/` | By the web server, at `Addon::filesUrl('notices.txt')` |

Each folder is made the first time it is asked for. The public folder cannot run a script, as `www/uploads/` cannot. `Addon::sendFile($file, ['download' => 'notices.txt'])` sends a file of its own with its type, its length and caching, from a screen or a public page: for a file in its data folder that only some people may have.

Both folders are kept when the add-on's folder is replaced by its next version, and deleted with it.

## Tables

Its `migrations/` folder holds `.sql` files, run in name order by the CMS's own migrator when the add-on is activated, and after that by every request, update and `admin/bin/migrate.php` run that finds a new one, so the next version of an add-on adds a file such as `002_add_pinned.sql` and it runs once. Each is recorded as `addon/{name}/{file}`, apart from the CMS's own, so an update never counts it as a newer release's.

A migration that fails stops its own add-on, never the site: the add-on is deactivated on the request, update or run that tried it, the PHP error log says why once, and Tools → Add-ons says so on its next visit. The CMS's own migrations and other add-ons' go on, and the files after it wait. Put the file right, then activate the add-on again.

Name its tables `addon_{name}_…`, with hyphens as underscores (`addon_notice_board_notices`): a name the CMS will never use. Use `CREATE TABLE IF NOT EXISTS`, and write SQL that MySQL and MariaDB both run.

`Addon::db()` is the CMS's database connection. Use prepared statements for anything a person typed.

`uninstall.sql` runs when the add-on is deleted: drop its tables there.

## Settings

`Addon::option('key')` and `Addon::setOption('key', 'value')` keep settings of its own in the CMS's settings, under `addon:{name}:key`. They are deleted with it.

## Activate, Deactivate, Delete

Tools → Add-ons is for administrators. It lists every folder in `admin/addons/` by name, with its state, what it adds, and why one cannot be used.

- **Activate** checks what it claims (its screens' paths, its public addresses), runs its migrations, and turns it on. If a migration fails, it stays off and says why.
- **Deactivate** takes its screens and public pages away. Its tables, data, public files and settings stay, ready for when it is activated again.
- **Delete**, for an inactive add-on, runs its `uninstall.sql`, removes its migrations' records, its settings and what was typed for its phrases, and deletes its data folder, its public files and its own folder. It cannot be undone.

An add-on whose folder is removed while it is active is left out of every request, and the next visit to Tools → Add-ons deactivates it and says so.

The same is done from the command line:

```
php admin/bin/addons.php list
php admin/bin/addons.php activate notice-board
php admin/bin/addons.php deactivate notice-board
php admin/bin/addons.php delete notice-board --yes
```

## A new version of an add-on

Replace its folder with the new one. Its data, public files, tables and settings are kept, and any new migration runs on the next request. A screen or public address it did not have before is not served until it is checked: its row on Tools → Add-ons says so, and Deactivate, then Activate, checks it, refusing one that is taken.

## Calls

| Call | |
|---|---|
| `Addon::name()` | Its folder's name. |
| `Addon::path('lib/store.php')` | A file in its folder. |
| `Addon::data($rel)`, `Addon::files($rel)`, `Addon::filesUrl($rel)` | Its private folder, its public folder, and a public file's address. |
| `Addon::url($sub)`, `Addon::pageUrl($sub)`, `Addon::rest()` | Its screen's address, its public page's, and what follows either in this request. |
| `Addon::asset($rel)` | An asset of its screen, with its version. |
| `Addon::user()`, `Addon::can('editor')` | Who is signed in (id, username, display name, email, role), and whether they have a role. |
| `Addon::token()`, `Addon::tokenField()`, `Addon::tokenValid()` | The form token, as a hidden field, and whether this request carried it. |
| `Addon::flash($message)`, `Addon::flashes()` | A line for its next screen, and the lines waiting. |
| `Addon::page($title, $html, $opts)` | A page for the admin's frame. |
| `Addon::appearance()` | The signed-in user's admin theme, for a screen that draws its own page. |
| `Addon::sendFile($file, $opts)`, `Addon::notFound()` | A file with its type and caching; a plain 404. |
| `Addon::say($key, $fill)` | One of its phrases, as Settings → Site text has it. |
| `Addon::db()`, `Addon::option($key)`, `Addon::setOption($key, $value)` | The database, and settings of its own. |
| `Addon::log($line)` | A line in the PHP error log, named for the add-on. |
