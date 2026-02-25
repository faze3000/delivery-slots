CREATE DATABASE IF NOT EXISTS delivery_slots;
USE delivery_slots;

CREATE TABLE IF NOT EXISTS delivery_slots (
    slot_start DATETIME NOT NULL,
    slot_end DATETIME NOT NULL,
    capacity INT NOT NULL DEFAULT 5,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (slot_start)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS slot_holds (
    id BIGINT NOT NULL AUTO_INCREMENT,
    hold_token CHAR(64) NOT NULL,
    customer_id VARCHAR(64) NOT NULL,
    slot_start DATETIME NOT NULL,
    status ENUM('HELD', 'CHECKED_OUT', 'EXPIRED', 'CANCELLED') NOT NULL DEFAULT 'HELD',
    expires_at DATETIME NOT NULL,
    cancelled_at DATETIME NULL,
    checked_out_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_hold_token (hold_token),
    KEY idx_slot_status_expires (slot_start, status, expires_at),
    KEY idx_customer_status (customer_id, status),
    CONSTRAINT fk_slot_holds_slot_start
      FOREIGN KEY (slot_start) REFERENCES delivery_slots(slot_start)
      ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS slot_bookings (
    id BIGINT NOT NULL AUTO_INCREMENT,
    hold_id BIGINT NOT NULL,
    slot_start DATETIME NOT NULL,
    order_reference VARCHAR(128) NOT NULL,
    payment_status ENUM('PENDING', 'PAID', 'FAILED') NOT NULL DEFAULT 'PENDING',
    checkout_payload JSON NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_booking_hold_id (hold_id),
    UNIQUE KEY uq_order_reference (order_reference),
    KEY idx_slot_start (slot_start),
    CONSTRAINT fk_bookings_hold_id
      FOREIGN KEY (hold_id) REFERENCES slot_holds(id)
      ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_bookings_slot_start
      FOREIGN KEY (slot_start) REFERENCES delivery_slots(slot_start)
      ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;
