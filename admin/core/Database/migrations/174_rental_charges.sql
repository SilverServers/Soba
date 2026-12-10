-- Migration 174: charges beyond a rental's days.
--
-- ── FEES, EACH ITS OWN LINE OF THE ORDER'S OWN ─────────────────────────────
-- A fee the site sets under Settings → Rentals (`Rentals\Fees`), such as a
-- percentage of the rental fee, is charged beside the goods, not as one of
-- them: no discount reaches it, and it is taxed or not as the site says.
--
-- orders.fee_total      the order's fees together, in minor units, in its
--                       total beside its delivery
-- order_fees            each fee as it was charged: its name, its amount and
--                       whether it was taxed (with the goods, on the order's
--                       own tax lines)
-- order_refunds.fees    what a refund gave back of the fees, together
-- order_refund_fees     and of each fee
-- rentals.fees          the rental's own fees as worked out when it was held,
--                       each {label, amount, taxed} (JSON), for its agreement
--                       and for a rental staff add, which has no order. NULL
--                       for none.
--
-- IF NOT EXISTS, as 173's: a site that made a column itself, with this name,
-- finds nothing to do here and keeps its values.
ALTER TABLE orders
    ADD COLUMN IF NOT EXISTS fee_total BIGINT NOT NULL DEFAULT 0 AFTER shipping_total;

