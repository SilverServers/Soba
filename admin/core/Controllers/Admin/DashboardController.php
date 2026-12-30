<?php

declare(strict_types=1);

namespace Cms\Controllers\Admin;

use Cms\Auth\Auth;
use Cms\ContentType\Registry;
use Cms\Database\Database;
use Cms\Models\FormSubmission;
use PDO;

class DashboardController
{
    public function index(array $vars = []): void
    {
        Auth::requireAuth();

        $user = Auth::user();
        $pdo  = Database::getInstance();

        // A COURSE AUTHOR'S DASHBOARD is theirs alone (`Auth\CourseAuthorDoor`):
        // the courses they are credited on, most recently changed first, and
        // their share of this month's sales. No other type's counts, entries,
        // forms or panels.
        if (Auth::isCourseAuthor()) {
            $uid     = (int) $user['id'];
            $courses = [];
            foreach (\Cms\Content\Credits::coursesOf($uid) as $courseId) {
                $course = \Cms\Models\Post::find($courseId);
                if ($course !== null && (string) $course['status'] !== 'trash' && isset(Registry::all()[(string) $course['post_type']])) {
                    $courses[] = $course;
                }
            }
            usort($courses, static fn (array $a, array $b): int => strcmp((string) $b['updated_at'], (string) $a['updated_at']));
            [$from, $to] = \Cms\Commerce\Reports::named('this-month');
            $monthShare  = array_sum(array_column(\Cms\Commerce\CreditSales::rows($from, $to, $uid), 'share'));
            require ROOT_PATH . '/admin/templates/dashboard-credited.php';
            return;
        }

        // EACH OF THE CMS'S OWN PANELS IS READ ONLY WHERE IT IS DRAWN: for a
        // role the site keeps it from (`Site\DashboardPanels::own()`), or
        // when the site's panels stand in its place (`instead()`), nothing
        // below is asked of the database, and the template draws what is not
        // null.
        $sees = static fn (string $key): bool => \Cms\Site\DashboardPanels::ownSees($key, $user);

        // AN AUTHOR'S COUNTS AND RECENT WORK ARE THEIR OWN, as their lists are
        // (`ContentTypeController::index()`): someone else's entry opens
        // nothing for them. An editor's are everyone's.
        $mine = Auth::hasRole('editor') ? null : (int) $user['id'];

        // Live entry counts per type. Trash is excluded — a card reading "12
        // News" that counts three deleted ones is a screen telling its owner
        // something untrue about their own site.
        $stats     = null;
        $pageCount = null;
        if ($sees('counts')) {
            $counted = $pdo->prepare(
                "SELECT post_type, COUNT(*) AS cnt
                 FROM posts WHERE status != 'trash'" . ($mine === null ? '' : ' AND author_id = :me') . ' GROUP BY post_type'
            );
            $counted->execute($mine === null ? [] : [':me' => $mine]);
            $countRows = $counted->fetchAll(PDO::FETCH_KEY_PAIR);  // ['news' => 3, 'event' => 1, ...]

            // ONE CARD PER REGISTERED CONTENT TYPE, FROM THE REGISTRY.
            // Not from `ContentTypeDefinition::all()` — that answers the narrower
            // question "what is in the content_types table", and handing that to a
            // surface labelled "what is in this install" would tell the owner they
            // have no content types while five are working in the sidebar.
            // EACH TYPE'S TILE AND THE PAGES', unless the column's
            // arrangement leaves it out (`Ui\ColumnArrangement`).
            $stats = [];
            foreach (Registry::all() as $key => $cpt) {
                if (!\Cms\Ui\ColumnArrangement::showsTile(Auth::role(), (string) $key)) {
                    continue;
                }
                $stats[] = [
                    'label'        => $cpt['label'],
                    'label_single' => $cpt['label_single'],
                    'admin_slug'   => $cpt['admin_slug'],
                    'menu_icon'    => $cpt['menu_icon'],
                    'count'        => (int) ($countRows[$key] ?? 0),
                ];
            }

            // Pages are hierarchical and standalone — not a Content Type, so they do
            // not come from the Registry and get their own count, for whoever
            // opens them.
            $pageCount = \Cms\Ui\AdminMenu::admits('pages') && \Cms\Ui\ColumnArrangement::showsTile(Auth::role(), \Cms\Ui\ColumnArrangement::PAGE)
                ? (int) $pdo->query("SELECT COUNT(*) FROM pages WHERE status != 'trash'")->fetchColumn()
                : null;
        }

        // THIS MONTH'S SALES, on a site that sells: the figure a shop opens
        // its admin for, at the head of the counts.
        $monthSales = null;
        // For whoever opens Reports, where the figure is read from.
        if ($sees('sales-this-month') && \Cms\Ui\AdminMenu::admits('reports') && \Cms\Helpers\Modules::enabled('commerce') && Registry::withArchetype('product') !== []) {
            [$monthFrom, $monthTo] = \Cms\Commerce\Reports::named('this-month');
            $monthSales = \Cms\Commerce\Reports::summary($monthFrom, $monthTo);
        }

        // A NEW SITE'S NEXT STEPS (`Ui\Welcome`), an administrator's until hidden.
        $nextSteps = $sees('next-steps') && \Cms\Ui\Welcome::shown($user);

        // Unread form submissions — the one thing on this screen that is asking
        // for something back. Someone filled in a form and nobody has looked.
        // Its one action is the inbox, so it shows to whoever that lets in.
        $unreadSubmissions = $sees('form-entries') && \Cms\Ui\AdminMenu::admits('forms/submissions') ? FormSubmission::countAllUnread() : 0;

        // And the support tickets nobody has opened, their own pool beside the
        // inbox (`Tickets\Tickets`), for whoever Tickets lets in.
        $unreadTickets = $sees('tickets') && \Cms\Ui\AdminMenu::admits('tickets') ? \Cms\Tickets\Tickets::countUnread() : 0;

        // Recent activity, trash excluded for the same reason as the counts.
        // `updated_at`, not `created_at`: this answers "what was I last working
        // on", and an entry edited this morning that was created in March
        // belongs at the top. With both its dates, so its chip can say
        // Scheduled or Ended (`Status::forEntry()`).
        $recentPosts = null;
        if ($sees('recently-edited')) {
            $recent = $pdo->prepare(
                "SELECT p.id, p.title, p.post_type, p.status, p.slug, p.updated_at,
                        p.published_at, p.unpublish_at,
                        " . \Cms\Models\User::nameSql('u') . " AS author_name
                 FROM posts p
                 JOIN users u ON u.id = p.author_id
                 WHERE p.status != 'trash'" . ($mine === null ? '' : ' AND p.author_id = :me') . "
                 ORDER BY p.updated_at DESC
                 LIMIT 8"
            );
            $recent->execute($mine === null ? [] : [':me' => $mine]);
            $recentPosts = $recent->fetchAll(PDO::FETCH_ASSOC);
        }

        // ── COURSES, MEMBERS AND RECENT SALES ───────────────────────────────
        // The CMS's own panels, each for whoever may open what it lists: the
        // courses most recently changed, with their members and lessons; the
        // newest members; the latest paid orders.
        $coursePanel = [];
        $courseTypes = $sees('courses') ? \Cms\Content\Courses::courseTypes() : [];
        if ($courseTypes !== [] && Auth::hasRole('editor')) {
            $stmt = $pdo->prepare(
                "SELECT id, title, post_type, status, slug, updated_at, published_at, unpublish_at
                   FROM posts WHERE post_type IN (" . implode(',', array_fill(0, count($courseTypes), '?')) . ")
                    AND status <> 'trash' AND (translation_of IS NULL OR translation_of = 0)
               ORDER BY updated_at DESC, id DESC LIMIT 5");
            $stmt->execute($courseTypes);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $course) {
                $coursePanel[] = $course + [
                    'members' => \Cms\Members\Access::countFor((int) $course['id']),
                    'lessons' => array_sum(array_map(static fn (array $m): int => count($m['lessons']), \Cms\Content\Courses::curriculum($course))),
                ];
            }
        }
        $memberPanel = $sees('newest-members') && \Cms\Members\Member::inUse() && Auth::hasRole('shop_manager')
            ? $pdo->query('SELECT id, name, email, created_at FROM members ORDER BY created_at DESC, id DESC LIMIT 5')->fetchAll(PDO::FETCH_ASSOC)
            : null;
        $salesPanel = $sees('recent-sales') && \Cms\Helpers\Modules::enabled('commerce') && Registry::withArchetype('product') !== [] && Auth::hasRole('shop_manager')
            ? $pdo->query("SELECT id, billing_name, email, total, currency, created_at FROM orders
                            WHERE status IN ('processing', 'completed') ORDER BY created_at DESC, id DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC)
            : null;
        // RENTALS TODAY (`Rentals\Board`), for whoever runs the counter: the
        // reservation requests waiting on staff, the day's pickups and returns,
        // and the rentals out past their day; each rental once, by what it
        // waits on first.
        $rentalPanel = null;
        if ($sees('rentals-today') && \Cms\Rentals\Item::types() !== [] && Auth::hasRole('shop_manager')) {
            $sheet       = \Cms\Rentals\Board::sheet(\Cms\Helpers\Dates::today());
            $rentalPanel = [];
            foreach (['requested' => \Cms\Rentals\Board::requested(), 'overdue' => \Cms\Rentals\Board::overdue(),
                      'pickup' => $sheet['pickups'], 'return' => array_values(array_filter($sheet['returns'], static fn (array $r): bool => (string) $r['status'] === 'out'))] as $why => $rows) {
                foreach ($rows as $row) {
                    $rentalPanel[(int) $row['id']] ??= $row + ['why' => $why];
                }
            }
            $rentalPanel = array_values($rentalPanel);
        }

        // A SITE'S OWN PANELS (`Site\DashboardPanels`), drawn first; and
        // whether the CMS's own are drawn after them or the site's are in
        // their place.
        $sitePanels = \Cms\Site\DashboardPanels::forUser($user);
        $ownPanels  = \Cms\Site\DashboardPanels::ownShown($user);

        require ROOT_PATH . '/admin/templates/dashboard.php';
    }

    /** A new site's next steps (`Ui\Welcome`), hidden for good. */
    public function hideWelcome(array $vars = []): void
    {
        Auth::requireRole('admin');
        \Cms\Ui\Welcome::hide();
        header('Location: ' . ADMIN_URL, true, 303);
        exit;
    }
}
