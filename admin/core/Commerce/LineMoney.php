<?php

declare(strict_types=1);

namespace Cms\Commerce;

use Cms\Database\Database;
use PDO;

/**
 * WHAT EACH LINE OF AN ORDER BROUGHT IN: paid for it, and given back.
 *
 * ── PAID IS WHAT THE CUSTOMER PAID FOR IT ───────────────────────────────────
 * A line's total less what a discount code took off it (`order_items.discount`,
 * written as the order is placed, over the lines the code reached). Delivery,
 * fees and tax added on top are the order's, not a line's.
 *
 * ── A REFUND REACHES THE LINES IT WAS FOR ───────────────────────────────────
 * Its money less its tax, delivery and fees. One that names items comes off
 * those, by what each is worth in it. One that names none, an amount typed on
 * the order or a part refund made in Stripe's dashboard, is shared across the
 * order's items by what each has left: $20 back on a $60 course and a $40
 * book takes $12 off the course and $8 off the book. No line gives back more
 * than was paid for it; what one has no room for comes off the others.
 *
 * WORKED OUT WHEN IT IS READ, each order's refunds in the order they were
 * made, so refunds from before this count the same way as today's.
 */
final class LineMoney
{
    /**
     * Each line of these orders, by its id: its product as the order named
     * it, the units not refunded, what was paid for it and what of that went
     * back.
     *
     * @param  list<int> $orderIds
     * @return array<int, array{order_id: int, post_id: ?int, variation_id: ?int, name: string, variation_label: string, units: int, paid: int, refunded: int}>
     */
    public static function of(array $orderIds): array
    {
        $out = [];
        foreach (array_chunk($orderIds, 1000) as $ids) {
            [$lines, $refunds] = self::read($ids);
            foreach ($lines as $orderId => $items) {
                $back = self::share($items, $refunds[$orderId] ?? []);
                foreach ($items as $id => $i) {
                    $out[$id] = [
                        'order_id'        => $orderId,
                        'post_id'         => $i['post_id'] !== null ? (int) $i['post_id'] : null,
                        'variation_id'    => $i['variation_id'] !== null ? (int) $i['variation_id'] : null,
                        'name'            => (string) $i['name'],
                        'variation_label' => (string) $i['variation_label'],
                        'units'           => (int) $i['quantity'] - (int) $i['refunded_qty'],
                        'paid'            => self::paid($i),
                        'refunded'        => (int) array_sum(array_column($back, $id)),
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * One order's refunds over its lines.
     *
     * @return array<int, array<int, int>> refund id => order_items.id => money
     */
    public static function refundsOf(int $orderId): array
    {
        [$lines, $refunds] = self::read([$orderId]);

        return self::share($lines[$orderId] ?? [], $refunds[$orderId] ?? []);
    }

    /** What was paid for a line: its total less what a code took off it. @param array<string, mixed> $item */
    public static function paid(array $item): int
    {
        return max(0, (int) $item['line_total'] - (int) $item['discount']);
    }

    /**
     * What a code took off `$quantity` of a line's units, after `$before` of
     * them: given back one at a time, they come to the line's discount.
     *
     * @param array<string, mixed> $item
     */
    public static function discountOn(array $item, int $before, int $quantity): int
    {
        $of = max(1, (int) $item['quantity']);
        $so = static fn (int $units): int => intdiv((int) $item['discount'] * $units * 2 + $of, $of * 2);

        return $so($before + $quantity) - $so($before);
    }

    /**
     * Each refund's money over the lines, the refunds taken in turn.
     *
     * @param array<int, array<string, mixed>> $items   by id
     * @param array<int, array<string, mixed>> $refunds by id, each with `lines`: order_items.id => its quantity and amount
     * @return array<int, array<int, int>>
     */
    private static function share(array $items, array $refunds): array
    {
        $left = array_map(self::paid(...), $items);
        $out  = [];
        foreach ($refunds as $refundId => $refund) {
            $goods = (int) $refund['amount'] - (int) $refund['shipping'] - (int) $refund['fees']
                - (empty($refund['tax_inclusive']) ? (int) $refund['tax'] : 0);
            $worth = [];
            foreach ($refund['lines'] as $id => $line) {
                if (isset($items[$id])) {
                    $worth[$id] = max(0, (int) $line['amount'] - self::discountOn($items[$id], 0, (int) $line['quantity']));
                }
            }
            $out[$refundId] = Shares::within(max(0, $goods), $worth !== [] ? $worth : $left, $left);
            foreach ($out[$refundId] as $id => $money) {
                $left[$id] -= $money;
            }
        }

        return $out;
    }

    /**
     * These orders' lines and refunds, by order, each in its own order.
     *
     * @param  list<int> $ids
     * @return array{0: array<int, array<int, array<string, mixed>>>, 1: array<int, array<int, array<string, mixed>>>}
     */
    private static function read(array $ids): array
    {
        $in   = implode(',', array_fill(0, count($ids), '?'));
        $rows = static function (string $sql) use ($ids): array {
            $stmt = Database::getInstance()->prepare($sql);
            $stmt->execute($ids);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        };

        $lines = [];
        foreach ($rows("SELECT id, order_id, post_id, variation_id, name, variation_label, quantity, refunded_qty, line_total, discount
                          FROM order_items WHERE order_id IN ($in) ORDER BY order_id, position, id") as $i) {
            $lines[(int) $i['order_id']][(int) $i['id']] = $i;
        }
        $refunds = [];
        foreach ($rows("SELECT r.id, r.order_id, r.amount, r.shipping, r.fees, r.tax, o.tax_inclusive
                          FROM order_refunds r JOIN orders o ON o.id = r.order_id
                         WHERE r.order_id IN ($in) ORDER BY r.order_id, r.created_at, r.id") as $r) {
            $refunds[(int) $r['order_id']][(int) $r['id']] = $r + ['lines' => []];
        }
        if ($refunds !== []) {
            foreach ($rows("SELECT r.order_id, ri.refund_id, ri.order_item_id, ri.quantity, ri.amount
                              FROM order_refund_items ri JOIN order_refunds r ON r.id = ri.refund_id
                             WHERE r.order_id IN ($in) ORDER BY ri.id") as $l) {
                $refunds[(int) $l['order_id']][(int) $l['refund_id']]['lines'][(int) $l['order_item_id']] = $l;
            }
        }

        return [$lines, $refunds];
    }
}
