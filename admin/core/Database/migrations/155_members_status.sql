-- Migration 155: pages, entries and files for members (`Members\Access::mayRead()`).
--
-- ── MEMBERS, BESIDE PASSWORD ────────────────────────────────────────────────
-- A page or an entry whose status is `members` is read by staff and by a
-- member signed in; with `members_course_id` set, only by a member that
-- course is open to (`course_access`, migration 154). Anyone else at its
-- address is told how to get in. Like a password one, it is left out of
-- every list, search, feed, sitemap and static copy: `Post::live()` asks for
-- `published` alone.
--
-- NO FOREIGN KEY on the course: a course deleted leaves the page readable by
-- staff alone, never by everyone, as SET NULL would.
--
-- ── A FILE FOR MEMBERS ──────────────────────────────────────────────────────
-- `attachments.visibility = 'members'`: kept with the private files, in
-- uploads/private, never served directly, and streamed by /files/{id} to
-- staff and to members (`FileController::serve()`).
--
-- Each value is added at the end of its list, so the change is instant on a
-- large table.

ALTER TABLE posts
    MODIFY COLUMN status ENUM('published', 'password', 'private', 'sample', 'trash', 'members') NOT NULL DEFAULT 'private',
    ADD COLUMN IF NOT EXISTS members_course_id INT UNSIGNED NULL DEFAULT NULL AFTER password_hash;

ALTER TABLE pages
    MODIFY COLUMN status ENUM('published', 'password', 'private', 'trash', 'members') NOT NULL DEFAULT 'private',
    ADD COLUMN IF NOT EXISTS members_course_id INT UNSIGNED NULL DEFAULT NULL AFTER password_hash;

ALTER TABLE attachments
    MODIFY COLUMN visibility ENUM('public', 'private', 'members') NOT NULL DEFAULT 'public';
