-- Migration 156: a member's progress through a course (`Members\Progress`).
--
-- One row per lesson a member has marked done, and when. A lesson marked not
-- done again loses its row. A member's account deleted takes theirs, and so
-- does a lesson deleted (CASCADE): progress is counted over the lessons a
-- course has now. Staff reading a lesson write nothing here.

CREATE TABLE IF NOT EXISTS lesson_progress (
    id           INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    member_id    INT UNSIGNED  NOT NULL,
    lesson_id    INT UNSIGNED  NOT NULL,
    completed_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_lesson_progress (member_id, lesson_id),
    KEY idx_lesson_progress_lesson (lesson_id),
    CONSTRAINT fk_lesson_progress_member FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE,
    CONSTRAINT fk_lesson_progress_lesson FOREIGN KEY (lesson_id) REFERENCES posts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
