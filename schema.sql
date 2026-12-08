-- Initial database schema for SIRMS.
-- Create the database first, select it in phpMyAdmin, then import this file once.

CREATE TABLE roles (role_id INT AUTO_INCREMENT PRIMARY KEY, role_name VARCHAR(50) NOT NULL UNIQUE);
CREATE TABLE users (
  user_id INT AUTO_INCREMENT PRIMARY KEY, role_id INT NOT NULL, full_name VARCHAR(100) NOT NULL,
  email VARCHAR(100) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (role_id) REFERENCES roles(role_id));
CREATE TABLE categories (category_id INT AUTO_INCREMENT PRIMARY KEY, category_name VARCHAR(100) NOT NULL UNIQUE, description TEXT);
CREATE TABLE incident_reports (
  report_id INT AUTO_INCREMENT PRIMARY KEY, reporter_id INT NOT NULL, category_id INT NOT NULL, assigned_to INT NULL,
  incident_datetime DATETIME NOT NULL, location VARCHAR(255) NOT NULL, latitude DECIMAL(10,7) NULL, longitude DECIMAL(10,7) NULL, description TEXT NOT NULL,
  status VARCHAR(50) NOT NULL DEFAULT 'Submitted', created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (reporter_id) REFERENCES users(user_id), FOREIGN KEY (category_id) REFERENCES categories(category_id),
  FOREIGN KEY (assigned_to) REFERENCES users(user_id));
CREATE TABLE status_history (
  history_id INT AUTO_INCREMENT PRIMARY KEY, report_id INT NOT NULL, changed_by INT NOT NULL,
  previous_status VARCHAR(50), new_status VARCHAR(50) NOT NULL, remarks TEXT, changed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (report_id) REFERENCES incident_reports(report_id), FOREIGN KEY (changed_by) REFERENCES users(user_id));
CREATE TABLE activity_logs (
  log_id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, report_id INT NULL, action VARCHAR(255) NOT NULL,
  timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(user_id), FOREIGN KEY (report_id) REFERENCES incident_reports(report_id));
INSERT INTO roles(role_name) VALUES ('Student'),('Faculty'),('Resident'),('School Authority'),('System Administrator');
INSERT INTO categories(category_name,description) VALUES
 ('Property Damage','Damaged or vandalized school property'),('Student Misconduct','Rule violations by students'),
 ('Safety Hazard','Unsafe conditions or accidents'),('Theft','Lost or stolen items'),('Harassment','Bullying or harassment'),('Other','Anything else');
CREATE TABLE emergency_alerts (
  alert_id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, type VARCHAR(50) NOT NULL, note VARCHAR(300) NULL,
  latitude DECIMAL(10,7) NOT NULL, longitude DECIMAL(10,7) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'Active',
  responder_id INT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, acknowledged_at DATETIME NULL, resolved_at DATETIME NULL,
  live_lat DECIMAL(10,7) NULL, live_lng DECIMAL(10,7) NULL, live_accuracy INT NULL, live_at DATETIME NULL,
  FOREIGN KEY (user_id) REFERENCES users(user_id), FOREIGN KEY (responder_id) REFERENCES users(user_id));
CREATE TABLE alert_responders (
  alert_id INT NOT NULL, user_id INT NOT NULL, joined_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (alert_id, user_id),
  FOREIGN KEY (alert_id) REFERENCES emergency_alerts(alert_id), FOREIGN KEY (user_id) REFERENCES users(user_id));
