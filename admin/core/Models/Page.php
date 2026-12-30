<?php

declare(strict_types=1);

namespace Cms\Models;

use Cms\Database\Database;
// ── CONTENT IS SANITISED HERE, AT THE MODEL, AND NOT IN THE CONTROLLER ──────
// `templates/page.php` emits content UNESCAPED — deliberately, because a body is
// meant to contain markup — so whatever is in this column reaches every
// visitor's browser verbatim.
//
// Several paths write it — the admin's own screens, the assistant's applier,
// import. Sanitising in the controllers would mean the guarantee holds for the
// paths somebody remembered, and a new writer added next year is a hole nobody
// notices — this is "one path in" applied to safety rather than to management.
//
// `Sanitizer::clean()` is idempotent, so cleaning content that is already
// clean costs a parse and changes nothing.
use Cms\Html\Sanitizer;
use PDO;

/**
 * Page model — hierarchical static pages (About, Contact, Services, etc.)
 * Separate from the posts/CPT system. No custom fields in v1.
 *
 * A PAGE UNDER ANOTHER IS AT THAT PAGE'S ADDRESS, THEN ITS OWN. `parent_id`
 * names the page above it, and `pathOf()` gives the part of every page above
 * it, outermost first, and then its own (`about/team`): the one place a
 * page's place among the others is turned into a path, which
 * `Url::pageOfPath()` puts its language's prefix on. A slug stays unique
 * within its language whatever a page is under, so the last part of an
 * address names one page, and the public controller finds it by that.
 */
class Page
{
    /**
     * EVERY PAGE'S PLACE, read once a request and only when a page that is
     * under another, or a row read without its parent, is asked about: its id
     * to its slug, the id of the page above it (0 for none) and its language.
     *
     * @var array<int, array{0: string, 1: int, 2: string}>|null
     */
    private static ?array $places = null;

    /** @return array<int, array{0: string, 1: int, 2: string}> */
    private static function places(): array
    {
        // With no database set up there is no map, and a row that does not
        // say its parent is taken to have none: a tool builds an address.
        if (self::$places === null && !Database::initialized()) {
            return [];
        }
        if (self::$places === null) {
            self::$places = [];
            foreach (Database::getInstance()->query('SELECT id, slug, parent_id, lang FROM pages')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                self::$places[(int) $row['id']] = [(string) $row['slug'], (int) ($row['parent_id'] ?? 0), (string) $row['lang']];
            }
        }

        return self::$places;
    }

    /** Forget every page's place: a page was made, saved, trashed, restored or deleted. */
    public static function forgetPlaces(): void
    {
        self::$places = null;
    }

    /**
     * A PAGE'S PATH: the part of each page above it, outermost first, then
     * its own (`about/team`; a page under none, its slug alone). No slash at
     * either end and no language: `Url::pageOfPath()` makes the address.
     *
     * The page above is `parent_id` when the row has it. A row read without
     * it (a list that selects a few columns) is found by its id, or by its
     * slug in its language, which names one page. A page above that is in the
     * trash still gives its part: the address does not change while it is
     * there. A chain that comes back on itself stops where it would repeat.
     *
     * @param array<string, mixed> $page a row of `pages`, or part of one
     */
    public static function pathOf(array $page): string
    {
        $slug = (string) ($page['slug'] ?? '');
        $id   = (int) ($page['id'] ?? 0);
        if (array_key_exists('parent_id', $page)) {
            $above = (int) ($page['parent_id'] ?? 0);
        } else {
            $places = self::places();
            if ($id === 0) {
                foreach ($places as $at => $place) {
                    if ($place[0] === $slug && $place[2] === (string) ($page['lang'] ?? '')) {
                        $id = $at;
                        break;
                    }
                }
            }
            $above = $places[$id][1] ?? 0;
        }
        if ($above === 0) {
            return $slug;
        }

        $places = self::places();
        $parts  = [$slug];
        $seen   = [$id => true];
        while ($above !== 0 && isset($places[$above]) && !isset($seen[$above])) {
            $seen[$above] = true;
            array_unshift($parts, $places[$above][0]);
            $above = $places[$above][1];
        }

        return implode('/', $parts);
    }

