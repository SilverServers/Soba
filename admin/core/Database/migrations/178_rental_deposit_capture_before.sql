-- Migration 178: when a rental's deposit hold really runs out.
--
-- ── STRIPE'S DATE, NOT A COUNT OF DAYS ───────────────────────────────────────
-- A deposit held on a card lasts as long as the card's network allows: seven
-- days for most, up to thirty with extended authorization. Stripe says when
-- on the payment's charge (`capture_before`), and the rental keeps it
-- (`Rentals\Deposit::held()`): the warning that a hold runs out uses it, and a
-- long rental's deposit stays a hold only when it reaches past the return
-- day. Empty where Stripe gave none, and for a deposit held before this.
--
-- IF NOT EXISTS, as 177's: a site that made a column itself, with this name,
-- finds nothing to do here and keeps its values.
ALTER TABLE rentals
    ADD COLUMN IF NOT EXISTS deposit_capture_before DATETIME NULL DEFAULT NULL AFTER deposit_held_at;
