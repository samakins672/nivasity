-- Held payout accounts and approved withdrawals.
-- Per payout account (a school's main account or any secondary account):
--   payout_mode = 'auto'  -> the nightly run pays it out (as before)
--   payout_mode = 'held'  -> the money stays on CC; the school withdraws it, and the
--                            transfer goes out only after the required approvals.
-- Safe to run more than once (MariaDB 10.x).

ALTER TABLE `settlement_accounts`
  ADD COLUMN IF NOT EXISTS `payout_mode` varchar(10) NOT NULL DEFAULT 'auto' AFTER `notify_emails`,
  ADD COLUMN IF NOT EXISTS `withdrawal_approvals_required` tinyint(3) NOT NULL DEFAULT 1 AFTER `payout_mode`;

CREATE TABLE IF NOT EXISTS `withdrawal_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `school_id` int(11) NOT NULL,
  `settlement_account_id` int(11) NOT NULL COMMENT 'settlement_accounts.id (main or secondary)',
  `batch_id` int(11) DEFAULT NULL COMMENT 'settlement_batches.id; staging it locks the money',
  `amount` int(11) NOT NULL,
  `note` varchar(255) DEFAULT NULL,
  `bank` varchar(50) NOT NULL DEFAULT '' COMMENT 'Paystack bank code the money is sent to',
  `acct_number` varchar(15) NOT NULL DEFAULT '',
  `acct_name` text DEFAULT NULL COMMENT 'holder name confirmed by the bank',
  `status` enum('pending_approval','approved','processing','completed','rejected','cancelled','failed') NOT NULL DEFAULT 'pending_approval',
  `approvals_required` tinyint(3) NOT NULL DEFAULT 1,
  `requested_by` int(11) NOT NULL COMMENT 'admins.id',
  `decision_note` varchar(255) DEFAULT NULL,
  `last_error` text DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_wr_school` (`school_id`, `status`),
  KEY `idx_wr_account` (`settlement_account_id`, `status`),
  KEY `idx_wr_batch` (`batch_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- If withdrawal_requests already existed without the destination columns:
ALTER TABLE `withdrawal_requests`
  ADD COLUMN IF NOT EXISTS `bank` varchar(50) NOT NULL DEFAULT '' AFTER `note`,
  ADD COLUMN IF NOT EXISTS `acct_number` varchar(15) NOT NULL DEFAULT '' AFTER `bank`,
  ADD COLUMN IF NOT EXISTS `acct_name` text DEFAULT NULL AFTER `acct_number`;

CREATE TABLE IF NOT EXISTS `withdrawal_approvals` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `request_id` int(11) NOT NULL,
  `admin_id` int(11) NOT NULL,
  `decision` enum('approve','reject') NOT NULL,
  `note` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_wa_request_admin` (`request_id`, `admin_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Who may withdraw from a held account: only the admins listed here. can_approve marks
-- the ones whose approval counts; a request needs every approver except the requester.
CREATE TABLE IF NOT EXISTS `withdrawal_account_admins` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `settlement_account_id` int(11) NOT NULL,
  `admin_id` int(11) NOT NULL,
  `can_approve` tinyint(1) NOT NULL DEFAULT 0,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_waa_account_admin` (`settlement_account_id`, `admin_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Permissions. The school (role 5) requests and approves; staff only watch.
INSERT IGNORE INTO `permissions` (`perm_key`, `label`, `group_name`, `description`, `is_dangerous`, `sort_order`) VALUES
  ('withdrawals.read',    'View withdrawals',    'Finance', 'See held balances and withdrawal requests.', 0, 150),
  ('withdrawals.request', 'Request withdrawals', 'Finance', 'Ask to withdraw money held on a payout account.', 1, 160),
  ('withdrawals.approve', 'Approve withdrawals', 'Finance', 'Approve or reject withdrawal requests (moves money).', 1, 170);

INSERT IGNORE INTO `role_permissions` (`role_id`, `perm_key`) VALUES
  (5, 'withdrawals.read'), (5, 'withdrawals.request'), (5, 'withdrawals.approve'),
  (1, 'withdrawals.read'), (2, 'withdrawals.read'), (4, 'withdrawals.read');
