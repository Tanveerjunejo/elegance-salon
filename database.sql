DROP DATABASE IF EXISTS elegance_salon;
CREATE DATABASE elegance_salon CHARACTER SET utf8mb4;
USE elegance_salon;

CREATE TABLE users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(100) NOT NULL,
  email VARCHAR(120) NOT NULL UNIQUE,
  phone VARCHAR(20),
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin','receptionist','stylist','customer') NOT NULL DEFAULT 'customer',
  address VARCHAR(150), gender ENUM('male','female','other') NULL,
  preferences VARCHAR(500), preferred_staff_id INT NULL,
  notes VARCHAR(500) NULL,
  email_verified_at TIMESTAMP NULL,
  verification_token VARCHAR(100) NULL,
  verification_token_hash CHAR(64) NULL,
  verification_expires_at DATETIME NULL,
  session_version INT NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE categories (
  id INT AUTO_INCREMENT PRIMARY KEY,
  gender ENUM('men','women') NOT NULL DEFAULT 'women',
  name VARCHAR(80) NOT NULL
);
CREATE TABLE services (
  id INT AUTO_INCREMENT PRIMARY KEY,
  category_id INT NOT NULL,
  name VARCHAR(120) NOT NULL, description VARCHAR(500), image VARCHAR(255),
  price DECIMAL(10,2) NOT NULL, duration_min INT NOT NULL DEFAULT 60,
  is_available TINYINT(1) DEFAULT 1,
  FOREIGN KEY (category_id) REFERENCES categories(id)
);
CREATE TABLE staff (
  id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL UNIQUE,
  title VARCHAR(100), bio VARCHAR(500), photo VARCHAR(255), commission_pct DECIMAL(5,2) DEFAULT 0,
  work_start TIME DEFAULT '10:00:00', work_end TIME DEFAULT '19:00:00',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  break_start TIME NULL, break_end TIME NULL,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE TABLE staff_services (
  staff_id INT, service_id INT, PRIMARY KEY (staff_id, service_id),
  FOREIGN KEY (staff_id) REFERENCES staff(id) ON DELETE CASCADE,
  FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE CASCADE
);
CREATE TABLE staff_schedules (
  id INT AUTO_INCREMENT PRIMARY KEY, staff_id INT NOT NULL,
  weekday TINYINT NOT NULL, shift VARCHAR(30) NOT NULL DEFAULT 'Regular',
  start_time TIME NOT NULL, end_time TIME NOT NULL,
  FOREIGN KEY (staff_id) REFERENCES staff(id) ON DELETE CASCADE
);
CREATE TABLE staff_leaves (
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
);
CREATE TABLE appointments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  customer_id INT NOT NULL, service_id INT NOT NULL, staff_id INT NOT NULL,
  appt_date DATE NOT NULL, appt_time TIME NOT NULL,
  duration_min INT NOT NULL DEFAULT 60,
  end_time TIME NULL,
  price DECIMAL(10,2) NOT NULL DEFAULT 0, discount DECIMAL(10,2) NOT NULL DEFAULT 0,
  tax_pct DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  tax_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  status ENUM('pending','approved','rejected','completed','cancelled','no_show') DEFAULT 'pending',
  payment_status ENUM('unpaid','partial','paid') NOT NULL DEFAULT 'unpaid',
  notes VARCHAR(255),
  reminder_sent_at DATETIME NULL,
  email_reminder_status ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
  email_reminder_sent_at DATETIME NULL,
  email_reminder_error VARCHAR(255) NULL,
  sms_reminder_status ENUM('pending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
  sms_reminder_sent_at DATETIME NULL,
  sms_reminder_error VARCHAR(255) NULL,
  staff_reminder_status ENUM('pending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
  staff_reminder_sent_at DATETIME NULL,
  staff_reminder_error VARCHAR(255) NULL,
  reminder_retry_count INT NOT NULL DEFAULT 0,
  reminder_last_attempt_at DATETIME NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  slot_lock TINYINT AS (IF(status IN ('cancelled','rejected','no_show'), NULL, 1)) STORED,
  UNIQUE KEY no_double_booking (staff_id, appt_date, appt_time, slot_lock),
  INDEX idx_appt_staff_date_status (staff_id, appt_date, status),
  INDEX idx_appt_date_status (appt_date, status),
  INDEX idx_appt_status_date (status, appt_date),
  INDEX idx_appt_cust_date (customer_id, appt_date),
  FOREIGN KEY (customer_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (service_id) REFERENCES services(id),
  FOREIGN KEY (staff_id) REFERENCES staff(id)
);
CREATE TABLE payments (
  id INT AUTO_INCREMENT PRIMARY KEY, appointment_id INT NOT NULL,
  amount DECIMAL(10,2) NOT NULL, method ENUM('cash','card','online_transfer') NOT NULL DEFAULT 'cash',
  status ENUM('pending','completed','failed','refunded') NOT NULL DEFAULT 'completed',
  transaction_ref VARCHAR(100) NULL,
  bank_name VARCHAR(100) NULL,
  notes VARCHAR(255) NULL,
  paid_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, received_by INT NULL,
  INDEX idx_pay_paid_at (paid_at),
  INDEX idx_pay_status (status),
  INDEX idx_pay_method (method),
  FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE CASCADE
);
CREATE TABLE settings (
  setting_key VARCHAR(64) PRIMARY KEY,
  setting_value VARCHAR(255) NOT NULL DEFAULT '',
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);
CREATE TABLE google_tokens (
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
);
CREATE TABLE google_calendar_events (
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
);
CREATE TABLE sms_logs (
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
);
CREATE TABLE inv_categories (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(80) NOT NULL);
CREATE TABLE suppliers (
  id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL,
  phone VARCHAR(20), email VARCHAR(120), address VARCHAR(150)
);
CREATE TABLE inventory (
  id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL,
  sku VARCHAR(60) NULL UNIQUE,
  description VARCHAR(500) NULL,
  category_id INT NOT NULL, supplier_id INT NOT NULL,
  quantity INT NOT NULL DEFAULT 0, reorder_level INT NOT NULL DEFAULT 5,
  purchase_price DECIMAL(10,2) NOT NULL, selling_price DECIMAL(10,2) NOT NULL DEFAULT 0,
  FOREIGN KEY (category_id) REFERENCES inv_categories(id),
  FOREIGN KEY (supplier_id) REFERENCES suppliers(id)
);
CREATE TABLE purchase_orders (
  id INT AUTO_INCREMENT PRIMARY KEY, item_id INT NOT NULL, qty INT NOT NULL,
  unit_cost DECIMAL(10,2) NOT NULL, status ENUM('pending','approved','ordered','received','cancelled') DEFAULT 'ordered',
  approved_by INT NULL,
  approved_at DATETIME NULL,
  received_at DATETIME NULL,
  received_by INT NULL,
  note VARCHAR(255) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (item_id) REFERENCES inventory(id) ON DELETE CASCADE
);
CREATE TABLE stock_usage (
  id INT AUTO_INCREMENT PRIMARY KEY, item_id INT NOT NULL, qty INT NOT NULL,
  note VARCHAR(255), used_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (item_id) REFERENCES inventory(id) ON DELETE CASCADE
);
CREATE TABLE inventory_history (
  id INT AUTO_INCREMENT PRIMARY KEY,
  item_id INT NOT NULL,
  change_qty INT NOT NULL,
  qty_before INT NOT NULL,
  qty_after INT NOT NULL,
  action_type ENUM('purchase_received','stock_usage','manual_adjustment','initial','product_sale','sale_refund') NOT NULL DEFAULT 'manual_adjustment',
  ref_id INT NULL,
  note VARCHAR(255) NULL,
  user_id INT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_invhist_item_created (item_id, created_at),
  INDEX idx_invhist_type (action_type, created_at),
  FOREIGN KEY (item_id) REFERENCES inventory(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);
CREATE TABLE product_sales (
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
);
CREATE TABLE product_sale_items (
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
);
CREATE TABLE product_sale_payments (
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
);
CREATE TABLE staff_commissions (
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
);
CREATE TABLE notification_logs (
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
);
CREATE TABLE staff_tasks (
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
);
CREATE TABLE activity_logs (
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
);
CREATE TABLE notifications (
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
);
CREATE TABLE login_attempts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(120) NOT NULL,
  ip_address VARCHAR(45) NOT NULL,
  attempts INT NOT NULL DEFAULT 1,
  first_attempt_at DATETIME NOT NULL,
  locked_until DATETIME NULL,
  UNIQUE KEY uq_login_email_ip (email, ip_address),
  INDEX idx_login_locked (locked_until)
);
CREATE TABLE backup_logs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  filename VARCHAR(255) NOT NULL,
  file_size BIGINT NOT NULL DEFAULT 0,
  tables_count INT NOT NULL DEFAULT 0,
  created_by INT NULL,
  notes VARCHAR(255) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
);
CREATE TABLE feedback (
  id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NULL,
  type ENUM('feedback','contact') NOT NULL DEFAULT 'feedback',
  name VARCHAR(100), email VARCHAR(120) NULL,
  rating TINYINT NULL, message TEXT,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  ip_address VARCHAR(45) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_feedback_status_type (status, type, created_at)
);
CREATE TABLE newsletter (id INT AUTO_INCREMENT PRIMARY KEY, email VARCHAR(120) UNIQUE, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE password_resets (
  id INT AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(120) NOT NULL,
  token CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_token (token),
  INDEX idx_email (email)
);

CREATE TABLE auth_request_limits (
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

INSERT INTO users (id, full_name, email, phone, password_hash, role, email_verified_at) VALUES
(1, 'Salon Admin', 'tanveerhussainjunejo93+admin@gmail.com', '03001234501', '$2y$10$HjegrS3N3IakFnqnwQfpCu1m6S2y6ZK0Y1DgHACGUK56q17zzrCK6', 'admin', CURRENT_TIMESTAMP),
(2, 'Reema Receptionist', 'tanveerhussainjunejo93+reception@gmail.com', '03001234502', '$2y$10$HjegrS3N3IakFnqnwQfpCu1m6S2y6ZK0Y1DgHACGUK56q17zzrCK6', 'receptionist', CURRENT_TIMESTAMP),
(3, 'Demo Customer', 'tanveerhussainjunejo93+customer@gmail.com', '03001234503', '$2y$10$HjegrS3N3IakFnqnwQfpCu1m6S2y6ZK0Y1DgHACGUK56q17zzrCK6', 'customer', CURRENT_TIMESTAMP),
(4, 'Ayesha Khan', 'tanveerhussainjunejo93+ayesha@gmail.com', '03001234511', '$2y$10$HjegrS3N3IakFnqnwQfpCu1m6S2y6ZK0Y1DgHACGUK56q17zzrCK6', 'stylist', CURRENT_TIMESTAMP),
(5, 'Sana Malik', 'tanveerhussainjunejo93+sana@gmail.com', '03001234512', '$2y$10$HjegrS3N3IakFnqnwQfpCu1m6S2y6ZK0Y1DgHACGUK56q17zzrCK6', 'stylist', CURRENT_TIMESTAMP),
(6, 'Hira Raza', 'tanveerhussainjunejo93+hira@gmail.com', '03001234513', '$2y$10$HjegrS3N3IakFnqnwQfpCu1m6S2y6ZK0Y1DgHACGUK56q17zzrCK6', 'stylist', CURRENT_TIMESTAMP),
(7, 'Mehwish Ali', 'tanveerhussainjunejo93+mehwish@gmail.com', '03001234514', '$2y$10$HjegrS3N3IakFnqnwQfpCu1m6S2y6ZK0Y1DgHACGUK56q17zzrCK6', 'stylist', CURRENT_TIMESTAMP)
ON DUPLICATE KEY UPDATE password_hash=VALUES(password_hash), email=VALUES(email), email_verified_at=COALESCE(users.email_verified_at, VALUES(email_verified_at));

INSERT INTO staff (id, user_id, title, commission_pct, bio, photo) VALUES
(1, 4, 'Senior Hair Stylist', 15.00, '12 years in cutting, colour and bridal styling.', 'ayesha-khan.png'),
(2, 5, 'Skin Care Specialist', 12.00, 'Certified skin therapist for facials and acne care.', 'sana-malik.png'),
(3, 6, 'Bridal Makeup Artist', 20.00, 'Known for long-lasting, natural-looking bridal makeup.', 'hira-raza.png'),
(4, 7, 'Spa Therapist', 12.00, 'Specialist in deep-tissue and aromatherapy massage.', 'mehwish-ali.jpg')
ON DUPLICATE KEY UPDATE user_id=VALUES(user_id);

INSERT IGNORE INTO staff_services (staff_id, service_id) VALUES
(1,1),(1,2),(1,3),(1,4),
(2,5),(2,6),(2,7),(2,8),(2,11),(2,12),
(3,10),(3,3),(3,7),(3,8),(3,15),(3,16),
(4,9),(4,13),(4,14);

INSERT IGNORE INTO staff_schedules (staff_id, weekday, shift, start_time, end_time) VALUES
(1,1,'Regular','10:00:00','19:00:00'),(1,2,'Regular','10:00:00','19:00:00'),(1,3,'Regular','10:00:00','19:00:00'),(1,4,'Regular','10:00:00','19:00:00'),(1,5,'Regular','10:00:00','19:00:00'),(1,6,'Regular','10:00:00','19:00:00'),
(2,1,'Regular','10:00:00','19:00:00'),(2,2,'Regular','10:00:00','19:00:00'),(2,3,'Regular','10:00:00','19:00:00'),(2,4,'Regular','10:00:00','19:00:00'),(2,5,'Regular','10:00:00','19:00:00'),(2,6,'Regular','10:00:00','19:00:00'),
(3,1,'Regular','10:00:00','19:00:00'),(3,2,'Regular','10:00:00','19:00:00'),(3,3,'Regular','10:00:00','19:00:00'),(3,4,'Regular','10:00:00','19:00:00'),(3,5,'Regular','10:00:00','19:00:00'),(3,6,'Regular','10:00:00','19:00:00'),
(4,1,'Regular','10:00:00','19:00:00'),(4,2,'Regular','10:00:00','19:00:00'),(4,3,'Regular','10:00:00','19:00:00'),(4,4,'Regular','10:00:00','19:00:00'),(4,5,'Regular','10:00:00','19:00:00'),(4,6,'Regular','10:00:00','19:00:00');

INSERT INTO categories (gender,name) VALUES
('women','Hair'),('women','Skin & Facial'),('women','Nails'),('women','Spa & Massage'),('women','Bridal & Makeup');
INSERT INTO services (category_id,name,description,price,duration_min,image,is_available) VALUES
(1,'Women''s Haircut','Consultation, wash, cut and blow-dry.',2000,60,'uploads/hair cutting foe women.jpg',1),
(1,'Hair Coloring','Global colour, highlights and balayage.',6500,120,'uploads/haircolor.jpg',1),
(1,'Hair Styling','Blow-dry, curls and event styling.',2500,60,'uploads/hair styling.jpg',1),
(1,'Hair Treatment','Keratin, protein and deep-conditioning treatments.',5500,90,'uploads/hair styling1.jpg',0),
(2,'Facial Treatment','Deep cleansing facial with massage.',3500,60,'uploads/facial for girls.jpg',1),
(2,'Skin Care Therapy','Targeted care for acne, pigmentation and dullness.',4500,75,'uploads/skincare1.jpg',1),
(3,'Manicure','Shaping, cuticle care and polish.',1200,40,'uploads/manicure.jpg',1),
(3,'Pedicure','Soak, scrub and polish.',1500,50,'uploads/spa_pedicure.jpg',1),
(4,'Body Massage','Full body relaxation massage.',5000,60,'uploads/spa for girls.jpg',1),
(5,'Bridal Makeup','Trial and wedding-day makeup.',25000,180,'uploads/bridal_glam.jpg',1),
(2,'Hydra Glow Facial','Deep hydration, gentle exfoliation and radiant glow mask.',4000,60,'uploads/skincare3.jpg',1),
(3,'Gel Nail Extensions','Custom nail shaping, gel polish and elegant nail art.',2800,75,'uploads/nails 1.jpg',1),
(4,'Head & Shoulder Massage','Relaxing tension-relief massage for neck, head and shoulders.',2200,45,'uploads/massage for girls.jpg',1),
(4,'Aromatherapy Spa','Calming essential-oil massage in a warm candlelit suite.',5500,75,'uploads/aromatherapy_spa.jpg',1),
(5,'Party & Event Makeup','Flawless evening and event makeup tailored to your outfit.',7500,90,'uploads/party_makeup.jpg',1),
(5,'Engagement & Soft Glam','Luminous soft-glam look with styling for engagements and dinners.',12000,120,'uploads/soft_glam_makeup.jpg',1);
INSERT INTO inv_categories (name) VALUES ('Hair Care'),('Hair Color'),('Skincare'),('Massage Oils'),('Beauty Accessories');
INSERT INTO suppliers (name,phone,email,address) VALUES
('Karachi Beauty Supplies','03211234567','sales@kbs.example.com','Saddar, Karachi'),
('Glow Distributors','03331234567','info@glowdist.example.com','Gulshan-e-Iqbal, Karachi');
INSERT INTO inventory (name,category_id,supplier_id,quantity,reorder_level,purchase_price,selling_price) VALUES
('Hair Shampoo 1L',1,1,18,6,900,1400),('Hair Conditioner 1L',1,1,4,6,950,1450),('Hair Color Tube',2,1,25,10,450,0),
('Facial Cleanser',3,2,9,5,700,1200),('Massage Oil 500ml',4,2,3,5,1100,0),('Nail Polish Set',5,2,12,4,1500,2400);

CREATE TABLE blog_posts (
  id INT AUTO_INCREMENT PRIMARY KEY, category VARCHAR(50) NOT NULL, title VARCHAR(150) NOT NULL,
  body TEXT NOT NULL, image VARCHAR(255), published_at DATE NOT NULL
);
CREATE TABLE packages (
  id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(60) NOT NULL, price DECIMAL(10,2) NOT NULL,
  features VARCHAR(500) NOT NULL, is_featured TINYINT(1) DEFAULT 0, sort_order INT DEFAULT 0
);
INSERT INTO blog_posts (category,title,body,image,published_at) VALUES
('Skincare','How to build a simple winter skincare routine','Cold weather dries skin fast. Start with a gentle cleanser, add a hydrating serum, and finish with a moisturiser that suits your skin type. Use sunscreen even in winter, and book a facial once a month to reset your skin.','uploads/skincare2.jpg','2026-11-12'),
('Hair','Choosing the right colour for your skin tone','Warm undertones suit golden browns and honey tones; cool undertones suit ash and plum shades. Bring reference photos to your consultation and ask for a strand test if you are unsure.','uploads/haircolor2.jpg','2026-11-04'),
('Wellness','Why a monthly massage is worth the time','Regular massage helps with muscle tension, sleep and stress. Even a 60-minute session once a month makes a noticeable difference.','uploads/spa for girls.jpg','2026-10-28');
INSERT INTO packages (name,price,features,is_featured,sort_order) VALUES
('Basic',3500,'Haircut & blow-dry\nExpress facial\nManicure',0,1),
('Premium',9500,'Hair colour\nDeep cleansing facial\nManicure & pedicure\nHead massage',1,2),
('Luxury',18000,'Full body massage\nSignature facial\nHair treatment\nMani-pedi\nComplimentary refreshments',0,3);

INSERT INTO settings (setting_key, setting_value) VALUES
('tax_rate', '13.00'),
('tax_label', 'Sales Tax (GST)'),
('salon_name', 'Elegance Salon'),
('salon_address', 'Shop 12, DHA, Karachi'),
('salon_phone', '+92 3058418880'),
('salon_email', 'elegancesalon.official@gmail.com'),
('dev_org_name', 'Elegance Web Development Team'),
('dev_org_email', 'support@elegance-dev.test'),
('dev_org_address', 'Software Development Office, Karachi, Pakistan'),
('dev_org_phone', '+92 3058418880'),
('salon_map_url', '');

CREATE INDEX idx_users_role_name ON users (role, full_name);
CREATE INDEX idx_users_verify_token ON users (verification_token);
CREATE INDEX idx_services_avail_cat ON services (is_available, category_id);
CREATE INDEX idx_feedback_created ON feedback (created_at);
CREATE INDEX idx_po_status_created ON purchase_orders (status, created_at);
CREATE INDEX idx_usage_used_at ON stock_usage (used_at);
CREATE INDEX idx_sched_staff_day ON staff_schedules (staff_id, weekday);
