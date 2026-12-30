-- Migration 179: whether Stripe's own word of a card order's payment arrived.
--
-- ── PAID ON THE CUSTOMER'S RETURN, AND THE EVENT THAT SHOULD FOLLOW ──────────
-- A card order is marked paid by whichever comes first: Stripe's signed event
-- at /webhooks/stripe, or the customer coming back from Stripe's page
-- (`Commerce\Stripe::returned()`). `stripe_returned_at` is when the return
-- marked it paid; `stripe_event_at` is when a signed event of Stripe's about
-- its Checkout Session arrived. An order paid on return whose event has not
-- come within about fifteen minutes tells of a webhook that does not reach
-- the site (`Commerce\StripeStatus`), and refunds made in Stripe's dashboard
-- and delayed payments would not reach it either. NULL in both for an order
-- never paid by card.
--
-- IF NOT EXISTS, as 177's.
ALTER TABLE orders
    ADD COLUMN IF NOT EXISTS stripe_returned_at DATETIME NULL DEFAULT NULL AFTER stripe_session,
    ADD COLUMN IF NOT EXISTS stripe_event_at DATETIME NULL DEFAULT NULL AFTER stripe_returned_at;
