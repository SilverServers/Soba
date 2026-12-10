-- Migration 170: a type with no archive of its own.
--
-- content_types.archive_at  where a type's entries are listed, when it is not
--                           the type's own archive at its Public URL: NULL for
--                           its own archive, as every type had; '' for none;
--                           or a path on the site, such as /workshops, used in
--                           its archive's place. A type registered in code says
--                           'archive' => false, or 'archive' => '/workshops/',
--                           in its definition.
--
-- IF NOT EXISTS, as 149's: a site that made the column itself, with this name,
-- finds nothing to do here and keeps its values.
ALTER TABLE content_types
    ADD COLUMN IF NOT EXISTS archive_at VARCHAR(500) NULL DEFAULT NULL AFTER first_page_extra;
