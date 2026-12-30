-- Migration 185: a page anyone with its address can read, listed nowhere.
--
-- What an entry has had since migration 176: a page whose status is `unlisted`
-- is read at its address by anyone, signed in or not (`Post::reachable()`),
-- and says noindex. The site's search, its sitemap and every other list ask
-- `Page::live()`, which asks for `published` alone.
--
-- Added at the end of the list, so the change is instant on a large table,
-- and every page keeps the status it had.

ALTER TABLE pages
    MODIFY COLUMN status ENUM('published', 'password', 'private', 'trash', 'members', 'unlisted') NOT NULL DEFAULT 'private';
