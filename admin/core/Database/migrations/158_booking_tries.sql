-- Migration 158: the Book form's tries, by address (`Bookings\Booking::tryFrom()`).
--
-- FIVE TRIES PER ADDRESS IN TEN MINUTES. A try is the Book form sent, taken
-- or refused, so a script trying times and party sizes is held to the same
-- pace as a person. The address is `Security\ClientIp::key()`'s (a whole IPv6
-- /64 is one), kept a day and then deleted.

CREATE TABLE IF NOT EXISTS booking_tries (
    id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
    address  VARCHAR(64)  NOT NULL,
    tried_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_booking_tries (address, tried_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
