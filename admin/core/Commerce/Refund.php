<?php

declare(strict_types=1);

namespace Cms\Commerce;

use Cms\Database\Database;
use Cms\Helpers\Dates;
use Cms\Models\Order;
use PDO;

/**
 * MONEY GIVEN BACK ON AN ORDER.
 *
 * ── BY THE LINE, AT THE PRICE IT WAS SOLD AT ────────────────────────────────
 * A refund names the lines that came back and how many: the goods at the price
 * on the order, less what a code took off them, with whatever delivery the
 * owner gives back, and the tax on both at the order's own rates. A refund of
 * every line and all the delivery therefore comes to what was charged. An
 * amount typed instead is honoured, and its tax is the same share of it.
 *
 * EACH LINE'S OWN DISCOUNT (`order_items.discount`): a code that took $10 off
 * a $100 basket comes off a $40 jacket's refund as $4, and one for the jacket
 * alone comes off it as $10 and off nothing else.
 *
 * AN AMOUNT WITH NO ITEM CHOSEN is shared across them by what each has left
 * (`LineMoney`), a part refund made in Stripe's dashboard among them: Stripe
 * does not say what it was for.
 *
 * ── THE STOCK FOLLOWS THE OWNER'S TICK ──────────────────────────────────────
 * Goods that came back go on the shelf when the box is ticked; goods the
 * customer kept, or that came back damaged, do not. Only what the count took
 * for a line goes back (`counted_qty`), and never twice: `restocked_qty` keeps
 * count of what did, so the order cancelled or deleted later gives back only
 * the rest.
 *
 * ── ALL OF IT, EITHER WAY ───────────────────────────────────────────────────
 * The refund that leaves nothing moves the order to Refunded; and an order
 * moved to Refunded by its status records whatever was left as a refund
 * (`remainder()`), so the two ways of saying "all of it went back" leave the
 * same record: the refunds add up to the order's total, tax line by tax line,
 * and name every item, whether they were chosen, an amount came to it, or
 * Stripe's dashboard gave it all back. Only the items chosen go on the shelf.
 */
final class Refund
{
    /**
     * An order's refunds, oldest first, each with its `items`, `taxLines` and
     * `fees` (each fee given back, by its line on the order).
     *
     * @return list<array<string, mixed>>
     */
    public static function forOrder(int $orderId): array
    {
        $db   = Database::getInstance();
        $stmt = $db->prepare('SELECT * FROM order_refunds WHERE order_id = :id ORDER BY created_at, id');
        $stmt->execute([':id' => $orderId]);
        $refunds = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($refunds === []) {
            return [];
        }

        $items = $db->prepare(
            'SELECT ri.quantity, ri.amount, ri.order_item_id, oi.name, oi.variation_label
               FROM order_refund_items ri JOIN order_items oi ON oi.id = ri.order_item_id
              WHERE ri.refund_id = :r ORDER BY ri.id'
        );
        $tax = $db->prepare('SELECT label, rate, amount, position FROM order_refund_tax_lines WHERE refund_id = :r ORDER BY position, id');
        $fees = $db->prepare(
            'SELECT rf.fee_id, rf.amount, f.name FROM order_refund_fees rf JOIN order_fees f ON f.id = rf.fee_id
              WHERE rf.refund_id = :r ORDER BY f.position, f.id'
        );
        foreach ($refunds as $i => $refund) {
            $items->execute([':r' => (int) $refund['id']]);
            $refunds[$i]['items'] = $items->fetchAll(PDO::FETCH_ASSOC);
            $tax->execute([':r' => (int) $refund['id']]);
            $refunds[$i]['taxLines'] = $tax->fetchAll(PDO::FETCH_ASSOC);
            $fees->execute([':r' => (int) $refund['id']]);
            $refunds[$i]['fees'] = $fees->fetchAll(PDO::FETCH_ASSOC);
        }

        return $refunds;
    }

