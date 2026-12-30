<?php

declare(strict_types=1);

namespace Cms\Site;

use Cms\ContentType\Registry;
use Cms\Database\Database;
use Cms\Helpers\Asset;
use Cms\Helpers\LogNote;
use Cms\Helpers\Theme;
use Cms\Helpers\Url;
use Cms\Models\Meta;
use Cms\Models\Post;
use PDO;

/**
 * ANNOUNCEMENTS: urgent notices, promotions and closures, as content. Each is
 * an entry of a type with the Announcement archetype (`ArchetypeDefaults`),
 * which has no page of its own: its title and message, how it shows (a
 * banner across the top, a pop-up over the page, a slide-in at the corner,
 * or a slot the theme places), a tone, a link with its button's words, the
 * pages it shows on and those it never does, and the publish and unpublish
 * dates every entry has.
 *
 * WHERE THEY PRINT. `base.php` and the 404 page print `body()` straight after
 * `<body>`, as `Google::body()` is printed; a whole-page theme does the same,
 * and prints `slot('sidebar')` wherever it has a place of that name. Each
 * prints on public pages only, `body()` once a request. Their stylesheet is
 * `head()`'s, on a page that may show one: `SEO\Head::render()` and the 404
 * page print it before the theme's, so a theme's rule for the same class wins.
 * A page whose head printed none gets it beside them.
 *
 * WHAT THE SCRIPT DOES (`www/assets/js/announcements.js`). Every one that
 * may show on the page is printed hidden, newest first; the script shows the
 * first in each place that has started and not ended by the visitor's clock
 * and that this visitor has not dismissed. A dismissal is kept in the browser
 * by the announcement's id and its version, which its last change makes, so
 * a changed message shows again. A pop-up shows once, and a pop-up or a
 * slide-in waits while the consent banner (`Google`) is asking.
 *
 * ON TIME FROM A PAGE KEPT. An announcement starting within a day is printed
 * with its start, and one with an end with its end, so a page a browser or a
 * proxy kept shows it and hides it on time; a static copy carries every one
 * still to come.
 *
 * A theme restyles them by their classes (`www/assets/css/announcements.css`)
 * or draws its own from `forPath()`, and says which of them a page takes
 * (`waysOn()`): a page playing a live video is never covered by a pop-up,
 * whatever the announcement says.
 */
final class Announcements
{
    public const ARCHETYPE = 'announcement';

    /** How an announcement shows, and its words on the entry's form. */
    public const PLACEMENTS = [
        'banner'  => 'A banner across the top',
        'modal'   => 'A pop-up over the page',
        'slidein' => 'A slide-in at the corner',
        'slot'    => 'In a place the theme has',
    ];

    /** One shown each way, as a sentence names it (`themeSays()`). */
    private const ONE = ['banner' => 'a banner', 'modal' => 'a pop-up', 'slidein' => 'a slide-in', 'slot' => 'one in a slot'];

    /** The tones, and their words: each is the colour of an edge, never a background. */
    public const TONES = ['info' => 'Information', 'success' => 'Good news', 'warning' => 'Notice', 'alert' => 'Urgent'];

    /** How far ahead an announcement is printed with its start, for a page kept that long. */
    private const AHEAD = 86400;

    /** The address's question a signed-in account previews one by: `/?announcement=12`. */
    public const PREVIEW = 'announcement';

    /** @var list<array<string, mixed>>|null this request's announcements, read once */
    private static ?array $live = null;

    /** @var array<string, list<string>>|null the theme's say, `themeWays()`, read once */
    private static ?array $ways = null;

    private static bool $styled   = false;
    private static bool $assets   = false;
    private static bool $bodyDone = false;

    /** The types whose entries are announcements. @return list<string> */
    public static function types(): array
    {
        return array_map('strval', array_keys(Registry::withArchetype(self::ARCHETYPE)));
    }

