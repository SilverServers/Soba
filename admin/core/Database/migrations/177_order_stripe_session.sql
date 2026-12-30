-- Migration 177: the Stripe page an order is open on.
--
-- ── ONE ORDER, ONE PAGE TO PAY IT ON ─────────────────────────────────────────
-- A card order keeps the id of the Checkout Session it was last sent to pay
-- in (`Commerce\Stripe::checkout()`). Before another is opened for it, and
-- when the customer comes back from cancelling, that one is closed at Stripe,
-- so an old tab or Back cannot pay the order a second time. Empty for an
-- order never sent to Stripe.
--
-- IF NOT EXISTS, as 174's: a site that made a column itself, with this name,
-- finds nothing to do here and keeps its values.
ALTER TABLE orders
    ADD COLUMN IF NOT EXISTS stripe_session VARCHAR(255) NOT NULL DEFAULT '' AFTER transaction_ref;
