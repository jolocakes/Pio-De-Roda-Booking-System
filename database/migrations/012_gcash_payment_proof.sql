-- 012: GCash proof-of-payment submissions.
-- proof_image is present in database/schema.sql but was never added by a
-- migration; the runner skips the duplicate-column error on fresh installs.

ALTER TABLE `payments` ADD COLUMN `proof_image` VARCHAR(255) NULL AFTER `payment_channel`;

ALTER TABLE `payments`
  MODIFY COLUMN `status` ENUM('Pending','Verified','Rejected','For Review') NULL DEFAULT 'Pending';

ALTER TABLE `payments` ADD KEY `idx_payments_provider_status` (`provider`, `status`);
