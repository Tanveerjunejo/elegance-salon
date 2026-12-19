INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
('dev_org_name', 'Elegance Web Development Team'),
('dev_org_email', 'support@elegance-dev.test'),
('dev_org_address', 'Software Development Office, Karachi, Pakistan'),
('dev_org_phone', '+92 3058418880');

UPDATE settings SET setting_value = 'Elegance Web Development Team'
  WHERE setting_key = 'dev_org_name' AND (setting_value IS NULL OR setting_value = '');
UPDATE settings SET setting_value = 'support@elegance-dev.test'
  WHERE setting_key = 'dev_org_email' AND (setting_value IS NULL OR setting_value = '');
UPDATE settings SET setting_value = 'Software Development Office, Karachi, Pakistan'
  WHERE setting_key = 'dev_org_address' AND (setting_value IS NULL OR setting_value = '');
UPDATE settings SET setting_value = '+92 3058418880'
  WHERE setting_key = 'dev_org_phone' AND (setting_value IS NULL OR setting_value = '' OR setting_value = '+92 300 0000000');
