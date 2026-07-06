-- =============================================================================
-- FILE: schema.sql
-- PURPOSE: MySQL schema (tables only, no data) for the MNT (Meter Testing)
-- REST API. Run this once against your Railway MySQL database (via the
-- Railway "Query" tab, `mysql` CLI, or a GUI client such as TablePlus /
-- DBeaver), then run seed.sql if you want test data to work with.
--
-- If you already ran a previous version of this file, see the "MIGRATION
-- NOTES" section near the bottom for ALTER statements instead of re-running
-- the whole thing.
-- =============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- -----------------------------------------------------------------------------
-- Table: users
-- Stores field-worker / officer accounts. Fields mirror the JSON contract
-- expected by the Flutter app's UserModel.fromJson().
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
    id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id       VARCHAR(32)  NOT NULL UNIQUE,
    full_name         VARCHAR(150) NOT NULL,
    username          VARCHAR(100) NOT NULL UNIQUE,
    password_hash     VARCHAR(255) NOT NULL,
    role_code         ENUM('MT', 'SDO', 'XEN', 'SE', 'ADMIN') NOT NULL DEFAULT 'MT',
    scope_code        ENUM('SUB_DIVISION', 'DIVISION', 'CIRCLE', 'REGION', 'NATIONAL') NOT NULL DEFAULT 'SUB_DIVISION',
    scope_name        VARCHAR(150) NOT NULL,
    contact_masked    VARCHAR(20)  NULL,
    is_first_login    TINYINT(1)   NOT NULL DEFAULT 0,
    is_active         TINYINT(1)   NOT NULL DEFAULT 1,
    last_login_at     DATETIME     NULL,
    created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Table: user_sessions
