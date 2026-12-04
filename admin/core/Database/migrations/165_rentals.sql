-- Migration 165: rentals by the day (`Rentals\*`).
--
-- ── AN ITEM'S UNITS ARE ROWS, NOT A FIELD ───────────────────────────────────
-- An item rented by the day is an entry of a type with the Rentable archetype;
-- its rates, deposit and how it is booked are its fields. Its units are rows
-- here, each with its own number and a serial number, so a rental can name
-- the unit it went out as, a retired unit stays for its history, and a serial
-- number never reaches anything the public side reads: it is in no field, so
-- no template, structured data, feed, search, static copy or shop API has it.
--
-- ── A UNIT IS HELD BY A RENTAL FROM ITS PICKUP DAY TO ITS RETURN DAY ────────
-- A rental's line names how many of an item it takes for a span of days, and
-- the units it takes (`rental_line_units`) are chosen when its place is held
-- at the checkout, under a lock, so two renters cannot take the last unit.
-- Staff may give it another free unit at check-out. A unit out of service for
-- a span of days (`rental_outages`) is held by nothing else those days.
--
-- ── `status` OF A RENTAL ────────────────────────────────────────────────────
-- pending    paying on Stripe's page, its units held until `held_until` (UTC)
-- requested  a reservation request, its units held until staff confirm or decline
-- confirmed  paid online, or a request staff confirmed
-- out        checked out, at least one unit with the renter
-- returned   every unit back
-- declined   a request staff declined
-- cancelled  let go: unpaid past its hold, or cancelled by staff
--
-- ── `back_as`, NOT `condition` ──────────────────────────────────────────────
-- How a unit came back, good or damaged. Not `condition`, which MySQL reserves.

