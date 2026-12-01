-- Migration 162: who uploaded each library file (`Models\Media::mayDelete()`).
--
-- AN AUTHOR DELETES ONLY THE FILES THEY UPLOADED; an editor or above deletes
-- any, as before. The account that sent a file through the media API (the
-- library, the media picker, a gallery field) is kept with it. A file from
-- before this, or one an import, the command line or a visitor's form brought
-- in, or the site's own, has none, and only an editor or above deletes it. An
-- account deleted leaves its files behind with no one named.

ALTER TABLE attachments
    ADD COLUMN uploaded_by INT UNSIGNED NULL DEFAULT NULL AFTER sizes,
    ADD KEY idx_attachments_uploaded_by (uploaded_by),
    ADD CONSTRAINT fk_attachments_uploaded_by FOREIGN KEY (uploaded_by) REFERENCES users (id) ON DELETE SET NULL;
