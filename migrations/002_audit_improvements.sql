USE elegance_salon;

INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
  ('salon_email', 'elegancesalon.official@gmail.com'),
  ('dev_org_name', ''),
  ('dev_org_email', ''),
  ('dev_org_address', ''),
  ('dev_org_phone', '');

ALTER TABLE feedback
  ADD COLUMN IF NOT EXISTS type ENUM('feedback','contact') NOT NULL DEFAULT 'feedback' AFTER user_id,
  ADD COLUMN IF NOT EXISTS email VARCHAR(120) NULL AFTER name,
  ADD COLUMN IF NOT EXISTS status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending' AFTER message,
  ADD COLUMN IF NOT EXISTS ip_address VARCHAR(45) NULL AFTER status;

UPDATE feedback SET type = 'contact', status = 'approved' WHERE rating IS NULL AND type = 'feedback';
UPDATE feedback SET status = 'approved' WHERE rating IS NOT NULL AND status = 'pending';

CREATE INDEX IF NOT EXISTS idx_feedback_status_type ON feedback (status, type, created_at);

ALTER TABLE purchase_orders
  ADD COLUMN IF NOT EXISTS received_at DATETIME NULL AFTER status,
  ADD COLUMN IF NOT EXISTS received_by INT NULL AFTER received_at,
  ADD COLUMN IF NOT EXISTS note VARCHAR(255) NULL AFTER received_by;

CREATE TABLE IF NOT EXISTS staff_tasks (
  id INT AUTO_INCREMENT PRIMARY KEY,
  staff_id INT NOT NULL,
  assigned_by INT NULL,
  title VARCHAR(150) NOT NULL,
  description TEXT NULL,
  priority ENUM('low','medium','high') NOT NULL DEFAULT 'medium',
  due_date DATE NULL,
  status ENUM('pending','in_progress','completed','cancelled') NOT NULL DEFAULT 'pending',
  completed_at DATETIME NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_tasks_staff_status (staff_id, status),
  INDEX idx_tasks_due (due_date, status),
  FOREIGN KEY (staff_id) REFERENCES staff(id) ON DELETE CASCADE,
  FOREIGN KEY (assigned_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS inventory_history (
  id INT AUTO_INCREMENT PRIMARY KEY,
  item_id INT NOT NULL,
  change_qty INT NOT NULL,
  qty_before INT NOT NULL,
  qty_after INT NOT NULL,
  action_type ENUM('purchase_received','stock_usage','manual_adjustment','initial') NOT NULL DEFAULT 'manual_adjustment',
  ref_id INT NULL,
  note VARCHAR(255) NULL,
  user_id INT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_invhist_item_created (item_id, created_at),
  INDEX idx_invhist_type (action_type, created_at),
  FOREIGN KEY (item_id) REFERENCES inventory(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS activity_logs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  user_role VARCHAR(30) NULL,
  action VARCHAR(80) NOT NULL,
  entity_type VARCHAR(50) NULL,
  entity_id INT NULL,
  details VARCHAR(500) NULL,
  ip_address VARCHAR(45) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_act_created (created_at),
  INDEX idx_act_user (user_id, created_at),
  INDEX idx_act_action (action),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS notifications (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  role_target VARCHAR(30) NULL,
  title VARCHAR(150) NOT NULL,
  message VARCHAR(500) NOT NULL,
  category VARCHAR(40) NOT NULL DEFAULT 'general',
  link VARCHAR(255) NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_notif_user_read (user_id, is_read, created_at),
  INDEX idx_notif_role_read (role_target, is_read, created_at),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS login_attempts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(120) NOT NULL,
  ip_address VARCHAR(45) NOT NULL,
  attempts INT NOT NULL DEFAULT 1,
  first_attempt_at DATETIME NOT NULL,
  locked_until DATETIME NULL,
  UNIQUE KEY uq_login_email_ip (email, ip_address),
  INDEX idx_login_locked (locked_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS backup_logs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  filename VARCHAR(255) NOT NULL,
  file_size BIGINT NOT NULL DEFAULT 0,
  tables_count INT NOT NULL DEFAULT 0,
  created_by INT NULL,
  notes VARCHAR(255) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
