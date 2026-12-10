-- Migration 172: the initials a signer typed where a document's wording asks
-- for them (`Documents\Marks`: a line of its own reading
-- `[initials: Renter initials for the liability waiver]`).
--
-- document_signatures.initials  each mark's words and the initials typed in it,
--                               in the order the wording has them, as JSON
--                               (`[{"label": "...", "initials": "JVW"}]`).
--                               NULL for a document with no marks, and for
--                               every copy signed before this migration.
--
-- IF NOT EXISTS, as 171's: a site that made a column itself, with this name,
-- finds nothing to do here and keeps its values.
ALTER TABLE document_signatures
    ADD COLUMN IF NOT EXISTS initials TEXT NULL DEFAULT NULL AFTER name;
