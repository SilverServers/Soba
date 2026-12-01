-- Migration 159: when a booking was confirmed (`Bookings\Reminders`).
--
-- A REMINDER DUE BEFORE ITS BOOKING WAS SETTLED IS NOT SENT: a booking made,
-- or confirmed, after the moment its reminder would go has just been told
-- everything by its confirmation. Settled is the later of when it was made
-- and when it was confirmed; a booking confirmed before this column existed
-- counts from when it was made.

ALTER TABLE bookings ADD COLUMN confirmed_at DATETIME NULL DEFAULT NULL AFTER held_until;
