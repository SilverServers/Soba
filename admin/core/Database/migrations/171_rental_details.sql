-- Migration 171: what a rental's agreement needs from the renter, asked at the
-- checkout and by a staff rental.
--
-- rentals.address      the renter's street address, when Settings → Rentals asks
--                      it: the order's billing address at the checkout, typed by
--                      staff for a rental they add. NULL when it was not asked.
-- rentals.answers      the rental's own questions as answered (`Rentals\Questions`:
--                      a field group placed on the rentals of a type), as JSON,
--                      each answer under its question's key with its label and
--                      value, as bookings.answers keeps a booking's. NULL for none.
-- rentals.pickup_time  the time of day the renter picks up, when Settings →
--                      Rentals asks it. NULL when it was not asked, and for a
--                      delivery, whose time staff arrange.
-- rentals.jobsite      where what is rented will be used, when Settings → Rentals
--                      asks it for a pickup. NULL when it was not asked, and for
--                      a delivery, whose address is where it is used.
--
-- IF NOT EXISTS, as 170's: a site that made a column itself, with this name,
-- finds nothing to do here and keeps its values.
ALTER TABLE rentals
    ADD COLUMN IF NOT EXISTS address TEXT NULL DEFAULT NULL AFTER phone,
    ADD COLUMN IF NOT EXISTS pickup_time TIME NULL DEFAULT NULL AFTER pickup_on,
    ADD COLUMN IF NOT EXISTS answers TEXT NULL DEFAULT NULL AFTER delivery_notes,
    ADD COLUMN IF NOT EXISTS jobsite TEXT NULL DEFAULT NULL AFTER answers;