    /**
     * What is left to refund: the money, the delivery, each fee by its line
     * on the order, and each tax line, by the line's place on the order.
     *
     * @return array{amount: int, shipping: int, fees: array<int, int>, taxLines: array<int, int>}
     */
    public static function left(array $order): array
    {
        $refunds = self::forOrder((int) $order['id']);

        $taxLeft = [];
        foreach (Totals::ofOrder($order)['taxLines'] as $i => $line) {
            $taxLeft[$i] = (int) $line['amount'];
        }
        $feesLeft = [];
        foreach (Totals::ofOrder($order)['fees'] as $fee) {
            $feesLeft[(int) ($fee['id'] ?? 0)] = (int) $fee['amount'];
        }
        foreach ($refunds as $refund) {
            foreach ($refund['taxLines'] as $line) {
                $at = (int) $line['position'];
                $taxLeft[$at] = ($taxLeft[$at] ?? 0) - (int) $line['amount'];
            }
            foreach ($refund['fees'] ?? [] as $fee) {
                $at = (int) $fee['fee_id'];
                $feesLeft[$at] = ($feesLeft[$at] ?? 0) - (int) $fee['amount'];
            }
        }

        return [
            'amount'   => max(0, (int) $order['total'] - (int) array_sum(array_column($refunds, 'amount'))),
            'shipping' => max(0, (int) $order['shipping_total'] - (int) array_sum(array_column($refunds, 'shipping'))),
            'fees'     => array_map(static fn (int $n): int => max(0, $n), $feesLeft),
            'taxLines' => array_map(static fn (int $n): int => max(0, $n), $taxLeft),
        ];
    }

    /**
     * What a refund of these lines, this much delivery and these fees comes
     * to: a fee the order taxed gives its tax back with it.
     *
     * @param array<string, mixed>       $order
     * @param list<array<string, mixed>> $items `Order::items()`
     * @param array<int, int>            $qty   order_items.id => how many
     * @param array<int, int>            $fees  order_fees.id => how much of it
     * @return array{goods: int, discount: int, shipping: int, fees: int, tax: int, total: int,
     *               taxLines: list<array{label: string, rate: int, amount: int}>,
     *               feeLines: array<int, int>,
     *               lines: list<array{item: array<string, mixed>, quantity: int, amount: int}>}
     */
    public static function quote(array $order, array $items, array $qty, int $shipping, array $fees = []): array
    {
        $lines    = [];
        $goods    = 0;
        $discount = 0;
        foreach ($items as $item) {
            $q = max(0, (int) ($qty[(int) $item['id']] ?? 0));
            if ($q === 0) {
                continue;
            }
            $amount    = (int) $item['unit_price'] * $q;
            $goods    += $amount;
            $discount += LineMoney::discountOn($item, (int) $item['refunded_qty'], $q);
            $lines[]   = ['item' => $item, 'quantity' => $q, 'amount' => $amount];
        }

        $shipping  = max(0, $shipping);
        $inclusive = !empty($order['tax_inclusive']);
        $ofOrder   = Totals::ofOrder($order);
        $rates     = array_map(
            static fn (array $l): array => ['label' => (string) $l['label'], 'rate' => (int) $l['rate']],
            $ofOrder['taxLines']
        );

        // EACH FEE GIVEN BACK, one the order taxed with the goods.
        $taxedFees = 0;
        $otherFees = 0;
        $feeLines  = [];
        foreach ($ofOrder['fees'] as $fee) {
            $back = max(0, (int) ($fees[(int) ($fee['id'] ?? 0)] ?? 0));
            if ($back === 0) {
                continue;
            }
            $feeLines[(int) $fee['id']] = $back;
            if (!empty($fee['taxed'])) {
                $taxedFees += $back;
            } else {
                $otherFees += $back;
            }
        }

        $taxLines = Tax::lines($goods - $discount + $shipping + $taxedFees, $rates, $inclusive);
        $tax      = (int) array_sum(array_column($taxLines, 'amount'));

        return [
            'goods'    => $goods,
            'discount' => $discount,
            'shipping' => $shipping,
            'fees'     => $taxedFees + $otherFees,
            'tax'      => $tax,
            'total'    => $goods - $discount + $shipping + $taxedFees + ($inclusive ? 0 : $tax) + $otherFees,
            'taxLines' => $taxLines,
            'feeLines' => $feeLines,
            'lines'    => $lines,
        ];
    }

