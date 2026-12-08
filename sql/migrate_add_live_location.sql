-- ============================================================================
-- EMERGENCY_ALERTS_LIVE_TRACKING.SQL - Add Real-Time GPS Telemetry Columns
--
-- Purpose:
-- Extends the `emergency_alerts` table with nullable live-tracking columns so
-- a sender's device can stream continuous GPS updates (`live_lat`, `live_lng`,
-- `live_accuracy`, `live_at`) while an SOS alert remains 'Active' or
-- 'Responding'. These values are served by `alerts_feed.php` (within a 600s
-- freshness window) and cleared automatically upon alert resolution.
--
-- Usage:
-- Run once in phpMyAdmin (SQL tab) or MySQL Workbench on your SIRMS database.
-- ============================================================================

ALTER TABLE emergency_alerts
    ADD COLUMN live_lat      DECIMAL(10,7) NULL,
    ADD COLUMN live_lng      DECIMAL(10,7) NULL,
    ADD COLUMN live_accuracy INT           NULL,
    ADD COLUMN live_at       DATETIME      NULL;