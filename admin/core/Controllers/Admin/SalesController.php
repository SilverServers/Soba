<?php

declare(strict_types=1);

namespace Cms\Controllers\Admin;

use Cms\Auth\Auth;
use Cms\Commerce\CreditSales;
use Cms\Http\Cache;

/**
 * SALES BY PERSON (`Commerce\CreditSales`): for a stretch of days, as Shop →
 * Reports chooses one, each person credited on a course beside the course's
 * sales, paid less refunded, and their share, rounded down to the cent; and
 * the same rows as a spreadsheet. An administrator reads everyone's; anyone
 * else, a Course author above all, their own, as Your sales. Soba reports the
 * figures; it never moves money.
 *
 *   GET /admin/sales          the screen
 *   GET /admin/sales/export   its spreadsheet
 */
final class SalesController
{
    public function index(array $vars = []): void
    {
        Auth::requireAuth();
        [$period, $from, $to] = ReportController::asked();
        $everyone = Auth::hasRole('admin');
        $rows     = CreditSales::rows($from, $to, $everyone ? null : (int) Auth::user()['id']);
        $totals   = CreditSales::totals($rows);

        $pageTitle   = $everyone ? 'Sales by person' : 'Your sales';
        $currentPage = 'sales';

        require ROOT_PATH . '/admin/templates/reports/sales.php';
    }

    public function export(array $vars = []): void
    {
        Auth::requireAuth();
        [, $from, $to] = ReportController::asked();
        $everyone = Auth::hasRole('admin');
        $rows     = CreditSales::rows($from, $to, $everyone ? null : (int) Auth::user()['id']);

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . ($everyone ? 'sales-by-person' : 'your-sales') . '-' . $from . '-to-' . $to . '.csv"');
        Cache::noStore();
        // THE BYTE-ORDER MARK FIRST, as the orders spreadsheet's.
        echo "\xEF\xBB\xBF" . CreditSales::csv($rows);
        exit;
    }
}