    /**
     * What a refund of these lines, this much delivery and these fees records.
     *
     * ── EVERYTHING THAT IS LEFT, CHOSEN, IS WHAT IS LEFT ────────────────────
     * Every line's remaining count and all the delivery still owed: the
     * refund is the rest of the order to the cent, and each tax line the rest
     * of it. Worked out from the parts instead, earlier refunds' rounding
     * could make it a cent more than is left, and refused, or a cent less,
     * and leave one on an order that was all given back.
     *
     * The figure beside the refund button is this, so it is what is recorded.
     *
     * @param array<int, int> $chosen order_items.id => how many
     * @param array<int, int> $fees   order_fees.id => how much of it
     * @return array{amount: int, taxLines: list<array{label: string, rate: int, amount: int}>,
     *               everything: bool, quote: array<string, mixed>, left: array<string, mixed>}
     */
    public static function workOut(array $order, array $items, array $chosen, int $shipping, array $fees = []): array
    {
        $left  = self::left($order);
        $quote = self::quote($order, $items, $chosen, $shipping, $fees);

        $everything = ($chosen !== [] || $shipping > 0 || array_filter($fees) !== []) && $shipping === $left['shipping'];
        foreach ($left['fees'] as $id => $most) {
            if ($most > 0 && (int) ($fees[$id] ?? 0) !== $most) {
                $everything = false;
            }
        }
        foreach ($items as $item) {
            $most = (int) $item['quantity'] - (int) $item['refunded_qty'];
            if ($most > 0 && (int) ($chosen[(int) $item['id']] ?? 0) !== $most) {
                $everything = false;
            }
        }

        if (!$everything) {
            return ['amount' => $quote['total'], 'taxLines' => $quote['taxLines'], 'everything' => false,
                    'quote' => $quote, 'left' => $left];
        }

        $taxLines = [];
        foreach (Totals::ofOrder($order)['taxLines'] as $i => $line) {
            $taxLines[] = ['label' => (string) $line['label'], 'rate' => (int) $line['rate'],
                           'amount' => (int) ($left['taxLines'][$i] ?? 0)];
        }

        return ['amount' => $left['amount'], 'taxLines' => $taxLines, 'everything' => true,
                'quote' => $quote, 'left' => $left];
    }

    /**
     * Record a refund the owner asked for, and do what it says: the goods back
     * on the shelf when ticked, the customer told, and the order moved to
     * Refunded when nothing is left.
     *
     * A card order's refund is made at Stripe before anything is recorded
     * (`Stripe::refundFirst()`): refused, nothing is recorded, put back or
     * sent, and Stripe's reason is what stops it. One refund of an order at a
     * time, read again once it has the order to itself.
     *
     * @param array<int|string, mixed> $qty order_items.id => how many, as typed
     * @return string|null what stops it, in a sentence, or null when recorded
     */
    public static function record(
        int $orderId,
        array $qty,
        string $shippingTyped,
        string $amountTyped,
        bool $restock,
        string $reason,
        string $by = '',
        array $feesTyped = []
    ): ?string {
        $db   = Database::getInstance();
        $name = 'cms_refund_' . substr(md5((string) $db->query('SELECT DATABASE()')->fetchColumn()), 0, 12) . '_' . $orderId;
        $take = $db->prepare('SELECT GET_LOCK(?, 10)');
        $take->execute([$name]);
        if ((int) $take->fetchColumn() !== 1) {
            return 'Another refund of this order is under way: open the order again.';
        }
        try {
            return self::recordAlone($orderId, $qty, $shippingTyped, $amountTyped, $restock, $reason, $by, $feesTyped);
        } finally {
            $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }
    }

