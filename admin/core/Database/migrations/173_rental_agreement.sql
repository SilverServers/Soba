-- Migration 173: a rental's agreement, finished at the counter.
--
-- rental_line_units.out_hours      the unit's hour meter as it went out, for an
--                                  item that has one (`Rentals\Item`'s reads);
--                                  NULL when none was read
-- rental_line_units.out_fuel       its fuel level as it went out: full, 3/4,
--                                  1/2, 1/4 or empty; NULL when none was read
-- rental_line_units.out_condition  its condition at the handover, in staff's
--                                  words beside the photos; NULL for none
-- rental_line_units.back_hours     the same two as it came back
-- rental_line_units.back_fuel
-- rentals.staff_name               who checked it out for the business, as they
-- rentals.staff_signature_id       typed their name and drew their signature
-- rentals.staff_signed_at          (a private library PNG), and when
--
-- rental_agreements: the agreement written whole as a PDF, at check-out
-- (`out`) and again once every unit is back (`back`), the first kept. Each
-- has the renter's copy (`pdf_id`), emailed to them, and the business's
-- (`office_pdf_id`), which names each unit's serial number as well, kept for
-- staff alone.
--
-- IF NOT EXISTS, as 172's: a site that made a column itself, with this name,
-- finds nothing to do here and keeps its values.
ALTER TABLE rental_line_units
    ADD COLUMN IF NOT EXISTS out_hours DECIMAL(10,1) NULL DEFAULT NULL AFTER out_at,
    ADD COLUMN IF NOT EXISTS out_fuel VARCHAR(5) NULL DEFAULT NULL AFTER out_hours,
    ADD COLUMN IF NOT EXISTS out_condition TEXT NULL DEFAULT NULL AFTER out_fuel,
    ADD COLUMN IF NOT EXISTS back_hours DECIMAL(10,1) NULL DEFAULT NULL AFTER back_at,
    ADD COLUMN IF NOT EXISTS back_fuel VARCHAR(5) NULL DEFAULT NULL AFTER back_hours;

ALTER TABLE rentals
    ADD COLUMN IF NOT EXISTS staff_name VARCHAR(190) NULL DEFAULT NULL AFTER id_checked_at,
    ADD COLUMN IF NOT EXISTS staff_signature_id INT UNSIGNED NULL DEFAULT NULL AFTER staff_name,
    ADD COLUMN IF NOT EXISTS staff_signed_at DATETIME NULL DEFAULT NULL AFTER staff_signature_id;

CREATE TABLE IF NOT EXISTS rental_agreements (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    rental_id      INT UNSIGNED NOT NULL,
    stage          VARCHAR(4)   NOT NULL DEFAULT 'out',
    pdf_id         INT UNSIGNED NOT NULL,
    office_pdf_id  INT UNSIGNED NOT NULL,
    made_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_rental_agreements_rental (rental_id),
    CONSTRAINT fk_rental_agreements_rental FOREIGN KEY (rental_id) REFERENCES rentals (id) ON DELETE CASCADE,
    CONSTRAINT fk_rental_agreements_pdf FOREIGN KEY (pdf_id) REFERENCES attachments (id),
    CONSTRAINT fk_rental_agreements_office FOREIGN KEY (office_pdf_id) REFERENCES attachments (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── AND THE ITEM'S TWO NEW FIELDS, ON THE TYPES THAT ALREADY EXIST ─────────
-- A rentable type's fields were copied from `ArchetypeDefaults` when the type
-- was made, so fields added there reach only types made from now on. Every
-- existing rentable group gets Has an hour meter and Takes fuel too, after its
-- last field, where a new type has them (after How it is booked), unless it
-- already has one of that key. Neither ticked, an item is checked out as it
-- was.
INSERT INTO field_group_fields (group_id, field_key, field_label, field_type, sort_order, is_required, settings)
SELECT g.id, 'rental_reads_hours', 'Has an hour meter', 'checkbox',
       COALESCE((SELECT MAX(x.sort_order) FROM field_group_fields x WHERE x.group_id = g.id), 0) + 1, 0,
       JSON_OBJECT('width', 'half', 'instructions', 'Its hours are read at check-out and check-in.')
  FROM field_groups g
 WHERE g.archetype_key = 'rentable'
   AND NOT EXISTS (SELECT 1 FROM field_group_fields f WHERE f.group_id = g.id AND f.field_key = 'rental_reads_hours');

INSERT INTO field_group_fields (group_id, field_key, field_label, field_type, sort_order, is_required, settings)
SELECT g.id, 'rental_reads_fuel', 'Takes fuel', 'checkbox',
       COALESCE((SELECT MAX(x.sort_order) FROM field_group_fields x WHERE x.group_id = g.id), 0) + 1, 0,
       JSON_OBJECT('width', 'half', 'instructions', 'Its fuel level is read at check-out and check-in.')
  FROM field_groups g
 WHERE g.archetype_key = 'rentable'
   AND NOT EXISTS (SELECT 1 FROM field_group_fields f WHERE f.group_id = g.id AND f.field_key = 'rental_reads_fuel');
