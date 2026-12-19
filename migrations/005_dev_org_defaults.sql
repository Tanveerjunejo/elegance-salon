INSERT INTO settings (setting_key, setting_value) VALUES
('dev_org_name', ''), ('dev_org_email', ''), ('dev_org_address', ''), ('dev_org_phone', '')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
UPDATE settings SET setting_value = 'Elegance Web Development Team' WHERE setting_key = 'dev_org_name' AND (setting_value IS NULL OR setting_value = '');
UPDATE settings SET setting_value = 'support@elegance-dev.test' WHERE setting_key = 'dev_org_email' AND (setting_value IS NULL OR setting_value = '');
UPDATE settings SET setting_value = 'Software Development Office, Karachi, Pakistan' WHERE setting_key = 'dev_org_address' AND (setting_value IS NULL OR setting_value = '');
UPDATE settings SET setting_value = '+92 3058418880' WHERE setting_key = 'dev_org_phone' AND (setting_value IS NULL OR setting_value = '');
