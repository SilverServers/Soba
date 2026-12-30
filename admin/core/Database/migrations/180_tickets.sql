-- Migration 180: support tickets, in their own pool beside the forms' inbox
-- (`Tickets\Store`). Times are UTC, as the CMS keeps them.
--
-- tickets: one row a ticket.
--   form_id      the form it was opened through (a form whose Settings open
--                tickets); NULL when it was opened in the admin for a caller
--   number       the six digits its customer sees and says, #482913: random,
--                so nobody counts a site's tickets by them
--   access_key   the secret half of its customer's link, /<number>/<key>/
--   status       open (needs a reply) · waiting (on the customer) · closed · spam
--   is_read      0 until someone opens it, and again whenever its customer
--                writes: the dashboard's and the sidebar's unread count
--   data         the form's answers, by field name, as a submission keeps them
--   source       web (a form) · email · staff (opened for a caller)
--   token_hash   the form page's time-trap token, so one page opens one ticket
--   customer_at  its customer's last message; staff_at, the last reply sent
--
-- ticket_messages: the conversation, oldest first.
--   kind         customer · reply (from the admin, emailed to the customer) ·
--                note (the admin's own, never sent) · event (a change, as a line)
--   author       the name shown, as it was when written
--   via          web · email · staff
--   message_id   the email's Message-ID, sent or read: a reply to it is known
--                by it, and an email read twice is filed once
--   mailed       a reply: 1 its email went, 0 it did not; NULL nothing to send
--
-- ticket_files: attachments. The web server serves each from
-- www/uploads/tickets/<folder>/<stored>; the folder, 32 random hex digits, is
-- the secret part of its address. message_id is NULL while an upload waits for
-- the message it was picked for.
--
-- CREATED ONLY WHERE MISSING, with the columns a site that kept its own
-- tickets before 0.8.6 already has, so its tickets, their conversations and
-- files are kept as they are and its customers' links open the same tickets.
CREATE TABLE IF NOT EXISTS tickets (
    id            INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    form_id       INT UNSIGNED  NULL DEFAULT NULL,
    number        INT UNSIGNED  NOT NULL,
    access_key    CHAR(32)      NOT NULL,
    subject       VARCHAR(200)  NOT NULL,
    topic         VARCHAR(80)   NOT NULL DEFAULT '',
    status        VARCHAR(16)   NOT NULL DEFAULT 'open',
    is_read       TINYINT(1)    NOT NULL DEFAULT 0,
    name          VARCHAR(150)  NOT NULL,
    email         VARCHAR(255)  NOT NULL,
    phone         VARCHAR(50)   NOT NULL DEFAULT '',
    website       VARCHAR(255)  NOT NULL DEFAULT '',
    data          LONGTEXT      NULL DEFAULT NULL,
    assigned_to   INT UNSIGNED  NULL DEFAULT NULL,
    source        VARCHAR(16)   NOT NULL DEFAULT 'web',
    opened_by     INT UNSIGNED  NULL DEFAULT NULL,
    token_hash    CHAR(64)      NULL DEFAULT NULL,
    ip_address    VARCHAR(45)   NULL DEFAULT NULL,
    user_agent    VARCHAR(300)  NULL DEFAULT NULL,
    spam_reason   VARCHAR(255)  NULL DEFAULT NULL,
    created_at    DATETIME      NOT NULL,
    updated_at    DATETIME      NOT NULL,
    customer_at   DATETIME      NULL DEFAULT NULL,
    staff_at      DATETIME      NULL DEFAULT NULL,
    closed_at     DATETIME      NULL DEFAULT NULL,

    PRIMARY KEY (id),
    UNIQUE KEY uq_tickets_number (number),
    UNIQUE KEY uq_tickets_token (token_hash),
    KEY idx_tickets_status (status, updated_at),
    KEY idx_tickets_email (email),
    KEY idx_tickets_assigned (assigned_to, status),
    KEY idx_tickets_ip (ip_address, created_at),
    KEY idx_tickets_unread (is_read, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_messages (
    id            INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    ticket_id     INT UNSIGNED  NOT NULL,
    kind          VARCHAR(16)   NOT NULL,
    user_id       INT UNSIGNED  NULL DEFAULT NULL,
    author        VARCHAR(150)  NOT NULL DEFAULT '',
    body          MEDIUMTEXT    NOT NULL,
    via           VARCHAR(16)   NOT NULL DEFAULT 'web',
    message_id    VARCHAR(255)  NULL DEFAULT NULL,
    mailed        TINYINT(1)    NULL DEFAULT NULL,
    created_at    DATETIME      NOT NULL,

    PRIMARY KEY (id),
    UNIQUE KEY uq_ticket_messages_message_id (message_id),
    KEY idx_ticket_messages_ticket (ticket_id, id),
    CONSTRAINT fk_ticket_messages_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_files (
    id            INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    ticket_id     INT UNSIGNED  NULL DEFAULT NULL,
    message_id    INT UNSIGNED  NULL DEFAULT NULL,
    name          VARCHAR(255)  NOT NULL,
    mime          VARCHAR(100)  NOT NULL,
    bytes         INT UNSIGNED  NOT NULL,
    folder        CHAR(32)      NOT NULL,
    -- QUOTED: STORED is a reserved word in MySQL 8, which refuses it bare.
    `stored`      VARCHAR(255)  NOT NULL,
    created_at    DATETIME      NOT NULL,

    PRIMARY KEY (id),
    UNIQUE KEY uq_ticket_files_folder (folder),
    KEY idx_ticket_files_ticket (ticket_id),
    KEY idx_ticket_files_message (message_id),
    KEY idx_ticket_files_waiting (message_id, created_at),
    CONSTRAINT fk_ticket_files_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
