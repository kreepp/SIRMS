-- ============================================================================
-- INCIDENT_REPORTS_COORDINATES.SQL - Add Geolocation Columns to Incident Reports
--
-- Purpose:
-- Extends the `incident_reports` table with nullable `latitude` and `longitude`
-- columns (`DECIMAL(10,7)`) so reporters can attach optional map pins to
-- submitted incidents for hotspot clustering and responder navigation.
--
-- Usage:
-- Run once in phpMyAdmin (SQL tab) or MySQL Workbench on your SIRMS database.
-- ============================================================================

ALTER TABLE incident_reports
    ADD COLUMN latitude  DECIMAL(10,7) NULL AFTER location,
    ADD COLUMN longitude DECIMAL(10,7) NULL AFTER latitude;