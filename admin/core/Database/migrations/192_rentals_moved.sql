-- Migration 192: what a rental moved to other days leaves signed.
--
-- A rental that is moved (`Rentals\Move`) keeps each document signed for its
-- earlier days as it was signed, and asks for it again for the new ones.
--
-- document_signatures.superseded_at  when the rental it was signed for was
--                                    moved to other days, so it no longer
--                                    counts as signed (`Documents::
--                                    unsignedFor()`). NULL while it stands.
ALTER TABLE document_signatures
    ADD COLUMN IF NOT EXISTS superseded_at DATETIME NULL DEFAULT NULL AFTER signed_at;
