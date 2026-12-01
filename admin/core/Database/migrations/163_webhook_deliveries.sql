-- Migration 163: each webhook delivery and its tries (`Commerce\Webhooks`).
--
-- A DELIVERY THAT FAILS IS SENT AGAIN, on a timetable that backs off
-- (`Webhooks::RETRY_AFTER`), by visits and by admin/bin/run-due.php as the
-- site's other due work is, until the address answers 2xx or the last try
-- fails. Each is one event about one order to one address: the body as first
-- sent, every try's moment and result (`tries`, JSON), and when it is tried
-- next, which is none once it is delivered or the tries are spent. Settings
-- → API lists them. An address removed takes its deliveries; an order deleted
-- leaves them, naming no order. Kept thirty days once settled.

CREATE TABLE IF NOT EXISTS webhook_deliveries (
    id            INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    webhook_id    INT UNSIGNED     NOT NULL,
    event         VARCHAR(40)      NOT NULL,
    order_id      INT UNSIGNED     NULL DEFAULT NULL,
    body          MEDIUMTEXT       NOT NULL,
    tries         TEXT             NULL,
    attempts      TINYINT UNSIGNED NOT NULL DEFAULT 0,
    last_status   VARCHAR(160)     NULL DEFAULT NULL,
    last_at       DATETIME         NULL DEFAULT NULL,
    next_at       DATETIME         NULL DEFAULT NULL,
    delivered_at  DATETIME         NULL DEFAULT NULL,
    created_at    DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_webhook_deliveries_due (next_at),
    KEY idx_webhook_deliveries_hook (webhook_id, id),
    CONSTRAINT fk_webhook_deliveries_hook FOREIGN KEY (webhook_id) REFERENCES webhooks (id) ON DELETE CASCADE,
    CONSTRAINT fk_webhook_deliveries_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
