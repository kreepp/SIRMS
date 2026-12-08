-- ============================================================================
-- ALERT_RESPONDERS.SQL - Multi-Responder SOS Junction Table & Backfill
--
-- Purpose:
-- Creates the `alert_responders` many-to-many junction table so multiple
-- School Authority personnel can join and coordinate on the same emergency
-- SOS alert simultaneously, then backfills existing responder assignments
-- from `emergency_alerts`.
--
-- Usage:
-- Run once in phpMyAdmin (SQL tab) or MySQL Workbench on your SIRMS database.
-- ============================================================================

-- ----------------------------------------------------------------------------
-- 1. Create Many-to-Many Responder Assignment Table
-- ----------------------------------------------------------------------------
CREATE TABLE alert_responders (
    alert_id  INT      NOT NULL,
    user_id   INT      NOT NULL,
    joined_at DATETIME DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (alert_id, user_id),

    CONSTRAINT fk_alert_responders_alert
        FOREIGN KEY (alert_id) REFERENCES emergency_alerts (alert_id),

    CONSTRAINT fk_alert_responders_user
        FOREIGN KEY (user_id) REFERENCES users (user_id)
);

-- ----------------------------------------------------------------------------
-- 2. Backfill Existing Responder Assignments
-- ----------------------------------------------------------------------------
-- Preserves primary responders from alerts answered prior to this migration
INSERT INTO alert_responders (alert_id, user_id, joined_at)
SELECT 
    alert_id,
    responder_id,
    COALESCE(acknowledged_at, created_at)
FROM emergency_alerts
WHERE responder_id IS NOT NULL;