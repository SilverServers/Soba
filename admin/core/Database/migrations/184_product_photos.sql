-- Migration 184: a product's photos after its first, as its page reads them.
--
-- The products spreadsheet kept them as a list of ids ("12,15"), where a
-- product's page and its editor read a repeater's rows
-- ([{"image":12},{"image":15}]), so a product imported with several photos of
-- this site's showed its first alone. Each such list becomes its rows; one kept
-- as rows already is left as it is.
UPDATE post_meta
   SET meta_value = CONCAT('[{"image":', REPLACE(meta_value, ',', '},{"image":'), '}]')
 WHERE meta_key = 'product_gallery'
   AND meta_value REGEXP '^[0-9]+(,[0-9]+)*$';
