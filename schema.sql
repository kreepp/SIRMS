-- ============================================================================
-- SCHEMA.SQL - Complete Initial Database Schema & Reference Seed Data for SIRMS
--
-- Purpose:
-- Creates the complete relational database structure for the School Incident
-- Reporting Management System (SIRMS), including role-based user accounts,
-- incident reporting with geolocation pins, status transition history, system
-- audit logs, real-time emergency SOS alerts with live GPS telemetry, and
-- multi-responder assignments, followed by required lookup seed data.
--
-- Usage:
-- Create an empty database (utf8mb4_unicode_ci) in phpMyAdmin or MySQL
-- Workbench, select it, and import/run this file once.
-- ============================================================================

-- ----------------------------------------------------------------------------
-- 1. Core Roles, Users & Incident Categories
-- ----------------------------------------------------------------------------
CREATE TABLE roles (
    role_id   INT AUTO_INCREMENT PRIMARY KEY,
    role_name VARCHAR(50) NOT NULL UNIQUE
);

CREATE TABLE users (
    user_id       INT AUTO_INCREMENT PRIMARY KEY,
    role_id       INT          NOT NULL,
    full_name     VARCHAR(100) NOT NULL,
    email         VARCHAR(100) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    created_at    DATETIME     DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_users_role
        FOREIGN KEY (role_id) REFERENCES roles (role_id)
);

CREATE TABLE categories (
    category_id   INT AUTO_INCREMENT PRIMARY KEY,
    category_name VARCHAR(100) NOT NULL UNIQUE,
    description   TEXT         NULL
);

-- ----------------------------------------------------------------------------
-- 2. Incident Reports, Status History & System Audit Logs
-- ----------------------------------------------------------------------------
CREATE TABLE incident_reports (
    report_id         INT AUTO_INCREMENT PRIMARY KEY,
    reporter_id       INT           NOT NULL,
    category_id       INT           NOT NULL,
    assigned_to       INT           NULL,
    incident_datetime DATETIME      NOT NULL,
    location          VARCHAR(255)  NOT NULL,
    latitude          DECIMAL(10,7) NULL,
    longitude         DECIMAL(10,7) NULL,
    description       TEXT          NOT NULL,
    status            VARCHAR(50)   NOT NULL DEFAULT 'Submitted',
    created_at        DATETIME      DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_incident_reports_reporter
        FOREIGN KEY (reporter_id) REFERENCES users (user_id),

    CONSTRAINT fk_incident_reports_category
        FOREIGN KEY (category_id) REFERENCES categories (category_id),

    CONSTRAINT fk_incident_reports_assignee
        FOREIGN KEY (assigned_to) REFERENCES users (user_id)
);

CREATE TABLE status_history (
    history_id      INT AUTO_INCREMENT PRIMARY KEY,
    report_id       INT         NOT NULL,
    changed_by      INT         NOT NULL,
    previous_status VARCHAR(50) NULL,
    new_status      VARCHAR(50) NOT NULL,
    remarks         TEXT        NULL,
    changed_at      DATETIME    DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_status_history_report
        FOREIGN KEY (report_id) REFERENCES incident_reports (report_id),

    CONSTRAINT fk_status_history_user
        FOREIGN KEY (changed_by) REFERENCES users (user_id)
);

CREATE TABLE activity_logs (
    log_id    INT AUTO_INCREMENT PRIMARY KEY,
    user_id   INT          NOT NULL,
    report_id INT          NULL,
    action    VARCHAR(255) NOT NULL,
    timestamp DATETIME     DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_activity_logs_user
        FOREIGN KEY (user_id) REFERENCES users (user_id),

    CONSTRAINT fk_activity_logs_report
        FOREIGN KEY (report_id) REFERENCES incident_reports (report_id)
);

-- ----------------------------------------------------------------------------
-- 3. Emergency SOS Alerts, Live GPS Telemetry & Multi-Responder Assignments
-- ----------------------------------------------------------------------------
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
    live_lat        DECIMAL(10,7) NULL,
    live_lng        DECIMAL(10,7) NULL,
    live_accuracy   INT           NULL,
    live_at         DATETIME      NULL,

    CONSTRAINT fk_emergency_alerts_user
        FOREIGN KEY (user_id) REFERENCES users (user_id),

    CONSTRAINT fk_emergency_alerts_responder
        FOREIGN KEY (responder_id) REFERENCES users (user_id)
);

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
-- 4. Initial Reference Seed Data (Roles & Incident Categories)
-- ----------------------------------------------------------------------------
INSERT INTO roles (role_name) VALUES
    ('Student'),
    ('Faculty'),
    ('Resident'),
    ('School Authority'),
    ('System Administrator');

INSERT INTO categories (category_name, description) VALUES
    ('Property Damage',    'Damaged or vandalized school property'),
    ('Student Misconduct', 'Rule violations by students'),
    ('Safety Hazard',      'Unsafe conditions or accidents'),
    ('Theft',              'Lost or stolen items'),
    ('Harassment',         'Bullying or harassment'),
    ('Other',              'Anything else');