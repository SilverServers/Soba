-- Migration 189: a signer's name and initials as their own browser drew them.
--
-- A signed copy prints the letters of Western European languages. A name typed
-- in any other, 陳大文 or Амина, is drawn by the browser it was typed in, and
-- the copy prints that drawing (`Documents\Signing`).
--
-- document_signatures.drawn  each such text and its picture, a PNG in base64,
--                            as JSON (`{"陳大文": "iVBORw0..."}`), so a rental's
--                            agreement can print it too. NULL where every
--                            letter prints, and for every copy signed before
--                            this migration.
ALTER TABLE document_signatures
    ADD COLUMN IF NOT EXISTS drawn MEDIUMTEXT NULL DEFAULT NULL AFTER initials;
