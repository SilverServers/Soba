-- Migration 154: who may open which course (`Members\Access`).
--
-- ── ONE RECORD PER MEMBER PER COURSE ────────────────────────────────────────
-- How it came (`source`: bought, free or granted), when, and from which order
-- when it was bought. Revoked by staff, it keeps its row with the moment and
-- who did it, so it can be restored and its history read; a member's account
-- deleted takes theirs (CASCADE), and a course is never deleted while it has
-- any (`Content\Courses::removalRefused()`).
--
-- ── AN ORDER'S LINE GIVES ITS COURSE ONCE ───────────────────────────────────
-- `order_items.access_given_at` is stamped the first time a paid order's
-- course line gives its member access, however the order became paid: the
-- checkout and its gateway, staff marking it paid, a manual order taken as
-- paid, or a guest's order claimed once the member proved its address. A
-- line already stamped gives nothing again, so an order refunded and
-- reinstated, or paid twice, never restores access staff took away.

CREATE TABLE IF NOT EXISTS course_access (
    id          INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    member_id   INT UNSIGNED  NOT NULL,
    course_id   INT UNSIGNED  NOT NULL,
    source      ENUM('bought', 'free', 'granted') NOT NULL,
    order_id    INT UNSIGNED  NULL DEFAULT NULL,
    given_by    VARCHAR(190)  NOT NULL DEFAULT '',
    given_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revoked_at  DATETIME      NULL DEFAULT NULL,
    revoked_by  VARCHAR(190)  NOT NULL DEFAULT '',
    PRIMARY KEY (id),
    UNIQUE KEY uq_course_access (member_id, course_id),
    KEY idx_course_access_course (course_id),
    CONSTRAINT fk_course_access_member FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE,
    CONSTRAINT fk_course_access_course FOREIGN KEY (course_id) REFERENCES posts (id) ON DELETE CASCADE,
    CONSTRAINT fk_course_access_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE order_items
    ADD COLUMN IF NOT EXISTS access_given_at DATETIME NULL DEFAULT NULL AFTER restocked_qty;
