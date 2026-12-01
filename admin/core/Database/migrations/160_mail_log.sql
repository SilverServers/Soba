-- Migration 160: every email the site sends, and how it went (`Mail\Sent`).
--
-- ONE ROW A MESSAGE, never its body: when, to whom, its subject (one that
-- carries a sign-in code is written without it), and what came of it: sent,
-- not sent and why, held while sending is paused (Settings → Email), or kept
-- in the mail file instead of sent (config.php's `mail_transport` 'log').
-- Read on Tools → Email log, and kept ninety days.

CREATE TABLE IF NOT EXISTS mail_log (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    sent_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    recipients VARCHAR(500) NOT NULL DEFAULT '',
    subject    VARCHAR(255) NOT NULL DEFAULT '',
    outcome    VARCHAR(10)  NOT NULL,
    via        VARCHAR(10)  NOT NULL DEFAULT '',
    error      VARCHAR(500) NOT NULL DEFAULT '',
    PRIMARY KEY (id),
    KEY idx_mail_log_sent (sent_at),
    KEY idx_mail_log_outcome (outcome, sent_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
