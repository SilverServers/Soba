-- Migration 153: a lesson's address is unique within its course.
--
-- An entry's slug has been unique across every type within its language
-- (migration 124's `uq_posts_lang_slug`), because `/{type}/{slug}` is found by
-- the slug alone. A lesson's address is its course's, then its own —
-- `/{course type}/{course}/{lesson}` (`Content\Courses`) — so two courses may
-- each have an "Introduction". `slug_scope` is the course a lesson's slug
-- belongs to, and 0 for every other entry, which keeps every other address
-- exactly as unique as it was.
--
-- IF [NOT] EXISTS, as 124 is: a database that already has the column or key is
-- left as it is.
ALTER TABLE posts
    ADD COLUMN IF NOT EXISTS slug_scope INT UNSIGNED NOT NULL DEFAULT 0 AFTER slug,
    DROP INDEX IF EXISTS uq_posts_lang_slug,
    ADD UNIQUE KEY IF NOT EXISTS uq_posts_lang_scope_slug (lang, slug_scope, slug);
