-- Migration 152: member accounts, kept apart from staff in every way.
--
-- ── A MEMBER IS NOT A USER ──────────────────────────────────────────────────
-- `users` are staff: the admin, its roles and its sign-in page. A member is a
-- visitor who made an account on the public site, to buy, to learn, to come
-- back. Their own table, their own sessions and their own sign-in attempts, so
-- nothing a member types, and no row a member owns, can ever be read as staff:
-- `Auth` never reads these tables and `Members\*` never reads `users`.
--
-- ── A SESSION ROW IS THE SESSION ────────────────────────────────────────────
-- A member's browser carries a random token in its own cookie (`cms_member`);
-- the row keeps its SHA-256, never the token. Deleting the row signs that
-- browser out on its next request, whatever else happens to the visitor's PHP
-- session: a staff log-out on the same browser empties that, and leaves this.
--
-- ── A LINK IS A PASSWORD FOR ONE USE ────────────────────────────────────────
-- `member_tokens` holds the SHA-256 of each link mailed to a member: to choose
-- a new password, or to confirm an address. Each is good once, until it
-- expires; `email` is the address a confirm link proves, which may be a new one.
--
-- ── ATTEMPTS ARE COUNTED IN THEIR OWN ROWS ──────────────────────────────────
-- The staff sign-in's numbers (Security → Login protection) are used, but a
-- member's failed attempts are never written to `security_log` or counted
-- against the staff sign-in: a visitor guessing at the account page must not
-- shut the owner out of the admin from the same address.
--
-- ── AN ORDER KNOWS ITS MEMBER ───────────────────────────────────────────────
-- `orders.member_id` is the member who placed it, or who proved the address it
-- was placed with. SET NULL, not CASCADE: an account deleted keeps the books.

CREATE TABLE IF NOT EXISTS members (
    id                 INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    email              VARCHAR(190)  NOT NULL,
    name               VARCHAR(190)  NOT NULL DEFAULT '',
    password_hash      VARCHAR(255)  NOT NULL DEFAULT '',
    status             ENUM('active', 'suspended') NOT NULL DEFAULT 'active',
    email_confirmed_at DATETIME      NULL DEFAULT NULL,
    last_sign_in_at    DATETIME      NULL DEFAULT NULL,
    created_at         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_members_email (email),
    KEY idx_members_created (created_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS member_sessions (
    id           INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    member_id    INT UNSIGNED  NOT NULL,
    token_hash   CHAR(64)      NOT NULL,
    ip           VARCHAR(45)   NOT NULL DEFAULT '',
    user_agent   VARCHAR(255)  NOT NULL DEFAULT '',
    created_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_member_sessions_token (token_hash),
    KEY idx_member_sessions_member (member_id, last_seen_at),
    CONSTRAINT fk_member_sessions_member FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS member_tokens (
    id         INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    member_id  INT UNSIGNED  NOT NULL,
    purpose    ENUM('reset', 'confirm') NOT NULL,
    token_hash CHAR(64)      NOT NULL,
    email      VARCHAR(190)  NOT NULL DEFAULT '',
    ip_key     VARCHAR(64)   NOT NULL DEFAULT '',
    created_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME      NOT NULL,
    used_at    DATETIME      NULL DEFAULT NULL,

    PRIMARY KEY (id),
    UNIQUE KEY uq_member_tokens_hash (token_hash),
    KEY idx_member_tokens_member (member_id, purpose, created_at),
    KEY idx_member_tokens_ip (ip_key, created_at),
    CONSTRAINT fk_member_tokens_member FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS member_sign_ins (
    id         INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    member_id  INT UNSIGNED  NULL DEFAULT NULL,
    email      VARCHAR(190)  NOT NULL DEFAULT '',
    ip_key     VARCHAR(64)   NOT NULL DEFAULT '',
    outcome    VARCHAR(20)   NOT NULL,
    created_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    KEY idx_member_sign_ins_ip (ip_key, id),
    KEY idx_member_sign_ins_member (member_id, id),
    CONSTRAINT fk_member_sign_ins_member FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── A LOCK IS AN ADDRESS'S OR AN EMAIL'S ────────────────────────────────────
-- `ip_key` set and `email` blank: an address shut out of the member sign-in.
-- `email` set and `ip_key` blank: an account's address locked from everywhere
-- that has never signed in as it, an address with no member included, so the
-- lock itself never says which addresses are members'.
CREATE TABLE IF NOT EXISTS member_lockouts (
    id        INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    ip_key    VARCHAR(64)   NOT NULL DEFAULT '',
    email     VARCHAR(190)  NOT NULL DEFAULT '',
    attempts  INT UNSIGNED  NOT NULL DEFAULT 0,
    locked_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    until_at  DATETIME      NOT NULL,
    lifted_at DATETIME      NULL DEFAULT NULL,

    PRIMARY KEY (id),
    KEY idx_member_lockouts_ip (ip_key, until_at),
    KEY idx_member_lockouts_email (email, until_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE orders
    ADD COLUMN IF NOT EXISTS member_id INT UNSIGNED NULL DEFAULT NULL AFTER id,
    ADD KEY IF NOT EXISTS idx_orders_member (member_id),
    ADD CONSTRAINT fk_orders_member FOREIGN KEY IF NOT EXISTS (member_id) REFERENCES members (id) ON DELETE SET NULL;