    /**
     * `record()`, with the order's refunds to itself.
     *
     * @param array<int|string, mixed> $qty
     * @param array<int|string, mixed> $feesTyped
     */
    private static function recordAlone(
        int $orderId,
        array $qty,
        string $shippingTyped,
        string $amountTyped,
        bool $restock,
        string $reason,
        string $by,
        array $feesTyped
    ): ?string {
        $order = Order::find($orderId);
        if ($order === null) {
            return 'That order no longer exists.';
        }
        $currency = (string) $order['currency'];
        $items    = Order::items($orderId);
        $left     = self::left($order);

        // ── EACH LINE, WITHIN WHAT IT HAS LEFT ─────────────────────────────
        $chosen = [];
        foreach ($items as $item) {
            $raw = trim((string) ($qty[(int) $item['id']] ?? ''));
            if ($raw === '' || $raw === '0') {
                continue;
            }
            if (!ctype_digit($raw)) {
                return 'How many of ' . self::name($item) . ' to refund has to be a whole number.';
            }
            $most = (int) $item['quantity'] - (int) $item['refunded_qty'];
            if ((int) $raw > $most) {
                return $most === 0
                    ? self::name($item) . ' has already been refunded.'
                    : 'Only ' . $most . ' of ' . self::name($item) . ' can be refunded.';
            }
            $chosen[(int) $item['id']] = (int) $raw;
        }

        $shipping = trim($shippingTyped) === '' ? 0 : Money::parse($shippingTyped, $currency);
        if ($shipping === null) {
            return 'The delivery to refund is not an amount.';
        }
        if ($shipping > $left['shipping']) {
            return 'Only ' . Money::format($left['shipping'], $currency) . ' of the delivery is left to refund.';
        }

        // ── EACH FEE, WITHIN WHAT IT HAS LEFT ──────────────────────────────
        $fees = [];
        foreach (Totals::ofOrder($order)['fees'] as $fee) {
            $raw = trim((string) ($feesTyped[(int) $fee['id']] ?? ''));
            if ($raw === '') {
                continue;
            }
            $back = Money::parse($raw, $currency);
            if ($back === null) {
                return 'The ' . $fee['label'] . ' to refund is not an amount.';
            }
            if ($back > (int) ($left['fees'][(int) $fee['id']] ?? 0)) {
                return 'Only ' . Money::format((int) ($left['fees'][(int) $fee['id']] ?? 0), $currency) . ' of the ' . $fee['label'] . ' is left to refund.';
            }
            if ($back > 0) {
                $fees[(int) $fee['id']] = $back;
            }
        }

        $worked   = self::workOut($order, $items, $chosen, $shipping, $fees);
        $quote    = $worked['quote'];
        $amount   = $worked['amount'];
        $taxLines = $worked['taxLines'];

        // ── AN AMOUNT TYPED INSTEAD ────────────────────────────────────────
        // Its tax is the same share of it as the chosen lines' tax was of
        // theirs, or, with nothing chosen, as the order's tax was of its total.
        if (trim($amountTyped) !== '') {
            $typed = Money::parse($amountTyped, $currency);
            if ($typed === null) {
                return 'The amount to refund is not an amount.';
            }
            if ($typed !== $amount) {
                $basis      = $quote['total'] > 0 ? $quote['taxLines'] : Totals::ofOrder($order)['taxLines'];
                $basisTotal = $quote['total'] > 0 ? $quote['total'] : (int) $order['total'];
                $share      = static fn (int $n): int => $basisTotal > 0
                    ? intdiv($n * $typed * 2 + $basisTotal, $basisTotal * 2) : 0;
                $taxLines   = array_map(static fn (array $l): array => [
                    'label'  => (string) $l['label'],
                    'rate'   => (int) $l['rate'],
                    'amount' => $share((int) $l['amount']),
                ], array_values($basis));
                // AND THE DELIVERY IS THE SAME SHARE: $5 typed against $9.45
                // of delivery and its tax gave back part of the delivery, and
                // the rest of it can still be refunded.
                $shipping = $quote['total'] > 0 ? min($share($shipping), $left['shipping']) : 0;
                // And each fee chosen the same share, within what it has left.
                foreach ($fees as $id => $back) {
                    $fees[$id] = $quote['total'] > 0 ? min($share($back), (int) ($left['fees'][$id] ?? 0)) : 0;
                }
                $fees   = array_filter($fees);
                $amount = $typed;
            }
        }

        if ($amount <= 0) {
            return 'Choose what to refund: how many of an item, some of the delivery or of a fee, or an amount.';
        }
        if ($amount > $left['amount']) {
            return 'Only ' . Money::format($left['amount'], $currency) . ' is left to refund on this order.';
        }

        // THE LAST OF IT TAKES EXACTLY WHAT IS LEFT OF EACH TAX, so the
        // order's refunds add up to its tax to the cent; none takes more.
        $completes = $amount === $left['amount'];
        foreach ($taxLines as $i => $line) {
            $taxLines[$i]['amount'] = $completes
                ? (int) ($left['taxLines'][$i] ?? 0)
                : min((int) $line['amount'], (int) ($left['taxLines'][$i] ?? 0));
        }

        // AND EVERYTHING ELSE THAT IS LEFT, named or not: every item, the
        // delivery and each fee, as moving the order to Refunded records it.
        // Only the items chosen go back on the shelf.
        $lines = $chosen;
        if ($completes) {
            [$lines, $shipping, $fees] = self::everythingLeft($order, $items, $left);
        }

        // A CARD ORDER'S REFUND IS MADE AT STRIPE FIRST: refused, nothing below happens.
        $why = Stripe::refundFirst($order, $amount, count(self::forOrder($orderId)) + 1);
        if ($why !== null) {
            return $why;
        }

        $toShelf  = $restock && !empty($order['stock_reduced']) ? $chosen : [];
        $refundId = self::write($order, $items, $lines, $amount, $shipping, $taxLines, $reason, $toShelf, false, $by, $fees);

        self::afterRecording($order, $refundId, $by);

        // ── NOTHING LEFT: THE ORDER IS REFUNDED ────────────────────────────
        // It no longer holds stock: what came back went on the shelf above, as
        // ticked, and the rest stays with the customer. Cleared first, so the
        // status change does not put back goods the owner chose not to.
        if ($completes && (string) $order['status'] !== 'refunded') {
            Order::settleStock($orderId);
            Order::setStatus($orderId, 'refunded', $by);
        }

        return null;
    }