    /**
     * The pages above this one, outermost first, each a whole row: for what
     * names them (a breadcrumb).
     *
     * @param array<string, mixed> $page a row of `pages`
     * @return list<array<string, mixed>>
     */
    public static function above(array $page): array
    {
        $places = self::places();
        $out    = [];
        $seen   = [(int) ($page['id'] ?? 0) => true];
        $above  = (int) ($page['parent_id'] ?? 0);
        while ($above !== 0 && isset($places[$above]) && !isset($seen[$above])) {
            $seen[$above] = true;
            $row = self::find($above);
            if ($row !== null) {
                array_unshift($out, $row);
            }
            $above = $places[$above][1];
        }

        return $out;
    }

    /**
     * The ids of every page under this one, at any depth: the pages it may
     * not be put under, and those whose address moves when its own does.
     *
     * @return list<int>
     */
    public static function below(int $id): array
    {
        $children = [];
        foreach (self::places() as $at => $place) {
            $children[$place[1]][] = $at;
        }
        $out   = [];
        $queue = $children[$id] ?? [];
        while ($queue !== []) {
            $at = array_shift($queue);
            if ($at === $id || in_array($at, $out, true)) {
                continue;
            }
            $out[] = $at;
            array_push($queue, ...($children[$at] ?? []));
        }

        return $out;
    }

    /**
     * THE PAGE AN ADDRESS ENDS AT, as a request for it does: the page its
     * last part names, in the second language when the address is under that
     * language's prefix, wherever that page is. The page answers at its own
     * address and every other one that ends in its part is sent there
     * (`Public\PageController`). Null when the part names no page.
     *
     * @param string $path a path of this site: `/about/team`, `/fr/a-propos`
     */
    public static function endsAt(string $path): ?int
    {
        $parts  = array_values(array_filter(explode('/', mb_strtolower(rawurldecode($path))), 'strlen'));
        $second = \Cms\Site\Language::prefix();
        $lang   = '';
        if ($second !== '' && ($parts[0] ?? '') === $second) {
            $lang = $second;
            array_shift($parts);
        }
        if ($parts === []) {
            return null;
        }
        $last = (string) end($parts);
        foreach (self::places() as $id => $place) {
            if ($place[2] === $lang && mb_strtolower($place[0]) === $last) {
                return $id;
            }
        }

        return null;
    }

    /** Is this path the page's own address? `$path` as `endsAt()` takes it. */
    public static function isAt(int $id, string $path): bool
    {
        $place = self::places()[$id] ?? null;
        if ($place === null) {
            return false;
        }
        $own = \Cms\Helpers\Url::pageOfPath(['id' => $id, 'slug' => $place[0], 'parent_id' => $place[1] !== 0 ? $place[1] : null, 'lang' => $place[2]]);

        return mb_strtolower(trim($own, '/')) === mb_strtolower(trim(rawurldecode($path), '/'));
    }

    /**
     * Return all pages as a flat list ordered by menu_order, then title.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function all(): array
    {
        $pdo  = Database::getInstance();
        $stmt = $pdo->query(
            "SELECT p.*, " . \Cms\Models\User::nameSql('u') . " AS author_name,
                    parent.title AS parent_title
             FROM pages p
             JOIN users u ON u.id = p.author_id
             LEFT JOIN pages parent ON parent.id = p.parent_id
             WHERE p.status != 'trash'
             ORDER BY p.menu_order ASC, p.title ASC"
        );
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Return all trashed pages, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function allTrashed(): array
    {
        $pdo  = Database::getInstance();
        $stmt = $pdo->query(
            "SELECT p.*, " . \Cms\Models\User::nameSql('u') . " AS author_name,
                    parent.title AS parent_title
             FROM pages p
             JOIN users u ON u.id = p.author_id
             LEFT JOIN pages parent ON parent.id = p.parent_id
             WHERE p.status = 'trash'
             ORDER BY p.created_at DESC"
        );
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Count trashed pages.
     */
    public static function countTrashed(): int
    {
        $pdo  = Database::getInstance();
        $stmt = $pdo->query("SELECT COUNT(*) FROM pages WHERE status = 'trash'");
        return (int) $stmt->fetchColumn();
    }

    /**
     * Move a page to the trash (sets status = 'trash').
     */
    public static function trash(int $id): void
    {
        $pdo  = Database::getInstance();
        $stmt = $pdo->prepare("UPDATE pages SET status = 'trash' WHERE id = :id");
        $stmt->execute([':id' => $id]);
        self::forgetPlaces();
    }

    /**
     * Restore a page from the trash (sets status = 'private').
     */
    public static function restore(int $id): bool
    {
        $pdo  = Database::getInstance();
        $stmt = $pdo->prepare("UPDATE pages SET status = 'private' WHERE id = :id AND status = 'trash'");
        $stmt->execute([':id' => $id]);
        self::forgetPlaces();

        return $stmt->rowCount() > 0;
    }

