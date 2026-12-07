-- ============================================================================
-- Migration: extend users.admin_role enum to include 'accounting'
-- File: database/migrations/2026_12_07_extend_admin_role_enum_add_accounting.sql
--
-- New admin sub-role for bookkeeping/finance staff -- can be the recipient
-- of a drawer turnover, and has full-access-style page permissions plus
-- Payment Log (owner/it only until now).
--
-- Idempotent: MODIFY COLUMN with the full enum list is safe to re-run.
-- ============================================================================

ALTER TABLE users
    MODIFY COLUMN admin_role
        ENUM('owner','cashier','marketing','it','hr','accounting') DEFAULT NULL;

-- ============================================================================
-- VERIFICATION
-- ============================================================================
-- SHOW COLUMNS FROM users LIKE 'admin_role';
-- Expected Type: enum('owner','cashier','marketing','it','hr','accounting')
