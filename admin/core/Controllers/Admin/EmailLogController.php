<?php

declare(strict_types=1);

namespace Cms\Controllers\Admin;

use Cms\Auth\Auth;
use Cms\Mail\Sent;

/**
 * TOOLS → EMAIL LOG — every email the site sent in the last ninety days and
 * what came of it (`Mail\Sent`): sent, not sent and why, held while sending
 * is paused, or kept in the mail file; found by its recipients or its
 * subject, 50 a page. For administrators, as Settings → Email is.
 *
 *   GET /admin/tools/email-log
 */
class EmailLogController
{
    public const ROLE = 'admin';

    public function index(array $vars = []): void
    {
        Auth::requireRole(self::ROLE);
        $outcome = (string) ($_GET['outcome'] ?? '');
        $filters = ['q' => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 120), 'outcome' => isset(Sent::OUTCOMES[$outcome]) ? $outcome : ''];
        $page    = ctype_digit((string) ($_GET['page'] ?? '')) ? max(1, (int) $_GET['page']) : 1;
        $found   = Sent::page($filters, $page);
        $pages   = max(1, (int) ceil($found['total'] / Sent::PER_PAGE));
        if ($page > $pages) {
            $page  = $pages;
            $found = Sent::page($filters, $page);
        }
        $pageTitle   = 'Email log';
        $currentPage = 'tools/email-log';

        require ROOT_PATH . '/admin/templates/tools/email-log.php';
    }
}
