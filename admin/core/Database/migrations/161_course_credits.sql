-- Migration 161: who is credited on a course, and their share of its sales
-- (`Content\Credits`).
--
-- ── ONE ROW PER PERSON PER COURSE ───────────────────────────────────────────
-- A staff account credited on a course, with its share in basis points
-- (1250 is 12.5%): of the course's net sales, paid less refunded, rounded
-- down to the cent. A course can credit several people, and their shares need
-- not add to anything. Set by an administrator only, on the course's screen,
-- so no one sets their own. A Course author sees and edits only the courses
-- they are credited on, and their own figures (Sales by person); anyone else
-- credited sees their own figures too. Soba reports the figures; it never
-- moves money. A course or an account deleted takes its rows.

CREATE TABLE IF NOT EXISTS course_credits (
    course_id   INT UNSIGNED      NOT NULL,
    user_id     INT UNSIGNED      NOT NULL,
    share_bp    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at  DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (course_id, user_id),
    KEY idx_course_credits_user (user_id),
    CONSTRAINT fk_course_credits_course FOREIGN KEY (course_id) REFERENCES posts (id) ON DELETE CASCADE,
    CONSTRAINT fk_course_credits_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
