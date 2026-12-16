-- Migration 175: signing in with a passkey (`Security\Passkeys`, `Security\WebAuthn`).
--
-- `user_passkeys` is one row per passkey an account added from its own account
-- screen, one for each device it likes, under the name its owner gave it.
--
--   credential_hash  SHA-256 of the credential's id: what a sign-in looks up,
--                    and unique (an id may be up to 1,023 bytes, longer than
--                    an index takes)
--   credential_id    the id itself, given back to the browser so a device
--                    that already holds one for the account makes no second
--   user_handle      the account's own random 32 bytes, the same for each of
--                    its passkeys: what the device keeps to name the account
--   public_key       the passkey's public key, as a PEM OpenSSL reads. A copy
--                    of this table signs no one in.
--   algorithm        COSE: -7 for ES256, -257 for RS256
--   sign_count       the device's counter as last seen; a sign-in whose
--                    counter does not go up is refused
--
-- A new table and nothing else: a site updated to it has no passkeys, and
-- every way it signed in before is as it was.
CREATE TABLE IF NOT EXISTS user_passkeys (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    user_id         INT UNSIGNED    NOT NULL,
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
    UNIQUE KEY uq_user_passkeys_credential (credential_hash),
    KEY idx_user_passkeys_user (user_id),
    CONSTRAINT fk_user_passkeys_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