    /**
     * Whatever is left of a card order, refunded at Stripe before the order is
     * moved to Refunded by its status (`Order::setStatus()`): null when Stripe
     * made it or there is nothing to ask Stripe, else why not, and the order
     * stays as it was.
     *
     * @param array<string, mixed> $order
     */
    public static function remainderFirst(array $order): ?string
    {
        $left = self::left($order);

        return $left['amount'] > 0 ? Stripe::refundFirst($order, $left['amount'], count(self::forOrder((int) $order['id'])) + 1) : null;
    }

    /**
     * Whatever is left of an order, refunded whole: what moving it to Refunded
     * by its status records. Its goods are the ones not refunded already, and
     * whether they went back on the shelf was the status change's to decide.
     */
    public static function remainder(int $orderId, bool $restocked, string $by = ''): void
    {
        $order = Order::find($orderId);
        if ($order === null) {
            return;
        }
        $left = self::left($order);
        if ($left['amount'] <= 0) {
            return;
        }

        $items = Order::items($orderId);
        [$qty, $shipping, $fees] = self::everythingLeft($order, $items, $left);
        $taxLines = [];
        foreach (Totals::ofOrder($order)['taxLines'] as $i => $line) {
            $taxLines[] = ['label' => (string) $line['label'], 'rate' => (int) $line['rate'],
                           'amount' => (int) ($left['taxLines'][$i] ?? 0)];
        }

        $refundId = self::write($order, $items, $qty, $left['amount'], $shipping, $taxLines, '', [], $restocked, $by, $fees);
        self::afterRecording($order, $refundId, $by);
    }