    /**
     * Every announcement live now or starting within a day (in a static copy,
     * every one still to come), in the page's language, newest first, each
     * with its fields read.
     *
     * @return list<array{id: int, title: string, content: string, placement: string, slot: string, tone: string,
     *                    link: string, button: string, show_on: string, never_on: string, starts: int, ends: ?int, version: string}>
     */
    public static function live(): array
    {
        if (self::$live !== null) {
            return self::$live;
        }
        $types = self::types();
        if ($types === []) {
            return self::$live = [];
        }
        $ahead = defined('CMS_EXPORT') ? '' : ' AND p.published_at <= UTC_TIMESTAMP() + INTERVAL ' . self::AHEAD . ' SECOND';
        $stmt  = Database::getInstance()->prepare(
            'SELECT p.id, p.title, p.content, p.published_at, p.unpublish_at, p.updated_at FROM posts p'
            . ' WHERE p.post_type IN (' . implode(',', array_fill(0, count($types), '?')) . ')'
            . ' AND ' . Post::publishedSql('p') . $ahead
            . ' AND ' . Post::notEnded('p') . ' AND ' . Post::inLanguage('p')
            . ' ORDER BY p.published_at DESC, p.id DESC'
        );
        $stmt->execute($types);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $meta = Meta::getAllFor(array_map(static fn (array $r): int => (int) $r['id'], $rows));

        return self::$live = array_map(static fn (array $row): array => self::shape($row, $meta[(int) $row['id']] ?? []), $rows);
    }

    /**
     * THE ONE A SIGNED-IN ACCOUNT ASKED TO SEE (`?announcement=12`, the link
     * on its entry's screen), whatever its status and dates: shown on the page
     * whether or not it was dismissed, and never remembered. Null for anyone
     * signed out, as a private entry is.
     *
     * @return array<string, mixed>|null
     */
    public static function previewed(): ?array
    {
        $id = (int) (is_scalar($_GET[self::PREVIEW] ?? null) ? $_GET[self::PREVIEW] : 0);
        $types = self::types();
        if ($id <= 0 || $types === [] || !\Cms\Auth\Auth::check()) {
            return null;
        }
        $stmt = Database::getInstance()->prepare(
            'SELECT p.id, p.title, p.content, p.published_at, p.unpublish_at, p.updated_at FROM posts p'
            . ' WHERE p.id = ? AND p.status <> \'trash\' AND p.post_type IN (' . implode(',', array_fill(0, count($types), '?')) . ')'
        );
        $stmt->execute(array_merge([$id], $types));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : ['preview' => true] + self::shape($row, Meta::getAll($id));
    }

    /**
     * The address that previews one: the first page its Shows on names and the
     * theme lets it show on, or the front page, asking for it by its id.
     */
    public static function previewUrl(int $id, string $showOn = '', string $placement = 'banner'): string
    {
        $placement = isset(self::PLACEMENTS[$placement]) ? $placement : 'banner';
        $at        = '/';
        foreach (preg_split('/\R/', $showOn) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && !str_contains($line, '*') && preg_match('#^([a-z][a-z0-9+.-]*:|//)#i', $line) !== 1
                && in_array($placement, self::waysOn($line), true)) {
                $at = '/' . ltrim($line, '/');
                break;
            }
        }

