ALTER TABLE appointments
  ADD COLUMN IF NOT EXISTS staff_reminder_status ENUM('pending','sent','failed','skipped') NOT NULL DEFAULT 'pending' AFTER sms_reminder_error,
  ADD COLUMN IF NOT EXISTS staff_reminder_sent_at DATETIME NULL AFTER staff_reminder_status,
  ADD COLUMN IF NOT EXISTS staff_reminder_error VARCHAR(255) NULL AFTER staff_reminder_sent_at;
