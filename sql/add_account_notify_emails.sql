-- Settlement report emails per payout account (a school's main account and each secondary account).
-- Comma-separated addresses. NULL / empty = this account's report goes only to the global finance list.
-- Safe to run more than once (MariaDB 10.x).

ALTER TABLE `settlement_accounts`
  ADD COLUMN IF NOT EXISTS `notify_emails` text DEFAULT NULL AFTER `label`;
