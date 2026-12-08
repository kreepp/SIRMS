-- ============================================================================
-- EMERGENCY_ALERTS.SQL - Emergency SOS Alerts Table Definition
--
-- Purpose:
-- Stores real-time emergency SOS alerts triggered by general campus users,
-- along with initial GPS coordinates, alert lifecycle status ('Active',
-- 'Responding', 'Resolved', 'Cancelled'), primary responder assignment, and
-- response timestamps.
--
-- Usage:
-- Run once in phpMyAdmin (SQL tab) or MySQL Workbench on your SIRMS database.
-- ============================================================================

CREATE TABLE emergency_alerts (
    alert_id        INT AUTO_INCREMENT PRIMARY KEY,
    user_id         INT           NOT NULL,
    type            VARCHAR(50)   NOT NULL,
    note            VARCHAR(300)  NULL,
    latitude        DECIMAL(10,7) NOT NULL,
    longitude       DECIMAL(10,7) NOT NULL,
    status          VARCHAR(20)   NOT NULL DEFAULT 'Active',
    responder_id    INT           NULL,
    created_at      DATETIME      DEFAULT CURRENT_TIMESTAMP,
    acknowledged_at DATETIME      NULL,
    resolved_at     DATETIME      NULL,

    CONSTRAINT fk_emergency_alerts_user
        FOREIGN KEY (user_id) REFERENCES users (user_id),

    CONSTRAINT fk_emergency_alerts_responder
        FOREIGN KEY (responder_id) REFERENCES users (user_id)
);