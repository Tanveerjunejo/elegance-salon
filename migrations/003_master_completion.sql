USE elegance_salon;

ALTER TABLE users
  ADD COLUMN IF NOT EXISTS session_version INT NOT NULL DEFAULT 1 AFTER verification_token,
  ADD COLUMN IF NOT EXISTS notes VARCHAR(500) NULL AFTER preferred_staff_id;

ALTER TABLE staff
  ADD COLUMN IF NOT EXISTS is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER work_end,
  ADD COLUMN IF NOT EXISTS break_start TIME NULL AFTER is_active,
  ADD COLUMN IF NOT EXISTS break_end TIME NULL AFTER break_start;

CREATE TABLE IF NOT EXISTS staff_leaves (
  id INT AUTO_INCREMENT PRIMARY KEY,
  staff_id INT NOT NULL,
  leave_date DATE NOT NULL,
  start_time TIME NULL,
  end_time TIME NULL,
  type ENUM('leave','break','blocked') NOT NULL DEFAULT 'leave',
  reason VARCHAR(255) NULL,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'approved',
  created_by INT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_leaves_staff_date (staff_id, leave_date, status),
  FOREIGN KEY (staff_id) REFERENCES staff(id) ON DELETE CASCADE,
  FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE appointments
  MODIFY COLUMN status ENUM('pending','approved','rejected','completed','cancelled','no_show') DEFAULT 'pending',
  ADD COLUMN IF NOT EXISTS email_reminder_status ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending' AFTER reminder_sent_at,
  ADD COLUMN IF NOT EXISTS email_reminder_sent_at DATETIME NULL AFTER email_reminder_status,
  ADD COLUMN IF NOT EXISTS email_reminder_error VARCHAR(255) NULL AFTER email_reminder_sent_at,
  ADD COLUMN IF NOT EXISTS sms_reminder_status ENUM('pending','sent','failed','skipped') NOT NULL DEFAULT 'pending' AFTER email_reminder_error,
  ADD COLUMN IF NOT EXISTS sms_reminder_sent_at DATETIME NULL AFTER sms_reminder_status,
  ADD COLUMN IF NOT EXISTS sms_reminder_error VARCHAR(255) NULL AFTER sms_reminder_sent_at,
  ADD COLUMN IF NOT EXISTS reminder_retry_count INT NOT NULL DEFAULT 0 AFTER sms_reminder_error,
  ADD COLUMN IF NOT EXISTS reminder_last_attempt_at DATETIME NULL AFTER reminder_retry_count;

ALTER TABLE appointments DROP INDEX IF EXISTS no_double_booking;
ALTER TABLE appointments
  MODIFY COLUMN slot_lock TINYINT AS (IF(status IN ('cancelled','rejected','no_show'), NULL, 1)) STORED;
ALTER TABLE appointments ADD UNIQUE KEY no_double_booking (staff_id, appt_date, appt_time, slot_lock);

CREATE TABLE IF NOT EXISTS notification_logs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  appointment_id INT NULL,
  user_id INT NULL,
  channel ENUM('email','sms','in_app') NOT NULL,
  recipient VARCHAR(150) NOT NULL,
  event_type VARCHAR(50) NOT NULL,
  subject VARCHAR(200) NULL,
  status ENUM('sent','failed','not_configured','skipped') NOT NULL,
  error_message VARCHAR(500) NULL,
  retry_count INT NOT NULL DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_nlog_appt (appointment_id),
  INDEX idx_nlog_status (channel, status, created_at),
  FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE SET NULL,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS staff_commissions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  staff_id INT NOT NULL,
  appointment_id INT NOT NULL UNIQUE,
  service_amount DECIMAL(10,2) NOT NULL,
  commission_pct DECIMAL(5,2) NOT NULL,
  commission_amount DECIMAL(10,2) NOT NULL,
  status ENUM('eligible','paid','reversed') NOT NULL DEFAULT 'eligible',
  calculated_at DATETIME NOT NULL,
  paid_at DATETIME NULL,
  INDEX idx_comm_staff_status (staff_id, status),
  FOREIGN KEY (staff_id) REFERENCES staff(id) ON DELETE CASCADE,
  FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE inventory
  ADD COLUMN IF NOT EXISTS sku VARCHAR(60) NULL AFTER name,
  ADD COLUMN IF NOT EXISTS description VARCHAR(500) NULL AFTER sku;

CREATE UNIQUE INDEX IF NOT EXISTS uq_inventory_sku ON inventory (sku);

ALTER TABLE inventory_history
  MODIFY COLUMN action_type ENUM('purchase_received','stock_usage','manual_adjustment','initial','product_sale','sale_refund') NOT NULL DEFAULT 'manual_adjustment';

ALTER TABLE purchase_orders
  MODIFY COLUMN status ENUM('pending','approved','ordered','received','cancelled') NOT NULL DEFAULT 'ordered',
  ADD COLUMN IF NOT EXISTS approved_by INT NULL AFTER status,
  ADD COLUMN IF NOT EXISTS approved_at DATETIME NULL AFTER approved_by;

CREATE TABLE IF NOT EXISTS product_sales (
  id INT AUTO_INCREMENT PRIMARY KEY,
  invoice_no VARCHAR(40) NOT NULL UNIQUE,
  sale_token VARCHAR(64) NULL UNIQUE,
  customer_id INT NULL,
  customer_name VARCHAR(100) NOT NULL,
  customer_phone VARCHAR(30) NULL,
  subtotal DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  discount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  tax_pct DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  tax_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  total_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  paid_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  payment_method ENUM('cash','card','online_transfer') NOT NULL DEFAULT 'cash',
  payment_status ENUM('unpaid','partial','paid','refunded') NOT NULL DEFAULT 'paid',
  transaction_ref VARCHAR(100) NULL,
  notes VARCHAR(255) NULL,
  sold_by INT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_psales_created (created_at),
  INDEX idx_psales_cust (customer_id),
  FOREIGN KEY (customer_id) REFERENCES users(id) ON DELETE SET NULL,
  FOREIGN KEY (sold_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS product_sale_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  sale_id INT NOT NULL,
  item_id INT NOT NULL,
  product_name VARCHAR(120) NOT NULL,
  qty INT NOT NULL,
  unit_price DECIMAL(10,2) NOT NULL,
  line_total DECIMAL(10,2) NOT NULL,
  INDEX idx_psitems_sale (sale_id),
  FOREIGN KEY (sale_id) REFERENCES product_sales(id) ON DELETE CASCADE,
  FOREIGN KEY (item_id) REFERENCES inventory(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS product_sale_payments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  sale_id INT NOT NULL,
  amount DECIMAL(10,2) NOT NULL,
  method ENUM('cash','card','online_transfer') NOT NULL DEFAULT 'cash',
  status ENUM('pending','completed','failed','refunded') NOT NULL DEFAULT 'completed',
  transaction_ref VARCHAR(100) NULL,
  notes VARCHAR(255) NULL,
  paid_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  received_by INT NULL,
  INDEX idx_pspay_sale (sale_id),
  INDEX idx_pspay_paid_at (paid_at),
  FOREIGN KEY (sale_id) REFERENCES product_sales(id) ON DELETE CASCADE,
  FOREIGN KEY (received_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('salon_map_url', '');
DELETE FROM password_resets WHERE expires_at <= NOW();