    /**
     * What a refund of all that is left gives back besides its tax: every
     * item not refunded already, then the delivery and each fee, within the
     * money there is for them. An amount refunded earlier with nothing named
     * may have been part of either.
     *
     * @param  array<string, mixed>       $order
     * @param  list<array<string, mixed>> $items
     * @param  array{amount: int, shipping: int, fees: array<int, int>, taxLines: array<int, int>} $left `left()`
     * @return array{0: array<int, int>, 1: int, 2: array<int, int>} order_items.id => how many, the delivery, order_fees.id => how much
     */
    private static function everythingLeft(array $order, array $items, array $left): array
    {
        $qty = [];
        foreach ($items as $item) {
            $q = (int) $item['quantity'] - (int) $item['refunded_qty'];
            if ($q > 0) {
                $qty[(int) $item['id']] = $q;
            }
        }
        $money    = max(0, $left['amount'] - (empty($order['tax_inclusive']) ? (int) array_sum($left['taxLines']) : 0));
        $shipping = min($left['shipping'], $money);
        $money   -= $shipping;
        $fees     = [];
        foreach (array_filter($left['fees']) as $id => $most) {
            $fees[$id] = min($most, $money);
            $money    -= $fees[$id];
        }

        return [$qty, $shipping, array_filter($fees)];
    }

    /**
     * The lines an order prints under its total once anything has gone back:
     * each refund, and what the order nets.
     *
     * @return list<array{0: string, 1: int}> label, amount (a refund negative)
     */
    public static function rows(array $order): array
    {
        $refunds = self::forOrder((int) $order['id']);
        if ($refunds === []) {
            return [];
        }

        $rows = [];
        foreach ($refunds as $refund) {
            $reason = trim((string) $refund['reason']);
            $rows[] = ['Refunded ' . Dates::format((string) $refund['created_at'], 'j M Y')
                       . ($reason !== '' ? ' · ' . $reason : ''), -(int) $refund['amount']];
        }
        $rows[] = ['Net payment', (int) $order['total'] - (int) array_sum(array_column($refunds, 'amount'))];

        return $rows;
    }

    /** How a line is named in a sentence: "Field Jacket (M)". */
    public static function name(array $item): string
    {
        $label = trim((string) ($item['variation_label'] ?? ''));

        return (string) $item['name'] . ($label !== '' ? ' (' . $label . ')' : '');
    }