CREATE TABLE IF NOT EXISTS order_fees (
    id        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id  INT UNSIGNED NOT NULL,
    name      VARCHAR(190) NOT NULL,
    amount    BIGINT       NOT NULL,
    taxed     TINYINT(1)   NOT NULL DEFAULT 0,
    position  INT UNSIGNED NOT NULL DEFAULT 0,

    KEY idx_order_fees_order (order_id),
    CONSTRAINT fk_order_fees_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE order_refunds
    ADD COLUMN IF NOT EXISTS fees BIGINT NOT NULL DEFAULT 0 AFTER shipping;

CREATE TABLE IF NOT EXISTS order_refund_fees (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    refund_id  INT UNSIGNED NOT NULL,
    fee_id     INT UNSIGNED NOT NULL,
    amount     BIGINT       NOT NULL,

    KEY idx_order_refund_fees_refund (refund_id),
    CONSTRAINT fk_order_refund_fees_refund FOREIGN KEY (refund_id) REFERENCES order_refunds (id) ON DELETE CASCADE,
    CONSTRAINT fk_order_refund_fees_fee FOREIGN KEY (fee_id) REFERENCES order_fees (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE rentals
    ADD COLUMN IF NOT EXISTS fees TEXT NULL DEFAULT NULL AFTER answers;

-- ── CHARGES AT RETURN (`Rentals\Charges`) ─────────────────────────────────
-- rentals.charges_status  NULL: none were offered, as for every rental
--                         returned before this migration; due: the last unit
--                         is back and its charges wait for staff, the
--                         deposit with them; settled: they were settled
-- rentals.charges_owed    what the deposit did not cover when they were
--                         settled, in minor units; what is taken against it
--                         is `rental_payments` for `return`
-- rental_charges          each charge offered, as settled: its kind (hours,
--                         late, fuel or fee), its reason as the renter reads
--                         it, its amount and whether staff waived it
ALTER TABLE rentals
    ADD COLUMN IF NOT EXISTS charges_status VARCHAR(8) NULL DEFAULT NULL AFTER deposit_reason,
    ADD COLUMN IF NOT EXISTS charges_owed BIGINT NOT NULL DEFAULT 0 AFTER charges_status;

CREATE TABLE IF NOT EXISTS rental_charges (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    rental_id  INT UNSIGNED NOT NULL,
    kind       VARCHAR(8)   NOT NULL,
    reason     VARCHAR(255) NOT NULL,
    amount     BIGINT       NOT NULL DEFAULT 0,
    waived     TINYINT(1)   NOT NULL DEFAULT 0,
    position   INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,

    KEY idx_rental_charges_rental (rental_id),
    CONSTRAINT fk_rental_charges_rental FOREIGN KEY (rental_id) REFERENCES rentals (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── AN ITEM'S RATES AT RETURN, ON THE TYPES THAT ALREADY EXIST ─────────────
-- A rentable type's fields were copied from `ArchetypeDefaults` when the type
-- was made, so fields added there reach only types made from now on. Every
-- existing rentable group gets Hours a day includes, Extra-hour rate and Late
-- rate too, beside its rates as a new type has them: after its Month rate, the
-- fields after it moved down to make room. A group that already has one of
-- the three, of the site's own making, keeps its order, and gets those it
-- lacks after its last field, as does a group with no Month rate. All three
-- blank, an item is checked in as it was.
--
-- The groups that have one are read through a table of their own: MySQL
-- refuses an UPDATE that reads the table it changes in a subquery.
UPDATE field_group_fields f
  JOIN field_groups g ON g.id = f.group_id
  JOIN field_group_fields m ON m.group_id = f.group_id AND m.field_key = 'rental_rate_month'
   SET f.sort_order = f.sort_order + 3
 WHERE g.archetype_key = 'rentable'
   AND f.sort_order > m.sort_order
   AND f.group_id NOT IN (SELECT h.group_id FROM (SELECT DISTINCT group_id FROM field_group_fields
                                                   WHERE field_key IN ('rental_hours_included', 'rental_rate_hour', 'rental_rate_late')) AS h);

-- Each in the place made for it after the Month rate when that place is
-- free, else after the group's last field.
INSERT INTO field_group_fields (group_id, field_key, field_label, field_type, sort_order, is_required, settings)
SELECT g.id, 'rental_hours_included', 'Hours a day includes', 'number',
       CASE WHEN m.sort_order IS NOT NULL AND NOT EXISTS (SELECT 1 FROM field_group_fields s WHERE s.group_id = g.id AND s.sort_order = m.sort_order + 1)
            THEN m.sort_order + 1
            ELSE COALESCE((SELECT MAX(x.sort_order) FROM field_group_fields x WHERE x.group_id = g.id), 0) + 1 END, 0,
       JSON_OBJECT('min', '0', 'width', 'third', 'instructions', 'On its hour meter, for each day rented. Blank: no limit.')
  FROM field_groups g
  LEFT JOIN field_group_fields m ON m.group_id = g.id AND m.field_key = 'rental_rate_month'
 WHERE g.archetype_key = 'rentable'
   AND NOT EXISTS (SELECT 1 FROM field_group_fields f WHERE f.group_id = g.id AND f.field_key = 'rental_hours_included');

INSERT INTO field_group_fields (group_id, field_key, field_label, field_type, sort_order, is_required, settings)
SELECT g.id, 'rental_rate_hour', 'Extra-hour rate', 'number',
       CASE WHEN m.sort_order IS NOT NULL AND NOT EXISTS (SELECT 1 FROM field_group_fields s WHERE s.group_id = g.id AND s.sort_order = m.sort_order + 2)
            THEN m.sort_order + 2
            ELSE COALESCE((SELECT MAX(x.sort_order) FROM field_group_fields x WHERE x.group_id = g.id), 0) + 1 END, 0,
       JSON_OBJECT('min', '0', 'width', 'third', 'instructions', 'Each hour over what the days include.')
  FROM field_groups g
  LEFT JOIN field_group_fields m ON m.group_id = g.id AND m.field_key = 'rental_rate_month'
 WHERE g.archetype_key = 'rentable'
   AND NOT EXISTS (SELECT 1 FROM field_group_fields f WHERE f.group_id = g.id AND f.field_key = 'rental_rate_hour');

INSERT INTO field_group_fields (group_id, field_key, field_label, field_type, sort_order, is_required, settings)
SELECT g.id, 'rental_rate_late', 'Late rate', 'number',
       CASE WHEN m.sort_order IS NOT NULL AND NOT EXISTS (SELECT 1 FROM field_group_fields s WHERE s.group_id = g.id AND s.sort_order = m.sort_order + 3)
            THEN m.sort_order + 3
            ELSE COALESCE((SELECT MAX(x.sort_order) FROM field_group_fields x WHERE x.group_id = g.id), 0) + 1 END, 0,
       JSON_OBJECT('min', '0', 'width', 'third', 'instructions', 'Each day it comes back late. Blank: the day rate.')
  FROM field_groups g
  LEFT JOIN field_group_fields m ON m.group_id = g.id AND m.field_key = 'rental_rate_month'
 WHERE g.archetype_key = 'rentable'
   AND NOT EXISTS (SELECT 1 FROM field_group_fields f WHERE f.group_id = g.id AND f.field_key = 'rental_rate_late');
