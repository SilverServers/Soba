-- Migration 186: how many of each order line came off a count.
--
-- ── WHAT AN ORDER GIVES BACK ────────────────────────────────────────────────
-- An order said only that it was holding its goods (`orders.stock_reduced`),
-- so cancelling, refunding or deleting one gave back every unit it sold. A
-- product sold before its stock was counted had taken none, and once counted
-- it gained units nobody put there. `counted_qty` is what the count took for
-- the line: its product's or its option's, 0 when that was not counted. It is
-- what goes back, and what a reinstated order takes again.
--
-- NULL: not known, so a reinstated order asks for the whole line, less what
-- its refunds put back. Every order that is already cancelled or refunded is
-- left so, which is what it did before.

ALTER TABLE order_items
    ADD COLUMN IF NOT EXISTS counted_qty INT UNSIGNED NULL DEFAULT NULL AFTER restocked_qty;

-- ── ORDERS FROM BEFORE THE STOCK HISTORY (migration 102) ────────────────────
-- Nothing says what they took, so a line whose product or option is counted
-- now is taken to have been counted then, as it was until now.
UPDATE order_items i
  JOIN orders o ON o.id = i.order_id AND o.stock_reduced = 1
  LEFT JOIN product_variations v ON v.id = i.variation_id
  LEFT JOIN post_meta m ON m.post_id = i.post_id AND m.meta_key = 'product_manage_stock'
   SET i.counted_qty = CASE
           WHEN i.variation_id IS NOT NULL AND COALESCE(v.manage_stock, 0) = 0 THEN 0
           WHEN i.variation_id IS NULL AND COALESCE(m.meta_value, '') IN ('', '0') THEN 0
           ELSE GREATEST(0, CAST(i.quantity AS SIGNED) - CAST(i.restocked_qty AS SIGNED))
       END
 WHERE i.counted_qty IS NULL
   AND o.created_at < (SELECT applied_at FROM migrations WHERE id = '102_stock_moves.sql');

-- ── EVERY ORDER SINCE: THE HISTORY SAYS ─────────────────────────────────────
-- What its moves took off the count and have not put back, and 0 where it has
-- none. Two lines of the same option share it in the order they were written.
UPDATE order_items i
  JOIN orders o ON o.id = i.order_id AND o.stock_reduced = 1
  LEFT JOIN (SELECT order_id, post_id, COALESCE(variation_id, 0) AS option_id, -SUM(change_qty) AS off
               FROM stock_moves
              WHERE order_id IS NOT NULL AND post_id IS NOT NULL
              GROUP BY order_id, post_id, COALESCE(variation_id, 0)) t
    ON t.order_id = i.order_id AND t.post_id = i.post_id AND t.option_id = COALESCE(i.variation_id, 0)
  LEFT JOIN (SELECT l.id, SUM(CAST(e.quantity AS SIGNED) - CAST(e.restocked_qty AS SIGNED)) AS above
               FROM order_items l
               JOIN order_items e ON e.order_id = l.order_id AND e.post_id = l.post_id AND e.id < l.id
                AND COALESCE(e.variation_id, 0) = COALESCE(l.variation_id, 0)
              GROUP BY l.id) p ON p.id = i.id
   SET i.counted_qty = GREATEST(0, LEAST(CAST(i.quantity AS SIGNED) - CAST(i.restocked_qty AS SIGNED),
                                         COALESCE(t.off, 0) - COALESCE(p.above, 0)))
 WHERE i.counted_qty IS NULL;