    /**
     * Find a page by ID. Returns null if not found.
     *
     * @return array<string, mixed>|null
     */
    public static function find(int $id): ?array
    {
        $pdo  = Database::getInstance();
        $stmt = $pdo->prepare(
            'SELECT p.*, ' . \Cms\Models\User::nameSql('u') . ' AS author_name
             FROM pages p
             JOIN users u ON u.id = p.author_id
             WHERE p.id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $row : null;
    }

    /**
     * Find a live page by slug for the public frontend.
     * Returns pages with status published, unlisted, password, members or private.
     *
     * Its `author_name` is the PUBLIC byline (`User::bylineSql()`), as on every
     * public query in `Post`: this row is what the page's JSON-LD and the theme
     * are built from, and with `nameSql()` here an author with no display name
     * put their sign-in name in the source of every page they wrote.
     *
     * A slug is unique within its language: the one in `$lang`, or, when it is
     * null, in the page being drawn's (`Post::inLanguage()`).
     *
     * @return array<string, mixed>|null
     */
    public static function findBySlug(string $slug, ?string $lang = null): ?array
    {
        $pdo  = Database::getInstance();
        $stmt = $pdo->prepare(
            "SELECT p.*, " . \Cms\Models\User::bylineSql('u') . " AS author_name
             FROM pages p
             JOIN users u ON u.id = p.author_id
             WHERE p.slug = :slug AND p.status IN ('published', 'unlisted', 'password', 'members', 'private')
               AND " . \Cms\Models\Post::inLanguage('p', $lang) . "
             LIMIT 1"
        );
        $stmt->execute([':slug' => $slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $row : null;
    }

    /**
     * Insert a new page. Returns the new page's ID.
     *
     * @param array<string, mixed> $data
     */
    public static function create(array $data): int
    {
        $pdo  = Database::getInstance();
        $stmt = $pdo->prepare(
            'INSERT INTO pages
                 (parent_id, title, slug, lang, translation_of, content, excerpt, menu_order, status, unpublish_at,
                  password_hash, members_course_id, featured_image_id, seo_title, meta_description, author_id)
             VALUES
                 (:parent_id, :title, :slug, :lang, :translation_of, :content, :excerpt, :menu_order, :status, :unpublish_at,
                  :password_hash, :members_course_id, :featured_image_id, :seo_title, :meta_description, :author_id)'
        );
        $lang = \Cms\Site\Language::checked((string) ($data['lang'] ?? ''));
        $stmt->execute([
            ':parent_id'         => $data['parent_id']         ?? null,
            ':title'             => $data['title'],
            ':slug'              => $data['slug'],
            // '' the site's own language; a translation names its own and the
            // page it translates.
            ':lang'              => $lang,
            ':translation_of'    => !empty($data['translation_of']) ? (int) $data['translation_of'] : null,
            ':content'           => Sanitizer::clean((string) ($data['content'] ?? '')),
            // A SUMMARY IS PLAIN TEXT, as an entry's excerpt is (migration 135).
            ':excerpt'           => \Cms\Models\Post::cleanExcerpt($data['excerpt'] ?? null),
            ':menu_order'        => $data['menu_order']        ?? 0,
            ':status'            => $data['status']            ?? 'private',
            ':unpublish_at'      => self::unpublishAt($data['unpublish_at'] ?? null),
            ':password_hash'     => $data['password_hash']     ?? null,
            // MEMBERS OF ONE COURSE, for a page for members (migration 155).
            ':members_course_id' => !empty($data['members_course_id']) ? (int) $data['members_course_id'] : null,
            ':featured_image_id' => !empty($data['featured_image_id']) ? (int) $data['featured_image_id'] : null,
            ':seo_title'         => trim($data['seo_title']    ?? '') ?: null,
            ':meta_description'  => trim($data['meta_description'] ?? '') ?: null,
            ':author_id'         => $data['author_id'],
        ]);
        $id = (int) $pdo->lastInsertId();
        self::forgetPlaces();

        // ── AUTO ADD PAGES, AND IT HANGS OFF THE INSERT, NOT OFF A SCREEN ───
        // A menu with `auto_add_pages` set collects every new top-level page.
        // Hung here rather than in `PageController::handleCreate()` because this
        // method is the ONE PATH IN — the admin, the importer and the assistant's
        // applier all reach a page through it, and a hook on one screen would
        // mean an imported page quietly skipped the menu that had asked for
        // every page.
        //
        // TOP-LEVEL ONLY. A child page joining the navigation at the top level is
        // not what "add new pages to this menu" means to anybody, and nesting it
        // under its parent assumes the parent is in that menu at all.
        //
        // IN THE SITE'S OWN LANGUAGE ONLY: a page in the second language is
        // never put in a menu on its own. Nor is an Unlisted one.
        if (empty($data['parent_id']) && $lang === '' && ($data['status'] ?? '') !== Post::UNLISTED) {
            MenuItem::autoAddPage($id, (string) $data['title']);
        }

        return $id;
    }

    /**
     * Update an existing page.
     *
     * The unpublish date and the summary are written only when `$data` names
     * them: the page's screen does, and a caller that knows nothing of them
     * (an import, the assistant) leaves what the owner set alone.
     *
     * @param array<string, mixed> $data
     */
    public static function update(int $id, array $data): void
    {
        $pdo    = Database::getInstance();
        $ending = array_key_exists('unpublish_at', $data);
        $summed = array_key_exists('excerpt', $data);
        // ITS COURSE, for a page for members, only when named: the screen
        // names it, and an import or the assistant leaves it alone.
        $coursed = array_key_exists('members_course_id', $data);
        $stmt   = $pdo->prepare(
            'UPDATE pages
             SET parent_id         = :parent_id,
                 title             = :title,
                 slug              = :slug,
                 content           = :content,
                 menu_order        = :menu_order,
                 status            = :status,
                 ' . ($ending ? 'unpublish_at      = :unpublish_at,' : '') . '
                 ' . ($summed ? 'excerpt           = :excerpt,' : '') . '
                 ' . ($coursed ? 'members_course_id = :members_course_id,' : '') . '
                 password_hash     = :password_hash,
                 featured_image_id = :featured_image_id,
                 seo_title         = :seo_title,
                 meta_description  = :meta_description
             WHERE id = :id'
        );
        $stmt->execute(($ending ? [':unpublish_at' => self::unpublishAt($data['unpublish_at'])] : [])
            + ($summed ? [':excerpt' => \Cms\Models\Post::cleanExcerpt($data['excerpt'])] : [])
            + ($coursed ? [':members_course_id' => !empty($data['members_course_id']) ? (int) $data['members_course_id'] : null] : []) + [
            ':parent_id'         => $data['parent_id']         ?? null,
            ':title'             => $data['title'],
            ':slug'              => $data['slug'],
            ':content'           => Sanitizer::clean((string) ($data['content'] ?? '')),
            ':menu_order'        => $data['menu_order']        ?? 0,
            ':status'            => $data['status']            ?? 'private',
            ':password_hash'     => $data['password_hash']     ?? null,
            ':featured_image_id' => !empty($data['featured_image_id']) ? (int) $data['featured_image_id'] : null,
            ':seo_title'         => trim($data['seo_title']    ?? '') ?: null,
            ':meta_description'  => trim($data['meta_description'] ?? '') ?: null,
            ':id'                => $id,
        ]);
        self::forgetPlaces();
    }

    /**
     * THE ONE RULE for "a visitor can see this page in a list": published,
     * not taken off by its unpublish date (`Post::notEnded()`, the same
     * clause), and in the language of the list: the page being drawn's, or
     * `$lang` (`Post::inLanguage()`). As SQL, for a WHERE clause; `$alias` is
     * a literal the caller writes.
     */
    public static function live(string $alias = '', ?string $lang = null): string
    {
        $a = $alias !== '' ? $alias . '.' : '';
        return "{$a}status = 'published' AND " . \Cms\Models\Post::notEnded($alias)
            . ' AND ' . \Cms\Models\Post::inLanguage($alias, $lang);
    }

    /**
     * A PAGE ANYONE CAN READ AT ITS ADDRESS, as SQL: `live()`, or Unlisted on
     * the same unpublish date and in the same language. For a page looked up
     * by its address or chosen by a setting, never for a list, which asks
     * `live()`. Of a row in hand, `Post::reachable()`.
     */
    public static function reachableSql(string $alias = '', ?string $lang = null): string
    {
        $a = $alias !== '' ? $alias . '.' : '';
        return "{$a}status IN ('published', '" . Post::UNLISTED . "') AND " . Post::notEnded($alias)
            . ' AND ' . Post::inLanguage($alias, $lang);
    }

    /**
     * Is the front page's own Page Unlisted, in `$lang` (null: the language
     * being drawn)? The front page then asks search engines to leave it out,
     * and the sitemap does.
     */
    public static function frontUnlisted(?string $lang = null): bool
    {
        $stmt = Database::getInstance()->prepare(
            "SELECT 1 FROM pages WHERE slug = :slug AND status = '" . Post::UNLISTED . "' AND " . self::reachableSql('', $lang) . ' LIMIT 1'
        );
        $stmt->execute([':slug' => \Cms\Helpers\Url::FRONT_PAGE]);

        return $stmt->fetchColumn() !== false;
    }

    /** An unpublish date as stored: a UTC date and time, or null for none. */
    private static function unpublishAt(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * Check whether a slug is already taken in the pages table, within
     * `$lang` ('' the site's own language).
     * Pass $excludeId when editing an existing page (exclude self).
     */
    public static function slugExists(string $slug, ?int $excludeId = null, string $lang = ''): bool
    {
        $pdo  = Database::getInstance();
        $stmt = $pdo->prepare(
            'SELECT id FROM pages WHERE slug = :slug AND id != :id AND ' . \Cms\Models\Post::inLanguage('', $lang) . ' LIMIT 1'
        );
        $stmt->execute([':slug' => $slug, ':id' => $excludeId ?? 0]);

        return $stmt->fetch() !== false;
    }

    /**
     * Delete a page. Child pages will have their parent_id set to NULL (FK: ON DELETE SET NULL).
     */
    public static function delete(int $id): void
    {
        $pdo  = Database::getInstance();
        $stmt = $pdo->prepare('DELETE FROM pages WHERE id = :id');
        $stmt->execute([':id' => $id]);
        self::forgetPlaces();
        // Its share link names it by id, and nothing cascades to it.
        \Cms\Content\Share::deleteFor('page', $id);
    }

    /**
     * Generate a URL-safe slug from a title, guaranteed unique in the pages
     * table within `$lang` ('' the site's own language).
     */
    public static function generateSlug(string $title, ?int $excludeId = null, string $lang = ''): string
    {
        $base = strtolower($title);
        $base = preg_replace('/[^a-z0-9\s-]/', '', $base) ?? $base;
        $base = preg_replace('/[\s-]+/', '-', trim($base)) ?? $base;
        $base = trim($base, '-');

        if ($base === '') {
            $base = 'page';
        }

        $candidate = $base;
        $suffix    = 2;

        // A reserved address counts as taken: a page titled "Search" would
        // otherwise be given `/search`, which a fixed route answers first.
        while (self::slugExists($candidate, $excludeId, $lang)
            || in_array($candidate, \Cms\Helpers\Slug::reservedFirstSegments(), true)) {
            $candidate = $base . '-' . $suffix;
            $suffix++;
        }

        return $candidate;
    }

    /**
     * Return all pages suitable as parent options for a dropdown: those in
     * `$lang`, the language of the page being edited ('' the site's own), as
     * a page's parent is in its language. Never the page being edited, nor a
     * page under it at any depth (`below()`): put under one of those, the
     * chain would come back on itself and none of them would have an address
     * that ends.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function parentOptions(?int $excludeId = null, string $lang = ''): array
    {
        $stmt = Database::getInstance()->prepare(
            "SELECT id, title FROM pages WHERE id != :id AND status != 'trash' AND " . \Cms\Models\Post::inLanguage('', $lang) . '
             ORDER BY menu_order ASC, title ASC'
        );
        $stmt->execute([':id' => $excludeId ?? 0]);
        $under = $excludeId === null ? [] : self::below($excludeId);

        return array_values(array_filter(
            $stmt->fetchAll(PDO::FETCH_ASSOC),
            static fn (array $row): bool => !in_array((int) $row['id'], $under, true)
        ));
    }

    /**
     * The parent a save may give a page: the one asked for when it is one of
     * `parentOptions()`, none when none is asked for, and otherwise the one
     * the page has (`$has`), so a parent that is the page itself, a page under
     * it, one in the trash or one in another language is not taken.
     */
    public static function parentFrom(mixed $asked, ?int $id, string $lang, ?int $has = null): ?int
    {
        $asked = is_scalar($asked) ? (int) $asked : 0;
        if ($asked === 0) {
            return null;
        }
        foreach (self::parentOptions($id, $lang) as $option) {
            if ((int) $option['id'] === $asked) {
                return $asked;
            }
        }

        return $has;
    }
}