-- Bearer-token sessions. Only the SHA-256 hash of the token is stored, never
-- the raw token, so a database leak cannot be used to hijack live sessions.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS user_sessions (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,
    token_hash  CHAR(64)     NOT NULL UNIQUE,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at  DATETIME     NOT NULL,
    CONSTRAINT fk_sessions_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,
    INDEX idx_sessions_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Table: meters
-- Master/reference data — one row per physical meter + the consumer it
-- belongs to. This is what api/inspection.php looks up via `reference_no`
-- for the Flutter app's "Auto-Fetch Data" feature, and mirrors the
-- ConsumerFetchResult model in inspection_config.dart field-for-field.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS meters (
    id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    meter_number      VARCHAR(50)  NOT NULL UNIQUE,   -- ConsumerFetchResult.meterId
    reference_no      VARCHAR(50)  NOT NULL UNIQUE,   -- the field-worker's lookup key
    consumer_name     VARCHAR(150) NOT NULL,          -- ConsumerFetchResult.consumerName
    consumer_account  VARCHAR(50)  NOT NULL,          -- ConsumerFetchResult.consumerAccount (billing account no.)
    address           VARCHAR(255) NOT NULL,          -- ConsumerFetchResult.consumerAddress
    tariff_category   VARCHAR(100) NOT NULL,          -- ConsumerFetchResult.tariffCategory
    sanctioned_load   VARCHAR(50)  NOT NULL,          -- ConsumerFetchResult.sanctionedLoad (e.g. "250 kW")
    sub_division      VARCHAR(150) NOT NULL,
    status            ENUM('PENDING', 'PASSED', 'FAILED', 'FLAGGED') NOT NULL DEFAULT 'PENDING',
    last_inspected_at DATETIME     NULL,
    created_by        INT UNSIGNED NULL,
    created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_meters_created_by
        FOREIGN KEY (created_by) REFERENCES users(id)
        ON DELETE SET NULL,
    INDEX idx_meters_status (status),
    INDEX idx_meters_sub_division (sub_division),
    INDEX idx_meters_consumer_account (consumer_account)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Table: inspections
-- One row per submitted field inspection. Mirrors
-- InspectionSubmissionPayload.toJson() field-for-field. A meter can have
-- many inspections over its lifetime, so this is intentionally a separate
-- table from `meters` rather than columns bolted onto it.
--
-- Includes a lightweight approval workflow (status/reviewed_by/reviewed_at/
-- review_notes) so supervisory roles (SDO/XEN/SE) have somewhere to record
-- sign-off on inspections submitted by MT (field worker) accounts.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS inspections (
    id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    -- Link back to the meter master record (resolved server-side from
    -- reference_no/meter_number at submission time). Denormalized snapshot
    -- columns are kept alongside so a historical inspection record stays
    -- readable even if the meter row is later edited or removed.
    meter_id              INT UNSIGNED NULL,
    reference_number      VARCHAR(50)  NOT NULL,
    meter_number          VARCHAR(50)  NOT NULL,
    consumer_account      VARCHAR(50)  NOT NULL,

    inspection_datetime   DATETIME     NOT NULL,

    -- Readings
    kwh                   DECIMAL(12,2) NOT NULL,
    kvarh                 DECIMAL(12,2) NOT NULL,
    mdi                   DECIMAL(12,2) NOT NULL,
    load_details          TEXT          NULL,

    -- TOU readings (nullable — only required for TOU-tariff consumers)
    tou_peak              DECIMAL(12,2) NULL,
    tou_off_peak          DECIMAL(12,2) NULL,
    tou_day               DECIMAL(12,2) NULL,
    tou_night             DECIMAL(12,2) NULL,

    -- Infrastructure status
    seal_condition_code   ENUM('INTACT', 'BROKEN', 'TAMPERED', 'MISSING') NOT NULL,
    ctpt_box_status_code  ENUM('SECURED', 'ACCESSIBLE', 'TAMPERED', 'DAMAGED') NOT NULL,

    -- Review / approval workflow
    status                ENUM('SUBMITTED', 'UNDER_REVIEW', 'APPROVED', 'REJECTED') NOT NULL DEFAULT 'SUBMITTED',
    reviewed_by           INT UNSIGNED NULL,
    reviewed_at           DATETIME     NULL,
    review_notes          TEXT         NULL,

    submitted_by          INT UNSIGNED NOT NULL,
    created_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT fk_inspections_meter
        FOREIGN KEY (meter_id) REFERENCES meters(id)
        ON DELETE SET NULL,
    CONSTRAINT fk_inspections_submitted_by
        FOREIGN KEY (submitted_by) REFERENCES users(id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_inspections_reviewed_by
        FOREIGN KEY (reviewed_by) REFERENCES users(id)
        ON DELETE SET NULL,

    INDEX idx_inspections_reference (reference_number),
    INDEX idx_inspections_meter (meter_id),
    INDEX idx_inspections_status (status),
    INDEX idx_inspections_submitted_by (submitted_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Table: form_options
-- Admin-configurable dropdown options for the inspection form, matching
-- inspection_config.dart's FormOptionsConfig.fromJson() contract exactly.
-- Lets an admin add/rename/reorder/retire options without a Flutter
-- redeploy — served via GET /api/config.php.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS form_options (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    dropdown_type  ENUM('SEAL_CONDITION', 'CTPT_BOX_STATUS') NOT NULL,
    code           VARCHAR(30)  NOT NULL,
    label          VARCHAR(100) NOT NULL,
    description    VARCHAR(255) NULL,
    sort_order     INT UNSIGNED NOT NULL DEFAULT 0,
    is_active      TINYINT(1)   NOT NULL DEFAULT 1,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_form_options_type_code (dropdown_type, code),
    INDEX idx_form_options_type_active (dropdown_type, is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- -----------------------------------------------------------------------------
-- This file only creates tables — no data. Run seed.sql afterwards if you
-- want test accounts and sample meters/dropdown options to work with
-- immediately.
-- -----------------------------------------------------------------------------

-- =============================================================================
-- MIGRATION NOTES (if you already ran a previous version of this schema and
-- have data you don't want to lose, run these ALTERs instead of the CREATE
-- TABLE above for `meters`):
--
--   ALTER TABLE meters
--     ADD COLUMN consumer_account VARCHAR(50)  NOT NULL AFTER consumer_name,
--     ADD COLUMN tariff_category  VARCHAR(100) NOT NULL AFTER address,
--     ADD COLUMN sanctioned_load  VARCHAR(50)  NOT NULL AFTER tariff_category,
--     ADD UNIQUE KEY reference_no (reference_no);
--
-- Then create `inspections` and `form_options` using the CREATE TABLE
-- statements above (they use IF NOT EXISTS, so they're safe to run alongside
-- existing tables).
-- =============================================================================
