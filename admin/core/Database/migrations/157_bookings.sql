-- Migration 157: bookings in time slots (`Bookings\*`).
--
-- ── A SCHEDULE MAKES TIMES; A TIME IS WHAT IS BOOKED ────────────────────────
-- Staff say when the site runs things: seasons (a span of dates, the weekdays
-- in it, and the times each of those days starts something, each with how
-- many groups can start at once) and changes over a span of days (closed, or
-- other times). `Bookings\Schedule` makes `booking_times` from them, a row for
-- each bookable offering at each time on each day, and keeps them in step
-- whenever the schedule or an offering changes; staff add one-off times of
-- their own. A booking is of one of those rows.
--
-- ── A TIME SOMEONE BOOKED IS NEVER MOVED OR DELETED ─────────────────────────
-- When the schedule no longer wants a time that has ever been booked, its row
-- stays where it is, closed to new bookings, its note saying why. Only a time
-- nobody has booked is deleted, which is what `bookings.time_id` (RESTRICT)
-- holds the code to.
--
-- ── `at_once` ───────────────────────────────────────────────────────────────
-- How many groups can start at a time at once. Not `groups`, which MySQL 8
-- reserves.

CREATE TABLE IF NOT EXISTS booking_seasons (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    opens_on   DATE         NOT NULL,
    closes_on  DATE         NOT NULL,
    -- The ISO weekdays it runs on, 1 for Monday to 7 for Sunday: '1,2,3,4,5'.
    weekdays   VARCHAR(20)  NOT NULL DEFAULT '',
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_booking_seasons_dates (opens_on, closes_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS booking_season_times (
    id        INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    season_id INT UNSIGNED      NOT NULL,
    starts_at TIME              NOT NULL,
    at_once   SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_booking_season_times (season_id, starts_at),
    CONSTRAINT fk_booking_season_times_season FOREIGN KEY (season_id) REFERENCES booking_seasons (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A CHANGE OVER A SPAN OF DAYS: `closed` (every time those days, some of their
-- times, or one offering's) or `times` (these times in place of the season's,
-- on its weekdays or the season's). `weekdays` empty is every day in the span.
CREATE TABLE IF NOT EXISTS booking_changes (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    kind        VARCHAR(10)  NOT NULL,
    starts_on   DATE         NOT NULL,
    ends_on     DATE         NOT NULL,
    weekdays    VARCHAR(20)  NOT NULL DEFAULT '',
    offering_id INT UNSIGNED NULL DEFAULT NULL,
    amount      INT UNSIGNED NULL DEFAULT NULL,
    reason      VARCHAR(255) NOT NULL DEFAULT '',
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_booking_changes_dates (starts_on, ends_on),
    CONSTRAINT fk_booking_changes_offering FOREIGN KEY (offering_id) REFERENCES posts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS booking_change_times (
    id        INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    change_id INT UNSIGNED      NOT NULL,
    starts_at TIME              NOT NULL,
    at_once   SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_booking_change_times (change_id, starts_at),
    CONSTRAINT fk_booking_change_times_change FOREIGN KEY (change_id) REFERENCES booking_changes (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ONE OFFERING, ONE DAY, ONE START: what a booking is of. `minutes` is the
-- offering's when the row was last kept in step, so a group is out from
-- `starts_at` for that long. `one_off` is a time staff added, not the schedule.
CREATE TABLE IF NOT EXISTS booking_times (
    id          INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    offering_id INT UNSIGNED      NOT NULL,
    day         DATE              NOT NULL,
    starts_at   TIME              NOT NULL,
    minutes     SMALLINT UNSIGNED NOT NULL,
    at_once     SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    status      VARCHAR(10)       NOT NULL DEFAULT 'open',
    note        VARCHAR(255)      NOT NULL DEFAULT '',
    one_off     TINYINT(1)        NOT NULL DEFAULT 0,
    created_at  DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_booking_times (offering_id, day, starts_at),
    KEY idx_booking_times_day (day, starts_at),
    CONSTRAINT fk_booking_times_offering FOREIGN KEY (offering_id) REFERENCES posts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── A BOOKING ───────────────────────────────────────────────────────────────
-- Of one time, for a party of people, by someone with a name, an email and a
-- telephone, with their answers to the offering's questions. Pending while
-- its order is paid, holding its place until `held_until`; requested when it
-- is taken without paying online; then confirmed, cancelled, refunded or a
-- no-show. The terms and the waiver it agreed to are kept by version
-- (`booking_wordings`). `token` is how its own page and its calendar file
-- are found, as an order's key is. `created_by` is the staff member who
-- booked it, empty when the customer did.
CREATE TABLE IF NOT EXISTS bookings (
    id               INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    time_id          INT UNSIGNED      NOT NULL,
    offering_id      INT UNSIGNED      NOT NULL,
    order_id         INT UNSIGNED      NULL DEFAULT NULL,
    order_item_id    INT UNSIGNED      NULL DEFAULT NULL,
    member_id        INT UNSIGNED      NULL DEFAULT NULL,
    party            SMALLINT UNSIGNED NOT NULL,
    name             VARCHAR(120)      NOT NULL DEFAULT '',
    email            VARCHAR(190)      NOT NULL DEFAULT '',
    phone            VARCHAR(40)       NOT NULL DEFAULT '',
    answers          MEDIUMTEXT        NULL,
    status           VARCHAR(12)       NOT NULL DEFAULT 'pending',
    held_until       DATETIME          NULL DEFAULT NULL,
    terms_version    VARCHAR(40)       NOT NULL DEFAULT '',
    terms_agreed_at  DATETIME          NULL DEFAULT NULL,
    waiver_version   VARCHAR(40)       NOT NULL DEFAULT '',
    waiver_agreed_at DATETIME          NULL DEFAULT NULL,
    token            CHAR(32)          NOT NULL,
    reminder_sent_at DATETIME          NULL DEFAULT NULL,
    thanks_sent_at   DATETIME          NULL DEFAULT NULL,
    arrived_at       DATETIME          NULL DEFAULT NULL,
    created_by       VARCHAR(190)      NOT NULL DEFAULT '',
    created_at       DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_bookings_token (token),
    KEY idx_bookings_time (time_id, status),
    KEY idx_bookings_order (order_id),
    KEY idx_bookings_email (email),
    KEY idx_bookings_phone (phone),
    CONSTRAINT fk_bookings_time FOREIGN KEY (time_id) REFERENCES booking_times (id),
    CONSTRAINT fk_bookings_offering FOREIGN KEY (offering_id) REFERENCES posts (id),
    CONSTRAINT fk_bookings_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE SET NULL,
    CONSTRAINT fk_bookings_order_item FOREIGN KEY (order_item_id) REFERENCES order_items (id) ON DELETE SET NULL,
    CONSTRAINT fk_bookings_member FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A BOOKING'S HISTORY AND STAFF'S NOTES ON IT, oldest first: `event` lines
-- the system writes as it changes, `note` lines staff write.
CREATE TABLE IF NOT EXISTS booking_log (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_id INT UNSIGNED NOT NULL,
    kind       VARCHAR(10)  NOT NULL DEFAULT 'event',
    body       TEXT         NOT NULL,
    author     VARCHAR(190) NOT NULL DEFAULT '',
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_booking_log_booking (booking_id, id),
    CONSTRAINT fk_booking_log_booking FOREIGN KEY (booking_id) REFERENCES bookings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- WHAT EACH VERSION OF THE TERMS AND THE WAIVER SAID, so a booking shows the
-- wording it agreed to after the site's has changed. A version is the date
-- the wording last changed and six characters of its hash.
CREATE TABLE IF NOT EXISTS booking_wordings (
    version    VARCHAR(40)  NOT NULL,
    kind       VARCHAR(10)  NOT NULL,
    wording    MEDIUMTEXT   NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (kind, version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