    /**
     * The refund's rows, its lines' counts and what goes on the shelf: all of
     * it or none of it.
     *
     * @param array<int, int> $qty     order_items.id => how many it refunds
     * @param list<array{label: string, rate: int, amount: int}> $taxLines in the order's own order
     * @param array<int, int> $toShelf order_items.id => how many to put back
     * @param bool            $putBack the change of status has already put its goods back
     * @param array<int, int> $fees    order_fees.id => how much of it
     */
    private static function write(
        array $order,
        array $items,
        array $qty,
        int $amount,
        int $shipping,
        array $taxLines,
        string $reason,
        array $toShelf,
        bool $putBack,
        string $by,
        array $fees = []
    ): int {
        // BACK ON THE SHELF, line by line: of those refunded, the ones the
        // count took. Nothing goes back for a line sold while it was not
        // counted, and the refund says it put goods back only when it did.
        $shelf = [];
        foreach ($items as $item) {
            $back = min((int) ($toShelf[(int) $item['id']] ?? 0), (int) $item['counted_qty']);
            if ($back > 0) {
                $shelf[(int) $item['id']] = ['post_id' => $item['post_id'], 'variation_id' => $item['variation_id'], 'counted_qty' => $back];
            }
        }

        $db  = Database::getInstance();
        $own = !$db->inTransaction();
        if ($own) {
            $db->beginTransaction();
        }
        try {
            $stmt = $db->prepare(
                'INSERT INTO order_refunds (order_id, amount, shipping, fees, tax, reason, restocked, author)
                 VALUES (:o, :a, :s, :f, :t, :r, :k, :b)'
            );
            $stmt->execute([
                ':o' => (int) $order['id'],
                ':a' => $amount,
                ':s' => $shipping,
                ':f' => (int) array_sum($fees),
                ':t' => (int) array_sum(array_column($taxLines, 'amount')),
                ':r' => mb_substr(trim($reason), 0, 255),
                ':k' => $putBack || $shelf !== [] ? 1 : 0,
                ':b' => mb_substr($by, 0, 120),
            ]);
            $refundId = (int) $db->lastInsertId();

            $line  = $db->prepare('INSERT INTO order_refund_items (refund_id, order_item_id, quantity, amount) VALUES (:r, :i, :q, :a)');
            $count = $db->prepare(
                'UPDATE order_items SET refunded_qty = refunded_qty + :q, restocked_qty = restocked_qty + :k,
                        counted_qty = counted_qty - :c WHERE id = :i'
            );
            foreach ($items as $item) {
                $q = (int) ($qty[(int) $item['id']] ?? 0);
                if ($q <= 0) {
                    continue;
                }
                $line->execute([':r' => $refundId, ':i' => (int) $item['id'], ':q' => $q, ':a' => (int) $item['unit_price'] * $q]);
                $back = (int) ($shelf[(int) $item['id']]['counted_qty'] ?? 0);
                $count->execute([':q' => $q, ':k' => $back, ':c' => $back, ':i' => (int) $item['id']]);
            }

            $tax = $db->prepare(
                'INSERT INTO order_refund_tax_lines (refund_id, label, rate, amount, position) VALUES (:r, :l, :t, :a, :p)'
            );
            foreach (array_values($taxLines) as $i => $taxLine) {
                if ((int) $taxLine['amount'] === 0) {
                    continue;
                }
                $tax->execute([':r' => $refundId, ':l' => (string) $taxLine['label'], ':t' => (int) $taxLine['rate'],
                               ':a' => (int) $taxLine['amount'], ':p' => $i]);
            }

            // BACK TO THE SHELF EACH CAME OFF, the option's or the product's.
            $fee = $db->prepare('INSERT INTO order_refund_fees (refund_id, fee_id, amount) VALUES (:r, :f, :a)');
            foreach ($fees as $feeId => $back) {
                if ((int) $back > 0) {
                    $fee->execute([':r' => $refundId, ':f' => (int) $feeId, ':a' => (int) $back]);
                }
            }

            StockLog::during('refunded', (int) $order['id'], $by, static fn () => Stock::giveForOrder($shelf));

            if ($own) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($own) {
                $db->rollBack();
            }
            throw $e;
        }

        return $refundId;
    }

    /** The order's note for a refund, and the customer's email. */
    private static function afterRecording(array $order, int $refundId, string $by): void
    {
        $refund = null;
        foreach (self::forOrder((int) $order['id']) as $r) {
            if ((int) $r['id'] === $refundId) {
                $refund = $r;
            }
        }
        if ($refund === null) {
            return;
        }

        $what = array_map(
            static fn (array $i): string => (int) $i['quantity'] . ' × ' . self::name($i),
            $refund['items']
        );
        if ((int) $refund['shipping'] > 0) {
            $what[] = 'delivery';
        }
        foreach ($refund['fees'] ?? [] as $fee) {
            $what[] = (string) $fee['name'];
        }
        // NOTHING NAMED: what of it came off each item, as Sales by person and
        // Reports count it.
        if ($what === []) {
            $names = array_column(Order::items((int) $order['id']), null, 'id');
            foreach (array_filter(LineMoney::refundsOf((int) $order['id'])[$refundId] ?? []) as $itemId => $money) {
                $what[] = Money::format($money, (string) $order['currency']) . ' of ' . self::name($names[$itemId]);
            }
        }
        $reason = trim((string) $refund['reason']);
        Order::addNote(
            (int) $order['id'],
            'Refunded ' . Money::format((int) $refund['amount'], (string) $order['currency'])
                . ($what !== [] ? ': ' . implode(', ', $what) : '') . '.'
                . ($reason !== '' ? ' Reason: ' . $reason . '.' : '')
                . ((int) $refund['restocked'] === 1 ? ' Put back in stock.' : ''),
            false,
            $by !== '' ? $by : 'Shop'
        );

        OrderMail::refunded((int) $order['id'], $refund, $by);

        // A CARD ORDER'S REFUND, MADE AT STRIPE BEFORE IT WAS WRITTEN: its note
        // (`Commerce\Stripe::refundNoted()`).
        Stripe::refundNoted($order, $refund);
    }
}
