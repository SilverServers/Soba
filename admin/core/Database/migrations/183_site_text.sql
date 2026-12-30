-- Migration 183: one list of the phrases public pages say, kept by language
-- (`Site\Words`, Settings → Site text).
--
-- What a site changed on Settings → Words was kept as its first language's and
-- its second's (`site_words`, `site_words_second`), so choosing another first
-- language gave French pages the English wording. It is kept under the
-- language it is in: `site_text.en`, `site_text.fr`. The two ways to write
-- Chinese are two languages, and a second language that is the first's by
-- another place (fr and fr-CA) is kept under its whole tag.
--
-- The three words a shop typed on Settings → Shop (the basket's name, the
-- button's and the thanks on a receipt) join them, in the site's own language.
--
-- An option was at most 64 KB. A site that writes every phrase in a language
-- whose letters take three bytes needs more.
ALTER TABLE options MODIFY option_value MEDIUMTEXT NULL;

INSERT INTO options (option_key, option_value)
SELECT CONCAT('site_text.', IF(l.tag LIKE 'zh-%', l.tag, SUBSTRING_INDEX(l.tag, '-', 1))), w.option_value
  FROM options w
  JOIN (SELECT LOWER(COALESCE((SELECT NULLIF(TRIM(o.option_value), '') FROM options o WHERE o.option_key = 'site_language'), 'en')) AS tag) l
 WHERE w.option_key = 'site_words'
   AND w.option_value LIKE '{"%'
   AND JSON_VALID(w.option_value)
ON DUPLICATE KEY UPDATE option_value = VALUES(option_value);

INSERT INTO options (option_key, option_value)
SELECT CONCAT('site_text.', IF(s.tag LIKE 'zh-%' OR SUBSTRING_INDEX(s.tag, '-', 1) = SUBSTRING_INDEX(l.tag, '-', 1), s.tag, SUBSTRING_INDEX(s.tag, '-', 1))), w.option_value
  FROM options w
  JOIN (SELECT LOWER(COALESCE((SELECT NULLIF(TRIM(o.option_value), '') FROM options o WHERE o.option_key = 'site_language'), 'en')) AS tag) l
  JOIN (SELECT LOWER(TRIM(o.option_value)) AS tag FROM options o WHERE o.option_key = 'site_language_second') s
 WHERE w.option_key = 'site_words_second'
   AND w.option_value LIKE '{"%'
   AND JSON_VALID(w.option_value)
   AND s.tag <> ''
   AND s.tag <> l.tag
ON DUPLICATE KEY UPDATE option_value = VALUES(option_value);

-- A shop's three: the option made first when there is none, then each word set
-- in it that was typed.
INSERT INTO options (option_key, option_value)
SELECT CONCAT('site_text.', IF(l.tag LIKE 'zh-%', l.tag, SUBSTRING_INDEX(l.tag, '-', 1))), '{}'
  FROM (SELECT LOWER(COALESCE((SELECT NULLIF(TRIM(o.option_value), '') FROM options o WHERE o.option_key = 'site_language'), 'en')) AS tag) l
 WHERE EXISTS (SELECT 1 FROM options w WHERE w.option_key IN ('commerce_word_basket', 'commerce_word_add', 'commerce_thanks') AND TRIM(w.option_value) <> '')
ON DUPLICATE KEY UPDATE option_key = VALUES(option_key);

UPDATE options t
  JOIN (SELECT LOWER(COALESCE((SELECT NULLIF(TRIM(o.option_value), '') FROM options o WHERE o.option_key = 'site_language'), 'en')) AS tag) l
  JOIN (SELECT TRIM(o.option_value) AS word FROM options o WHERE o.option_key = 'commerce_word_basket') w
   SET t.option_value = JSON_SET(t.option_value, '$.basket', w.word)
 WHERE t.option_key = CONCAT('site_text.', IF(l.tag LIKE 'zh-%', l.tag, SUBSTRING_INDEX(l.tag, '-', 1)))
   AND w.word <> '';

UPDATE options t
  JOIN (SELECT LOWER(COALESCE((SELECT NULLIF(TRIM(o.option_value), '') FROM options o WHERE o.option_key = 'site_language'), 'en')) AS tag) l
  JOIN (SELECT TRIM(o.option_value) AS word FROM options o WHERE o.option_key = 'commerce_word_add') w
   SET t.option_value = JSON_SET(t.option_value, '$.basket_add', w.word)
 WHERE t.option_key = CONCAT('site_text.', IF(l.tag LIKE 'zh-%', l.tag, SUBSTRING_INDEX(l.tag, '-', 1)))
   AND w.word <> '';

UPDATE options t
  JOIN (SELECT LOWER(COALESCE((SELECT NULLIF(TRIM(o.option_value), '') FROM options o WHERE o.option_key = 'site_language'), 'en')) AS tag) l
  JOIN (SELECT TRIM(o.option_value) AS word FROM options o WHERE o.option_key = 'commerce_thanks') w
   SET t.option_value = JSON_SET(t.option_value, '$.order_thanks', w.word)
 WHERE t.option_key = CONCAT('site_text.', IF(l.tag LIKE 'zh-%', l.tag, SUBSTRING_INDEX(l.tag, '-', 1)))
   AND w.word <> '';

DELETE FROM options
 WHERE option_key IN ('site_words', 'commerce_word_basket', 'commerce_word_add', 'commerce_thanks');

-- A second language's wording whose language is not chosen now has nothing to
-- say which it is in, and is left where it is.
DELETE w FROM options w
  JOIN options s ON s.option_key = 'site_language_second' AND TRIM(s.option_value) <> ''
 WHERE w.option_key = 'site_words_second';
