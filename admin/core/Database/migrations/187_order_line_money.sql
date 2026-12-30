-- Migration 187: what a code took off each order line, and whole refunds by item.
--
-- ── A DISCOUNT BELONGS TO THE LINES IT CAME OFF ─────────────────────────────
-- An order kept one figure for its discount (`orders.discount_total`), so what
-- was paid for one item of it was not known: Sales by person and Reports
-- counted each at its full price. `discount` is the line's own part of it, in
-- minor units, written as the order is placed over the lines the code reached
-- (`Commerce\Shares`). What was paid for a line is `line_total - discount`.

ALTER TABLE order_items
    ADD COLUMN IF NOT EXISTS discount BIGINT NOT NULL DEFAULT 0 AFTER line_total;

-- ── ORDERS ALREADY PLACED ───────────────────────────────────────────────────
-- A code that names products or categories came off those lines, where it still
-- exists and they come to at least the discount. Each line's part is the split
-- as far as it less the split before it, so they add up to the order's.
UPDATE order_items i
  JOIN (SELECT l.id, ROUND(l.off * l.upto / l.whole) - ROUND(l.off * (l.upto - l.line_total) / l.whole) AS part
          FROM (SELECT n.id, n.line_total, o.discount_total AS off,
                       SUM(n.line_total) OVER (PARTITION BY n.order_id ORDER BY n.position, n.id) AS upto,
                       SUM(n.line_total) OVER (PARTITION BY n.order_id) AS whole
                  FROM order_items n
                  JOIN orders o ON o.id = n.order_id AND o.discount_total > 0
                  JOIN coupons c ON c.code = o.coupon_code AND (c.product_ids IS NOT NULL OR c.category_ids IS NOT NULL)
                 WHERE JSON_CONTAINS(c.product_ids, CAST(n.post_id AS CHAR)) = 1
                    OR EXISTS (SELECT 1 FROM post_term_relationships t
                                WHERE t.post_id = n.post_id AND JSON_CONTAINS(c.category_ids, CAST(t.term_id AS CHAR)) = 1)) l
         WHERE l.whole >= l.off) s ON s.id = i.id
   SET i.discount = s.part;

-- Every other order's, over all of its lines by what each comes to.
UPDATE order_items i
  JOIN (SELECT l.id, ROUND(l.off * l.upto / l.whole) - ROUND(l.off * (l.upto - l.line_total) / l.whole) AS part
          FROM (SELECT n.id, n.line_total, o.discount_total AS off,
                       SUM(n.line_total) OVER (PARTITION BY n.order_id ORDER BY n.position, n.id) AS upto,
                       SUM(n.line_total) OVER (PARTITION BY n.order_id) AS whole,
                       SUM(n.discount) OVER (PARTITION BY n.order_id) AS done
                  FROM order_items n
                  JOIN orders o ON o.id = n.order_id AND o.discount_total > 0) l
         WHERE l.whole > 0 AND l.done = 0) s ON s.id = i.id
   SET i.discount = s.part;

-- ── AN ORDER REFUNDED WHOLE, WITH NO ITEMS NAMED ────────────────────────────
-- As a refund made in Stripe's dashboard was recorded: its last refund takes
-- every item left, as moving an order to Refunded records it. Nothing goes
-- back in stock by it.
INSERT INTO order_refund_items (refund_id, order_item_id, quantity, amount)
SELECT f.id, i.id, i.quantity - i.refunded_qty, i.unit_price * (i.quantity - i.refunded_qty)
  FROM order_items i
  JOIN orders o ON o.id = i.order_id AND o.total > 0
  JOIN (SELECT order_id, MAX(id) AS id, SUM(amount) AS back FROM order_refunds GROUP BY order_id) f
    ON f.order_id = o.id AND f.back >= o.total
  LEFT JOIN order_refund_items had ON had.refund_id = f.id AND had.order_item_id = i.id
 WHERE i.quantity > i.refunded_qty AND had.id IS NULL;

UPDATE order_items i
  JOIN orders o ON o.id = i.order_id AND o.total > 0
  JOIN (SELECT order_id, SUM(amount) AS back FROM order_refunds GROUP BY order_id) f
    ON f.order_id = o.id AND f.back >= o.total
   SET i.refunded_qty = i.quantity
 WHERE i.quantity > i.refunded_qty;
