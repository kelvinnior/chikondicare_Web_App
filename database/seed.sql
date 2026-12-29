USE chikondicare_db;

INSERT INTO roles (name) VALUES
    ('Administrator'),
    ('Receptionist'),
    ('Health Care Attendant'),
    ('Doctor');

INSERT INTO permissions (slug, description) VALUES
    ('manage_staff', 'Create, view, update, and manage staff accounts and roles'),
    ('manage_doctors', 'Register, update, and manage full-time and visiting doctors'),
    ('manage_medicines', 'Add, view, update, and remove medicines'),
    ('manage_fees', 'Configure consultation fees'),
    ('view_audit_logs', 'View system audit logs'),
    ('register_patient', 'Register and search patient records'),
    ('manage_appointments', 'View slots, book, and cancel appointments'),
    ('checkin_patient', 'Verify and check in patients for appointments'),
    ('conduct_consultation', 'Record consultations, diagnoses, and prescriptions'),
    ('record_payment', 'Record consultation payments and generate receipts'),
    ('view_reports', 'Generate and export PDF and Excel reports');

-- Grant all permissions to Administrator (role_id = 1)
INSERT INTO role_permission (role_id, permission_id)
SELECT 1, id FROM permissions;

-- Default consultation fee
INSERT INTO settings (setting_key, setting_value) VALUES
    ('consultation_fee', '5000.00');

-- Sample initial admin user (replace password_hash using PHP password_hash('Admin@123', PASSWORD_DEFAULT))
INSERT INTO users (username, password_hash, full_name, role_id, is_active, must_change_password)
SELECT 'admin', '$2y$12$SD68pTYZSa3l2wFoXAGBmeJo4RVtfp3MvXBSquBOLi1ZS2Rdz4lUu', 'System Administrator', id, 1, 1
FROM roles WHERE name = 'Administrator';