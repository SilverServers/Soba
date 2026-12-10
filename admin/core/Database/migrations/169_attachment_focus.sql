-- Migration 169: a picture's focal point (`Models\Media::focus()`).
--
-- A FRAME CUTS A PICTURE TO ITS OWN SHAPE: a gallery's tile, a product's
-- thumbnail, a card or a round face in a site's theme. The part that stays is
-- the picture's focal point, which staff set on the picture in the media
-- library: two whole percentages, across from its left edge and down from its
-- top, 0 to 100.
--
-- NULL IN BOTH IS "NONE SET", and the picture is cut about its centre, as
-- every picture was before. The two are set together and cleared together.
-- The point is the picture's own, so it stays through a rename and a
-- replaced file, which keep the row.

ALTER TABLE attachments
    ADD COLUMN focus_x TINYINT UNSIGNED NULL DEFAULT NULL AFTER alt_text,
    ADD COLUMN focus_y TINYINT UNSIGNED NULL DEFAULT NULL AFTER focus_x;
