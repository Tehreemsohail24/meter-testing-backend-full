-- =============================================================================
-- FILE: seed.sql
-- PURPOSE: Test/demo data for the MNT (Meter Testing) API. Run this AFTER
-- schema.sql has created the tables.
--
-- Safe to run multiple times (uses ON DUPLICATE KEY UPDATE) and safe to skip
-- entirely in production — none of this is required for the app to work,
-- it just gives you something to log in with and test against immediately.
--
-- Login credentials for testing:
--   username: g.mustafa   password: Test@1234    (role: MT)
--   username: admin       password: Admin@1234   (role: ADMIN)
--
-- Try reference number REF-2025-00142 in the app's Auto-Fetch field after
-- logging in — it resolves to "Haji Textile Mills (Pvt) Ltd."
-- =============================================================================

SET NAMES utf8mb4;

-- -----------------------------------------------------------------------------
-- Users
-- -----------------------------------------------------------------------------
INSERT INTO users
    (employee_id, full_name, username, password_hash, role_code, scope_code, scope_name, contact_masked, is_first_login, is_active)
VALUES
    ('EMP-1042', 'Ghulam Mustafa', 'g.mustafa',
     '$2b$10$RFxxx.rnAUpYJpfg58ETn.ELJ6wHyZaUleAv3D7T59PS8v/O57nPy',
     'MT', 'SUB_DIVISION', 'Multan North Sub-Division', '03**-***-7892', 0, 1),
    ('EMP-9999', 'System Administrator', 'admin',
     '$2b$10$ZcrNdD2xoleq52he.B1zfO5N1AaOp.B1U3iq6TRKPBMuTyUkUAo.S',
     'ADMIN', 'NATIONAL', 'National (All Regions)', '03**-***-0001', 0, 1)
ON DUPLICATE KEY UPDATE username = username;

-- -----------------------------------------------------------------------------
-- Meters (master/reference data — consumer + meter records)
-- -----------------------------------------------------------------------------
INSERT INTO meters
    (meter_number, reference_no, consumer_name, consumer_account, address, tariff_category, sanctioned_load, sub_division, status)
VALUES
    ('MTR-LHR-2024-00987', 'REF-2025-00142', 'Haji Textile Mills (Pvt) Ltd.', 'LHR-04-2200-1429', 'Plot 14-B, SITE Area, Lahore', 'Industrial B-2', '250 kW', 'Lahore SITE Sub-Division', 'PENDING'),
    ('MTR-MUL-2023-03341', 'REF-2025-00891', 'Punjab Agricultural Tube Well Scheme', 'MUL-07-1100-0042', 'Chak 42/ML, Multan District', 'Agricultural A-2', '50 kW', 'Multan North Sub-Division', 'PENDING'),
    ('MTR-FSD-2022-07715', 'REF-2025-01203', 'Faisalabad Municipal Corporation', 'FSD-01-3300-0080', 'Civil Lines, Faisalabad', 'Commercial C-1', '100 kW', 'Faisalabad Sub-Division', 'PASSED'),
    ('MTR-BWP-2024-01122', 'REF-2025-00057', 'Ibrahim Flour Mills', 'BWP-09-4400-0320', 'GT Road, Bahawalpur', 'Industrial B-3 (TOU)', '500 kW', 'Bahawalpur East Sub-Division', 'PENDING')
ON DUPLICATE KEY UPDATE meter_number = meter_number;

-- -----------------------------------------------------------------------------
-- Form options (inspection form dropdown labels, served by GET /api/config.php)
-- -----------------------------------------------------------------------------
INSERT INTO form_options (dropdown_type, code, label, description, sort_order)
VALUES
    ('SEAL_CONDITION', 'INTACT',    'Intact',    'All seals are present and undamaged.', 1),
    ('SEAL_CONDITION', 'BROKEN',    'Broken',    'One or more seals are physically broken.', 2),
    ('SEAL_CONDITION', 'TAMPERED',  'Tampered',  'Evidence of tampering or unauthorized access.', 3),
    ('SEAL_CONDITION', 'MISSING',   'Missing',   'Seals are absent entirely.', 4),
    ('CTPT_BOX_STATUS', 'SECURED',    'Secured',    'Box is properly locked and undamaged.', 1),
    ('CTPT_BOX_STATUS', 'ACCESSIBLE', 'Accessible', 'Box is unlocked but otherwise intact.', 2),
    ('CTPT_BOX_STATUS', 'TAMPERED',   'Tampered',   'Box shows signs of forced or unauthorized access.', 3),
    ('CTPT_BOX_STATUS', 'DAMAGED',    'Damaged',    'Box is physically damaged or broken.', 4)
ON DUPLICATE KEY UPDATE label = VALUES(label);
