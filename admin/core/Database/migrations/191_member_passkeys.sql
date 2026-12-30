-- Migration 191: a member of the site's signing in with a passkey.
--
-- `member_passkeys` is one row per passkey a member added on their account's
-- settings, kept as `user_passkeys` keeps an admin user's (migration 175):
-- the same columns, read by the same class (`Security\Passkeys`), and a table
-- of their own, as everything of a member's is. Deleting the member deletes
-- theirs.
--
-- A new table and nothing else: a site updated to it has no members' passkeys,
-- and every way a member signed in before is as it was.
CREATE TABLE IF NOT EXISTS member_passkeys (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    member_id       INT UNSIGNED    NOT NULL,
    name            VARCHAR(100)    NOT NULL,
    credential_hash BINARY(32)      NOT NULL,
    credential_id   VARBINARY(1023) NOT NULL,
    user_handle     VARBINARY(64)   NOT NULL,
    public_key      TEXT            NOT NULL,
    algorithm       SMALLINT        NOT NULL,
    sign_count      INT UNSIGNED    NOT NULL DEFAULT 0,
    created_at      DATETIME        NOT NULL,
    last_used_at    DATETIME        NULL,

    PRIMARY KEY (id),
    UNIQUE KEY uq_member_passkeys_credential (credential_hash),
    KEY idx_member_passkeys_member (member_id),
    CONSTRAINT fk_member_passkeys_member FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
