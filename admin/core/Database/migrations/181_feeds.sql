-- Migration 181: posts brought in from a feed (`Content\FeedImport`).
--
-- A TYPE'S FEED, for a type made on the Content Types screen ("Bring in posts
-- from"); a type registered in code says `'feed'` in its definition.
--
-- feed_from    a publication's address, or a feed's own (RSS or Atom); NULL
--              brings in nothing.
-- feed_status  what a new post arrives as: 'published', or anything else
--              Private, for review.
-- feed_by      the account that saved it, which its entries are written as
--              while it is there (`FeedImport::author()`); its removal leaves
--              the site's first administrator.
--
-- IF NOT EXISTS, as 090's and 131's: a site that made these columns itself,
-- with these names, finds nothing to do here and keeps its values.
ALTER TABLE content_types
    ADD COLUMN IF NOT EXISTS feed_from   VARCHAR(2048) NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS feed_status VARCHAR(20)   NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS feed_by     INT UNSIGNED  NULL DEFAULT NULL;

-- EACH POST A TYPE HAS TAKEN, so none comes twice. A post is known by its GUID
-- (`guid_hash`, of its link when it has none), and by its link besides; a
-- known post is never touched again. The row outlives its entry: a deleted
-- entry's post is still known, and never comes back. A type's key, not its
-- row, since a type registered in code has none.
CREATE TABLE IF NOT EXISTS feed_items (
    id         INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    type_key   VARCHAR(50)   NOT NULL,
    guid_hash  CHAR(64)      NOT NULL,
    link_hash  CHAR(64)      NULL DEFAULT NULL,
    guid       VARCHAR(2048) NOT NULL,
    link       VARCHAR(2048) NOT NULL DEFAULT '',
    post_id    INT UNSIGNED  NULL DEFAULT NULL,
    came_at    DATETIME      NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_feed_items_guid (type_key, guid_hash),
    KEY idx_feed_items_link (type_key, link_hash),
    KEY idx_feed_items_post (post_id),
    CONSTRAINT fk_feed_items_post FOREIGN KEY (post_id) REFERENCES posts (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