CREATE TABLE IF NOT EXISTS rental_units (
    id         INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    post_id    INT UNSIGNED      NOT NULL,
    number     VARCHAR(40)       NOT NULL,
    serial     VARCHAR(120)      NOT NULL DEFAULT '',
    position   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    retired_at DATETIME          NULL DEFAULT NULL,
    created_at DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_rental_units_number (post_id, number),
    CONSTRAINT fk_rental_units_post FOREIGN KEY (post_id) REFERENCES posts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- OUT OF SERVICE for a span of days, both included (a repair): held by nothing else.
CREATE TABLE IF NOT EXISTS rental_outages (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    unit_id    INT UNSIGNED NOT NULL,
    starts_on  DATE         NOT NULL,
    ends_on    DATE         NOT NULL,
    reason     VARCHAR(255) NOT NULL DEFAULT '',
    created_by INT UNSIGNED NULL DEFAULT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_rental_outages_unit (unit_id, starts_on, ends_on),
    CONSTRAINT fk_rental_outages_unit FOREIGN KEY (unit_id) REFERENCES rental_units (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rentals (
    id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id           INT UNSIGNED NULL DEFAULT NULL,
    token              CHAR(32)     NOT NULL,
    status             VARCHAR(12)  NOT NULL DEFAULT 'pending',
    -- online: paid by card on Stripe's page; reserve: a reservation request, paid in person.
    kind               VARCHAR(8)   NOT NULL DEFAULT 'online',
    held_until         DATETIME     NULL DEFAULT NULL,
    pickup_on          DATE         NOT NULL,
    return_on          DATE         NOT NULL,
    member_id          INT UNSIGNED NULL DEFAULT NULL,
    name               VARCHAR(190) NOT NULL DEFAULT '',
    email              VARCHAR(190) NOT NULL DEFAULT '',
    phone              VARCHAR(60)  NOT NULL DEFAULT '',
    delivery           TINYINT(1)   NOT NULL DEFAULT 0,
    delivery_address   TEXT         NULL,
    delivery_notes     TEXT         NULL,
    delivery_fee       INT UNSIGNED NULL DEFAULT NULL,
    -- THE DEPOSIT: its total, how it is taken (in_person, hold: a hold on the
    -- card approved at pickup, charge: charged at pickup and refunded at
    -- check-in), where it stands, and Stripe's names for it.
    deposit_total      INT UNSIGNED NOT NULL DEFAULT 0,
    deposit_how        VARCHAR(10)  NOT NULL DEFAULT 'in_person',
    deposit_status     VARCHAR(10)  NOT NULL DEFAULT 'due',
    deposit_session    VARCHAR(120) NULL DEFAULT NULL,
    deposit_intent     VARCHAR(120) NULL DEFAULT NULL,
    deposit_held_at    DATETIME     NULL DEFAULT NULL,
    deposit_kept       INT UNSIGNED NOT NULL DEFAULT 0,
    deposit_reason     TEXT         NULL,
    stripe_customer    VARCHAR(120) NULL DEFAULT NULL,
    -- PHOTO ID EXAMINED at check-out, with the staff member's initials; never a scan.
    id_checked_by      VARCHAR(40)  NULL DEFAULT NULL,
    id_checked_at      DATETIME     NULL DEFAULT NULL,
    created_by         INT UNSIGNED NULL DEFAULT NULL,
    confirmed_at       DATETIME     NULL DEFAULT NULL,
    out_at             DATETIME     NULL DEFAULT NULL,
    returned_at        DATETIME     NULL DEFAULT NULL,
    pickup_reminded_at DATETIME     NULL DEFAULT NULL,
    return_reminded_at DATETIME     NULL DEFAULT NULL,
    hold_flagged_at    DATETIME     NULL DEFAULT NULL,
    created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_rentals_token (token),
    KEY idx_rentals_status (status, pickup_on),
    KEY idx_rentals_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A LINE: one item, how many of it, for one span. Its fee is for all of them;
-- `parts` is how the fee was made (`Rentals\Pricing`), as JSON.
CREATE TABLE IF NOT EXISTS rental_lines (
    id            INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    rental_id     INT UNSIGNED      NOT NULL,
    post_id       INT UNSIGNED      NOT NULL,
    order_item_id INT UNSIGNED      NULL DEFAULT NULL,
    title         VARCHAR(255)      NOT NULL DEFAULT '',
    quantity      SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    pickup_on     DATE              NOT NULL,
    return_on     DATE              NOT NULL,
    days          SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    unit_fee      INT UNSIGNED      NOT NULL DEFAULT 0,
    fee           INT UNSIGNED      NOT NULL DEFAULT 0,
    parts         JSON              NULL,
    deposit       INT UNSIGNED      NOT NULL DEFAULT 0,
    booking       VARCHAR(8)        NOT NULL DEFAULT 'online',
    position      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_rental_lines_rental (rental_id),
    KEY idx_rental_lines_post (post_id, pickup_on, return_on),
    CONSTRAINT fk_rental_lines_rental FOREIGN KEY (rental_id) REFERENCES rentals (id) ON DELETE CASCADE,
    CONSTRAINT fk_rental_lines_post FOREIGN KEY (post_id) REFERENCES posts (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- THE UNITS A LINE TAKES, and how each went out and came back.
CREATE TABLE IF NOT EXISTS rental_line_units (
    line_id  INT UNSIGNED NOT NULL,
    unit_id  INT UNSIGNED NOT NULL,
    out_at   DATETIME     NULL DEFAULT NULL,
    back_at  DATETIME     NULL DEFAULT NULL,
    back_as  VARCHAR(10)  NULL DEFAULT NULL,
    keep     INT UNSIGNED NOT NULL DEFAULT 0,
    notes    TEXT         NULL,
    PRIMARY KEY (line_id, unit_id),
    KEY idx_rental_line_units_unit (unit_id),
    CONSTRAINT fk_rental_line_units_line FOREIGN KEY (line_id) REFERENCES rental_lines (id) ON DELETE CASCADE,
    CONSTRAINT fk_rental_line_units_unit FOREIGN KEY (unit_id) REFERENCES rental_units (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A RENTAL'S HISTORY: each step, who took it and when (`event`), and staff's notes (`note`).
CREATE TABLE IF NOT EXISTS rental_log (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    rental_id  INT UNSIGNED NOT NULL,
    kind       VARCHAR(8)   NOT NULL DEFAULT 'event',
    body       TEXT         NOT NULL,
    user_id    INT UNSIGNED NULL DEFAULT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_rental_log_rental (rental_id, created_at),
    CONSTRAINT fk_rental_log_rental FOREIGN KEY (rental_id) REFERENCES rentals (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- WHAT WAS TAKEN IN PERSON: the fee, the deposit or the delivery, by card, cash or cheque, with a reference.
CREATE TABLE IF NOT EXISTS rental_payments (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    rental_id  INT UNSIGNED NOT NULL,
    what       VARCHAR(10)  NOT NULL,
    method     VARCHAR(10)  NOT NULL,
    amount     INT          NOT NULL,
    reference  VARCHAR(120) NOT NULL DEFAULT '',
    user_id    INT UNSIGNED NULL DEFAULT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_rental_payments_rental (rental_id),
    CONSTRAINT fk_rental_payments_rental FOREIGN KEY (rental_id) REFERENCES rentals (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- CONDITION PHOTOS, kept privately with the rental (a private library file), at check-out or check-in.
CREATE TABLE IF NOT EXISTS rental_photos (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    rental_id     INT UNSIGNED NOT NULL,
    unit_id       INT UNSIGNED NULL DEFAULT NULL,
    attachment_id INT UNSIGNED NOT NULL,
    stage         VARCHAR(4)   NOT NULL,
    user_id       INT UNSIGNED NULL DEFAULT NULL,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_rental_photos_rental (rental_id),
    CONSTRAINT fk_rental_photos_rental FOREIGN KEY (rental_id) REFERENCES rentals (id) ON DELETE CASCADE,
    CONSTRAINT fk_rental_photos_attachment FOREIGN KEY (attachment_id) REFERENCES attachments (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
