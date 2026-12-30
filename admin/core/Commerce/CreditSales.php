<?php

declare(strict_types=1);

namespace Cms\Commerce;

use Cms\Content\Credits;
use Cms\Database\Database;
use Cms\Models\User;
use PDO;

/**
 * SALES BY PERSON, for a range of days: each person credited on a course
 * (`Content\Credits`) beside the course's sales, counted as Shop → Reports
 * counts them (`Reports::byPost()`): the orders it was in, what was paid for
 * it, any discount off, what was refunded, one made in Stripe's dashboard
 * included, its net, paid less refunded and never below zero, and
 * their share of the net, rounded down to the cent, so the shares never add
 * to more than came in; under each person, their total. An administrator
 * reads everyone's, anyone else their own. The screen and its spreadsheet are
 * the same rows. Soba reports the figures; it never moves money.
 */
final class CreditSales
{
    /** The spreadsheet's columns, the screen's in the same order. */
    public const COLUMNS = ['name' => 'Person', 'email' => 'Email', 'course' => 'Course', 'orders' => 'Orders', 'sales' => 'Sold',
        'refunded' => 'Refunded', 'net' => 'Net', 'percent' => 'Share', 'share' => 'Their share'];

    /**
     * Each person's credited courses and their sales for the range, by person
     * then course; one person's alone when `$userId` is given.
     *
     * @return list<array{user_id: int, name: string, email: string, course_id: int, course: string, orders: int, sales: int, refunded: int, net: int, share_bp: int, percent: string, share: int}>
     */
    public static function rows(string $from, string $to, ?int $userId = null): array
    {
        $stmt = Database::getInstance()->prepare(
            "SELECT c.user_id, c.course_id, c.share_bp, u.username, u.display_name, u.email, p.title
               FROM course_credits c JOIN users u ON u.id = c.user_id JOIN posts p ON p.id = c.course_id
              WHERE p.status <> 'trash'" . ($userId !== null ? ' AND c.user_id = ?' : '') . "
           ORDER BY COALESCE(NULLIF(u.display_name, ''), u.username), u.id, p.title, p.id");
        $stmt->execute($userId !== null ? [$userId] : []);
        $credits = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($credits === []) {
            return [];
        }
        $sold = Reports::byPost($from, $to);
        $out  = [];
        foreach ($credits as $c) {
            $s   = $sold[(int) $c['course_id']] ?? ['orders' => 0, 'sold' => 0, 'refunded' => 0, 'net' => 0];
            $net = max(0, $s['net']);
            $bp  = (int) $c['share_bp'];
            $out[] = [
                'user_id' => (int) $c['user_id'], 'name' => User::displayName($c), 'email' => (string) $c['email'],
                'course_id' => (int) $c['course_id'], 'course' => (string) $c['title'],
                'orders' => $s['orders'], 'sales' => $s['sold'], 'refunded' => $s['refunded'], 'net' => $net,
                'share_bp' => $bp, 'percent' => Credits::label($bp), 'share' => intdiv($net * $bp, Credits::ALL),
            ];
        }

        return $out;
    }

    /**
     * Each person's total: their courses' orders, sales, refunds and net, and
     * their share of it, summed from their rows.
     *
     * @param list<array<string, mixed>> $rows `rows()`
     * @return array<int, array{user_id: int, name: string, email: string, course: string, orders: int, sales: int, refunded: int, net: int, percent: string, share: int}> by person
     */
    public static function totals(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $t = $out[$r['user_id']] ?? ['user_id' => $r['user_id'], 'name' => $r['name'], 'email' => $r['email'], 'course' => 'Total',
                'orders' => 0, 'sales' => 0, 'refunded' => 0, 'net' => 0, 'percent' => '', 'share' => 0];
            foreach (['orders', 'sales', 'refunded', 'net', 'share'] as $k) {
                $t[$k] += (int) $r[$k];
            }
            $out[$r['user_id']] = $t;
        }

        return $out;
    }

    /** The spreadsheet: each person's rows, then their total, as the screen lists them. @param list<array<string, mixed>> $rows */
    public static function csv(array $rows): string
    {
        $totals = self::totals($rows);
        $lines  = [];
        foreach ($rows as $i => $r) {
            $lines[] = $r;
            if (!isset($rows[$i + 1]) || $rows[$i + 1]['user_id'] !== $r['user_id']) {
                $lines[] = $totals[$r['user_id']];
            }
        }

        return Reports::csv($lines, self::COLUMNS);
    }
}
