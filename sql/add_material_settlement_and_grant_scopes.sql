-- Global app (app.nivasity.com) + per-material settlement + scoped grant access.
-- Idempotent (MariaDB). Run once on the shared niverpay database.
-- Plan: docs/GLOBAL_APP_AND_MATERIAL_SETTLEMENT_PLAN.md

-- 1. Secondary settlement accounts. type = 'school' stays the school's MAIN account
--    (at most one active per school); type = 'material' rows are secondary accounts a
--    school can attach to individual materials. No gateway subaccount is used: payouts
--    are bank transfers to acct_number/bank, so subaccount_code stays '' for new rows.
ALTER TABLE `settlement_accounts`
  ADD COLUMN IF NOT EXISTS `label` varchar(120) DEFAULT NULL AFTER `type`;

-- 2. A material may point at a secondary account. NULL = the school's main account.
ALTER TABLE `manuals`
  ADD COLUMN IF NOT EXISTS `settlement_account_id` int(11) DEFAULT NULL AFTER `school_id`;
ALTER TABLE `manuals`
  ADD INDEX IF NOT EXISTS `idx_manuals_settlement_account` (`settlement_account_id`);

-- 3. The ledger remembers which account a payment settles to (NULL = school main).
--    One checkout can only hold materials of a single destination (enforced in cart/init),
--    so one ledger row still equals one payment.
ALTER TABLE `school_payable_ledger`
  ADD COLUMN IF NOT EXISTS `settlement_account_id` int(11) DEFAULT NULL AFTER `school_id`;
ALTER TABLE `school_payable_ledger`
  ADD INDEX IF NOT EXISTS `idx_spl_school_account` (`school_id`, `settlement_account_id`, `status`);

-- 4. Batches are staged per (school, account). NULL = school main.
ALTER TABLE `settlement_batches`
  ADD COLUMN IF NOT EXISTS `settlement_account_id` int(11) DEFAULT NULL AFTER `school_id`;

-- 5. Scoped grant access. One row = "this admin may grant materials within this scope".
--    NULL in a column means "all" at that level. Narrowest column that is set wins:
--    school_id (required) > faculty_id > dept_id > manual_id.
--    The permission itself (grants.read / grants.write) still comes from the admin's role;
--    these rows only decide WHICH materials the permission applies to.
CREATE TABLE IF NOT EXISTS `admin_grant_scopes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `admin_id` int(11) NOT NULL,
  `school_id` int(11) NOT NULL,
  `faculty_id` int(11) DEFAULT NULL,
  `dept_id` int(11) DEFAULT NULL,
  `manual_id` int(11) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_ags_admin` (`admin_id`),
  KEY `idx_ags_school` (`school_id`, `faculty_id`, `dept_id`, `manual_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Admins with no rows keep the legacy behaviour (role 6: admins.school + admins.faculty),
-- so no backfill is needed; rows only exist once someone sets a scope explicitly.

-- 7. Per-school wallet fee bands. NULL school_id = the general bands every school uses.
--    A school with at least one ACTIVE band of its own uses only its own bands (they
--    replace the general set); a school with none falls back to the general bands.
ALTER TABLE `wallet_fee_thresholds`
  ADD COLUMN IF NOT EXISTS `school_id` int(11) DEFAULT NULL AFTER `id`;
ALTER TABLE `wallet_fee_thresholds`
  ADD INDEX IF NOT EXISTS `idx_wallet_fee_thresholds_school` (`school_id`, `status`);