        return Url::resolve($at) . (str_contains($at, '?') ? '&' : '?') . self::PREVIEW . '=' . $id;
    }

    /**
     * A row of `posts` and its fields, as the rest of this class reads one.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $m
     * @return array<string, mixed>
     */
    private static function shape(array $row, array $m): array
    {
        $text      = static fn (string $key): string => trim(is_scalar($m[$key] ?? null) ? (string) $m[$key] : '');
        $placement = $text('announcement_placement');
        $tone      = $text('announcement_tone');
        $placement = isset(self::PLACEMENTS[$placement]) ? $placement : 'banner';

        return [
            'id'        => (int) $row['id'],
            'title'     => (string) $row['title'],
            'content'   => (string) ($row['content'] ?? ''),
            'placement' => $placement,
            'slot'      => $text('announcement_slot'),
            'tone'      => isset(self::TONES[$tone]) ? $tone : 'info',
            'link'      => $text('announcement_link'),
            'button'    => $text('announcement_button'),
            'show_on'   => $text('announcement_show_on'),
            'never_on'  => $text('announcement_never_on'),
            'starts'    => $row['published_at'] !== null ? self::epoch((string) $row['published_at']) : 0,
            'ends'      => $row['unpublish_at'] !== null ? self::epoch((string) $row['unpublish_at']) : null,
            // ITS VERSION IS ITS LAST CHANGE, with its words and its place:
            // a dismissal of the old one does not hide the new.
            'version'   => substr(md5(implode("\0", [(string) $row['updated_at'], (string) $row['title'],
                (string) $row['content'], $placement, $text('announcement_link'), $text('announcement_button')])), 0, 12),
        ];
    }

    /**
     * The announcements that show on this address: those whose Shows on names
     * it, or names nothing, whose Never on does not, and which show in a way
     * the theme lets the page take.
     *
     * @return list<array<string, mixed>>
     */
    public static function forPath(string $path): array
    {
        $live = self::live();
        $ways = $live === [] ? [] : self::waysOn($path);

        return array_values(array_filter($live, static fn (array $a): bool => in_array($a['placement'], $ways, true)
            && ($a['show_on'] === '' || self::matches($path, $a['show_on'])) && !self::matches($path, $a['never_on'])));
    }

    /**
     * THE WAYS A PAGE TAKES ONE, of `PLACEMENTS`. The theme has the last word:
     * its theme.json names them by the page's address, written as Shows on
     * writes it, with an empty list for none at all:
     *
     *     "announcements": {"/live": ["banner", "slidein"], "/checkout": []}
     *
     * A page it does not name takes them all; one that two of its addresses
     * match takes what both allow. A translation takes what its page takes in
     * the site's own language, named there once.
     *
     * @return list<string>
     */
    public static function waysOn(string $path): array
    {
        $ways = array_keys(self::PLACEMENTS);
        $said = self::themeWays();
        if ($said === []) {
            return $ways;
        }
        $at = [$path];
        if (Language::drawn() !== '' && self::normal($path) === self::normal(Google::path())) {
            $at[] = (string) (\Cms\SEO\Head::alternates()[Language::own()] ?? $path);
        }
        foreach ($said as $address => $takes) {
            foreach ($at as $one) {
                if (self::matches($one, (string) $address)) {
                    $ways = array_values(array_intersect($ways, $takes));
                    break;
                }
            }
        }

        return $ways;
    }

    /**
     * What theme.json says, each way checked against `PLACEMENTS`: address =>
     * ways. One that is not a way is said in the log, at most hourly, and left
     * out, so a misspelt one shows less on the page and never more.
     *
     * @return array<string, list<string>>
     */
    private static function themeWays(): array
    {
        if (self::$ways !== null) {
            return self::$ways;
        }
        $out = [];
        $bad = [];
        foreach ((array) (Theme::active()['announcements'] ?? []) as $address => $ways) {
            if (!is_array($ways) || trim((string) $address) === '') {
                $bad[] = '"' . $address . '" does not name a page and a list of ways';
                continue;
            }
            $out[(string) $address] = [];
            foreach ($ways as $way) {
                if (is_string($way) && isset(self::PLACEMENTS[$way])) {
                    $out[(string) $address][] = $way;
                } else {
                    $bad[] = '"' . (is_scalar($way) ? (string) $way : gettype($way)) . '" (for ' . $address . ') is not one of '
                        . implode(', ', array_keys(self::PLACEMENTS));
                }
            }
        }
        if ($bad !== []) {
            LogNote::hourly('announcements_noted', 'Theme announcements left out: ' . implode('; ', $bad) . '.');
        }

        return self::$ways = $out;
    }

    /**
     * The pages the theme limits, as a sentence for an announcement's screen;
     * '' when it limits none.
     */
    public static function themeSays(): string
    {
        $said = [];
        foreach (self::themeWays() as $address => $ways) {
            $names  = array_map(static fn (string $way): string => self::ONE[$way], array_values(array_unique($ways)));
            $last   = array_pop($names);
            $said[] = '/' . ltrim((string) $address, '/') . ' takes '
                . ($last === null ? 'none' : ($names === [] ? $last : implode(', ', $names) . ' or ' . $last) . ' only');
        }
        $end = array_pop($said);

        return $end === null ? '' : 'This site\'s theme limits some pages: ' . ($said === [] ? $end : implode(', ', $said) . ', and ' . $end) . '.';
    }

    /**
     * Does an address match a list of them, one a line? `/` is the front
     * page; `*` alone is every page; a line ending in `*` is every page under
     * what comes before it, and that page itself (`/events/*` is the events
     * list and every event). A full address counts as its path, and case and
     * a closing slash do not count.
     */
    public static function matches(string $path, string $lines): bool
    {
        $at = self::normal($path);
        foreach (preg_split('/\R/', $lines) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if ($line === '*') {
                return true;
            }
            if (str_ends_with($line, '*')) {
                $stem = rtrim(self::normal(substr($line, 0, -1)), '/');
                if ($stem === '' || $at === $stem || str_starts_with($at, $stem . '/')) {
                    return true;
                }
                continue;
            }
            if ($at === self::normal($line)) {
                return true;
            }
        }

        return false;
    }

    /**
     * THEIR STYLESHEET, FOR THE HEAD, once a request: on a public page that
     * may show one, before the theme's own (`SEO\Head::render()`). Linked in
     * the body it came last, and a theme's rule for a banner lost to it.
     */
    public static function head(?string $path = null): string
    {
        if (self::$styled || !Google::isPublic()) {
            return '';
        }
        $path  ??= Google::path();
        $preview = self::previewed();
        if (self::forPath($path) === [] && ($preview === null || !in_array($preview['placement'], self::waysOn($path), true))) {
            return '';
        }

        return self::stylesheet() . "\n";
    }

    /**
     * A PAGE'S ANNOUNCEMENTS, for straight after `<body>`: every banner,
     * pop-up and slide-in that may show on it (a slot's are `slot()`'s), each
     * hidden until the script shows it, and the script and stylesheet. Once
     * a request, on public pages only; nothing on a page with none.
     */
    public static function body(?string $path = null): string
    {
        if (self::$bodyDone || !Google::isPublic()) {
            return '';
        }
        self::$bodyDone = true;

        // THE ONE PREVIEWED comes first in its place, and only once, where the
        // theme lets it show at all.
        $path  ??= Google::path();
        $preview = self::previewed();
        $html    = $preview !== null && $preview['placement'] !== 'slot' && in_array($preview['placement'], self::waysOn($path), true)
            ? self::markup($preview) : '';
        foreach (self::forPath($path) as $a) {
            if ($a['placement'] !== 'slot' && $a['id'] !== ($preview['id'] ?? null)) {
                $html .= self::markup($a);
            }
        }

        return $html === '' ? '' : self::assets() . $html;
    }

    /**
     * The announcements for a place the theme has, by its name: what a
     * template prints there (`<?= \Cms\Site\Announcements::slot('sidebar') ?>`).
     */
    public static function slot(string $name, ?string $path = null): string
    {
        if (!Google::isPublic()) {
            return '';
        }
        $path  ??= Google::path();
        $preview = self::previewed();
        $html    = $preview !== null && $preview['placement'] === 'slot' && $preview['slot'] === $name && in_array('slot', self::waysOn($path), true)
            ? self::markup($preview) : '';
        foreach (self::forPath($path) as $a) {
            if ($a['placement'] === 'slot' && $a['slot'] === $name && $a['id'] !== ($preview['id'] ?? null)) {
                $html .= self::markup($a);
            }
        }

        return $html === '' ? '' : self::assets() . $html;
    }

    /** Forget what this request read and printed, for one that draws a second page. */
    public static function reset(): void
    {
        self::$live     = null;
        self::$ways     = null;
        self::$styled   = false;
        self::$assets   = false;
        self::$bodyDone = false;
    }

    /**
     * One announcement, hidden. A pop-up is the browser's own dialog, shown
     * with showModal(): the focus kept inside it and Escape to close are the
     * browser's. A banner, a slide-in and a slot are regions of the page,
     * named by their titles, and printed first in it so a screen reader comes
     * to them first.
     *
     * @param array<string, mixed> $a
     */
    private static function markup(array $a): string
    {
        $e      = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $id     = 'cms-announcement-' . (int) $a['id'];
        $place  = (string) $a['placement'];
        $words  = trim(Post::renderedContent(['content' => (string) $a['content']]));
        $link   = $a['link'] !== '' ? Url::resolve((string) $a['link']) : '';
        $button = $a['button'] !== '' ? (string) $a['button'] : Words::of('announcement_more');
        $named  = ' aria-labelledby="' . $id . '-title"' . ($words !== '' ? ' aria-describedby="' . $id . '-message"' : '');
        $data   = ' data-cms-announcement="' . (int) $a['id'] . '" data-version="' . $e((string) $a['version']) . '"'
                . ' data-placement="' . $e($place) . '"' . ($place === 'slot' ? ' data-slot="' . $e((string) $a['slot']) . '"' : '')
                . ' data-starts="' . (int) $a['starts'] . '"' . ($a['ends'] !== null ? ' data-ends="' . (int) $a['ends'] . '"' : '')
                . (!empty($a['preview']) ? ' data-preview' : '');
        $class  = 'cms-announcement cms-announcement--' . $place . ' cms-announcement--' . $e((string) $a['tone']);
        $inner  = '<div class="cms-announcement__body">'
                . '<h2 class="cms-announcement__title" id="' . $id . '-title">' . $e((string) $a['title']) . '</h2>'
                . ($words !== '' ? '<div class="cms-announcement__message" id="' . $id . '-message">' . $words . '</div>' : '')
                . ($link !== '' ? '<p class="cms-announcement__action"><a class="cms-announcement__link" href="' . $e($link) . '">' . $e($button) . '</a></p>' : '')
                . '</div>'
                . '<button type="button" class="cms-announcement__close" data-cms-announcement-close aria-label="' . $e(Words::of('announcement_dismiss')) . '">'
                . '<span aria-hidden="true">&times;</span></button>';

        return $place === 'modal'
            ? '<dialog class="' . $class . '"' . $named . $data . '>' . $inner . '</dialog>'
            : '<div class="' . $class . '" role="region"' . $named . $data . ' hidden>' . $inner . '</div>';
    }

    /** Their stylesheet's link, once a page. */
    private static function stylesheet(): string
    {
        if (self::$styled) {
            return '';
        }
        self::$styled = true;

        return '<link rel="stylesheet" href="' . htmlspecialchars(Asset::sitePath('assets/css/announcements.css'), ENT_QUOTES, 'UTF-8') . '">';
    }

    /** The script, once a page, and the stylesheet where the head did not print it. */
    private static function assets(): string
    {
        if (self::$assets) {
            return '';
        }
        self::$assets = true;

        return self::stylesheet()
             . '<script src="' . htmlspecialchars(Asset::sitePath('assets/js/announcements.js'), ENT_QUOTES, 'UTF-8') . '" defer></script>';
    }

    /**
     * An address as a path from the site's root, in lower case, with no
     * closing slash. A full one, as copied from the browser, loses the
     * folder a site in one has, as the page's own path does (`Google::path()`).
     */
    private static function normal(string $address): string
    {
        $address = trim($address);
        $path    = (string) (parse_url($address, PHP_URL_PATH) ?? '');
        $base    = defined('BASE_PATH') ? rtrim((string) BASE_PATH, '/') : '';
        if ($base !== '' && preg_match('#^[a-z][a-z0-9+.-]*://#i', $address) === 1
            && ($path === $base || str_starts_with($path, $base . '/'))) {
            $path = substr($path, strlen($base));
        }

        return '/' . trim(mb_strtolower(rawurldecode($path)), '/');
    }

    /** A stored UTC moment as seconds since 1970. */
    private static function epoch(string $utc): int
    {
        $at = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $utc, new \DateTimeZone('UTC'));

        return $at !== false ? $at->getTimestamp() : 0;
    }
}
