-- Migration 176: an entry anyone with its address can read, listed nowhere.
--
-- ── UNLISTED ────────────────────────────────────────────────────────────────
-- An entry whose status is `unlisted` is read at its address by anyone,
-- signed in or not (`Post::reachable()`), and its page says noindex. It is
-- in no list: its type's, a term's, a list on a page or the home page, the
-- feed, the sitemap, the site's search, or its neighbours' next and previous,
-- since each asks `Post::live()`, which asks for `published` alone. A static
-- copy has its page, linked from nowhere. Entries only: a page has no such
-- status.
--
-- Added at the end of the list, so the change is instant on a large table,
-- and every entry keeps the status it had.

ALTER TABLE posts
    MODIFY COLUMN status ENUM('published', 'password', 'private', 'sample', 'trash', 'members', 'unlisted') NOT NULL DEFAULT 'private';
