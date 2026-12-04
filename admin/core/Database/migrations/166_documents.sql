-- Migration 166: documents signed at checkout, kept as PDFs (`Documents\*`).
--
-- ── A DOCUMENT AND ITS VERSIONS ─────────────────────────────────────────────
-- Staff keep a site's documents (a rental agreement, waivers) and choose what
-- each applies to: every rental, every booking, some items, or the items
-- filed under some terms (`applies`, JSON). Its version is made from its
-- wording, the day it last changed and six characters of its hash, as the
-- booking terms' are, and each version's wording is kept for good
-- (`document_versions`), so a signed copy always says what was signed.
--
-- ── A SIGNATURE IS KEPT AS A PDF ────────────────────────────────────────────
-- Each signing is a row: the document and version signed, the rental or
-- booking it is for, the typed full name, the drawn signature (a private
-- library file), when, the address it came from, and where (the checkout, or
-- the counter, with the staff account beside). Its PDF, written by the site
-- itself (`Documents\Pdf`), is a private library file too, emailed to the
-- customer and read by them through their rental's or booking's own address.

CREATE TABLE IF NOT EXISTS documents (
    id         INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    title      VARCHAR(190)      NOT NULL,
    wording    MEDIUMTEXT        NOT NULL,
    version    VARCHAR(20)       NOT NULL DEFAULT '',
    applies    JSON              NULL,
    position   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS document_versions (
    document_id INT UNSIGNED NOT NULL,
    version     VARCHAR(20)  NOT NULL,
    title       VARCHAR(190) NOT NULL,
    wording     MEDIUMTEXT   NOT NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (document_id, version),
    CONSTRAINT fk_document_versions_document FOREIGN KEY (document_id) REFERENCES documents (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS document_signatures (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    document_id      INT UNSIGNED NOT NULL,
    version          VARCHAR(20)  NOT NULL,
    rental_id        INT UNSIGNED NULL DEFAULT NULL,
    booking_id       INT UNSIGNED NULL DEFAULT NULL,
    name             VARCHAR(190) NOT NULL,
    signature_id     INT UNSIGNED NULL DEFAULT NULL,
    pdf_id           INT UNSIGNED NULL DEFAULT NULL,
    ip               VARCHAR(45)  NOT NULL DEFAULT '',
    signed_where     VARCHAR(10)  NOT NULL DEFAULT 'checkout',
    user_id          INT UNSIGNED NULL DEFAULT NULL,
    signed_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_document_signatures_rental (rental_id),
    KEY idx_document_signatures_booking (booking_id),
    CONSTRAINT fk_document_signatures_document FOREIGN KEY (document_id) REFERENCES documents (id),
    CONSTRAINT fk_document_signatures_rental FOREIGN KEY (rental_id) REFERENCES rentals (id) ON DELETE CASCADE,
    CONSTRAINT fk_document_signatures_signature FOREIGN KEY (signature_id) REFERENCES attachments (id),
    CONSTRAINT fk_document_signatures_pdf FOREIGN KEY (pdf_id) REFERENCES attachments (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
