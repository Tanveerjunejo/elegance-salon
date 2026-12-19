USE elegance_salon;

CREATE TABLE IF NOT EXISTS settings (
  setting_key VARCHAR(64) PRIMARY KEY,
  setting_value VARCHAR(255) NOT NULL DEFAULT '',
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
  ('tax_rate', '13.00'),
  ('tax_label', 'Sales Tax (GST)'),
  ('salon_name', 'Elegance Salon'),
  ('salon_address', 'Shop 12, DHA, Karachi'),
  ('salon_phone', '+92 3058418880');

ALTER TABLE appointments
  ADD COLUMN IF NOT EXISTS duration_min INT NOT NULL DEFAULT 60 AFTER appt_time,
  ADD COLUMN IF NOT EXISTS end_time TIME NULL AFTER duration_min,
  ADD COLUMN IF NOT EXISTS tax_pct DECIMAL(5,2) NOT NULL DEFAULT 0.00 AFTER discount,
  ADD COLUMN IF NOT EXISTS tax_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER tax_pct,
  ADD COLUMN IF NOT EXISTS payment_status ENUM('unpaid','partial','paid') NOT NULL DEFAULT 'unpaid' AFTER status,
  ADD COLUMN IF NOT EXISTS reminder_sent_at DATETIME NULL AFTER notes,
  ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at;

UPDATE appointments a
JOIN services s ON s.id = a.service_id
SET
  a.duration_min = s.duration_min,
  a.end_time = ADDTIME(a.appt_time, SEC_TO_TIME(s.duration_min * 60))
WHERE a.end_time IS NULL;

ALTER TABLE payments
  MODIFY COLUMN method ENUM('cash','card','online_transfer') NOT NULL DEFAULT 'cash',
  ADD COLUMN IF NOT EXISTS status ENUM('pending','completed','failed','refunded') NOT NULL DEFAULT 'completed' AFTER method,
  ADD COLUMN IF NOT EXISTS transaction_ref VARCHAR(100) NULL AFTER status,
  ADD COLUMN IF NOT EXISTS bank_name VARCHAR(100) NULL AFTER transaction_ref,
  ADD COLUMN IF NOT EXISTS notes VARCHAR(255) NULL AFTER bank_name;

UPDATE appointments a
LEFT JOIN (
  SELECT appointment_id, COALESCE(SUM(amount), 0) AS total_paid
  FROM payments
  WHERE status = 'completed'
  GROUP BY appointment_id
) p ON p.appointment_id = a.id
SET a.payment_status = CASE
  WHEN COALESCE(p.total_paid, 0) >= GREATEST(0, (a.price - a.discount) + a.tax_amount) - 0.01
       AND GREATEST(0, (a.price - a.discount) + a.tax_amount) > 0 THEN 'paid'
  WHEN COALESCE(p.total_paid, 0) > 0 THEN 'partial'
  ELSE 'unpaid'
END;

CREATE TABLE IF NOT EXISTS google_tokens (
  user_id INT PRIMARY KEY,
  google_email VARCHAR(150) NULL,
  access_token TEXT NOT NULL,
  refresh_token TEXT NULL,
  token_expires_at DATETIME NOT NULL,
  calendar_id VARCHAR(255) NOT NULL DEFAULT 'primary',
  sync_enabled TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS google_calendar_events (
  id INT AUTO_INCREMENT PRIMARY KEY,
  appointment_id INT NOT NULL,
  user_id INT NOT NULL,
  google_event_id VARCHAR(255) NOT NULL,
  sync_status ENUM('synced','cancelled','error') NOT NULL DEFAULT 'synced',
  last_error VARCHAR(255) NULL,
  last_synced_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_appt_user (appointment_id, user_id),
  INDEX idx_gcal_user (user_id),
  FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sms_logs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  appointment_id INT NULL,
  user_id INT NULL,
  recipient_phone VARCHAR(30) NOT NULL,
  event_type VARCHAR(40) NOT NULL,
  message TEXT NOT NULL,
  provider VARCHAR(40) NOT NULL,
  provider_message_id VARCHAR(120) NULL,
  status ENUM('queued','sent','delivered','failed','not_configured') NOT NULL DEFAULT 'queued',
  http_code INT NULL,
  provider_response TEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_sms_appt (appointment_id),
  INDEX idx_sms_status_created (status, created_at),
  FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE SET NULL,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_appt_staff_date_status ON appointments (staff_id, appt_date, status);
CREATE INDEX IF NOT EXISTS idx_appt_date_status ON appointments (appt_date, status);
CREATE INDEX IF NOT EXISTS idx_appt_status_date ON appointments (status, appt_date);
CREATE INDEX IF NOT EXISTS idx_appt_cust_date ON appointments (customer_id, appt_date);
CREATE INDEX IF NOT EXISTS idx_pay_paid_at ON payments (paid_at);
CREATE INDEX IF NOT EXISTS idx_pay_status ON payments (status);
CREATE INDEX IF NOT EXISTS idx_pay_method ON payments (method);
CREATE INDEX IF NOT EXISTS idx_users_role_name ON users (role, full_name);
CREATE INDEX IF NOT EXISTS idx_users_verify_token ON users (verification_token);
CREATE INDEX IF NOT EXISTS idx_services_avail_cat ON services (is_available, category_id);
CREATE INDEX IF NOT EXISTS idx_feedback_created ON feedback (created_at);
CREATE INDEX IF NOT EXISTS idx_po_status_created ON purchase_orders (status, created_at);
CREATE INDEX IF NOT EXISTS idx_usage_used_at ON stock_usage (used_at);
CREATE INDEX IF NOT EXISTS idx_sched_staff_day ON staff_schedules (staff_id, weekday);
