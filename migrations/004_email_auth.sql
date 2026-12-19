USE elegance_salon;

ALTER TABLE users
  ADD COLUMN IF NOT EXISTS verification_token_hash CHAR(64) NULL,
  ADD COLUMN IF NOT EXISTS verification_expires_at DATETIME NULL;

ALTER TABLE password_resets
  MODIFY COLUMN token CHAR(64) NOT NULL,
  ADD COLUMN IF NOT EXISTS used_at DATETIME NULL;

CREATE TABLE IF NOT EXISTS auth_request_limits (
  id INT AUTO_INCREMENT PRIMARY KEY,
  action_name VARCHAR(30) NOT NULL,
  email VARCHAR(120) NOT NULL,
  ip_address VARCHAR(45) NOT NULL,
  attempts INT NOT NULL DEFAULT 1,
  first_attempt_at DATETIME NOT NULL,
  locked_until DATETIME NULL,
  UNIQUE KEY uq_auth_action_email_ip (action_name, email, ip_address),
  INDEX idx_auth_locked (locked_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
