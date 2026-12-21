CREATE DATABASE IF NOT EXISTS klinik_hewan
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE klinik_hewan;

CREATE TABLE IF NOT EXISTS staff (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(50) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  full_name VARCHAR(100) NOT NULL,
  role VARCHAR(30) NOT NULL DEFAULT 'staff',
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS owners (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(100) NOT NULL,
  phone VARCHAR(30) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_owner_phone (phone),
  UNIQUE KEY uq_owner_phone_name (phone, full_name)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS pets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  owner_id INT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  species VARCHAR(50) NOT NULL,
  breed VARCHAR(100) NULL,
  age_value DECIMAL(6,2) NULL,
  age_unit ENUM('hari','bulan','tahun') NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_pets_owner FOREIGN KEY (owner_id) REFERENCES owners(id),
  INDEX idx_pet_name (name)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS visits (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  pet_id INT UNSIGNED NOT NULL,
  complaint TEXT NOT NULL,
  ai_summary VARCHAR(500) NULL,
  urgency ENUM('rendah','sedang','darurat') NOT NULL DEFAULT 'rendah',
  urgency_source ENUM('ai','manual','fallback') NOT NULL DEFAULT 'manual',
  status ENUM('menunggu','diperiksa','selesai','batal') NOT NULL DEFAULT 'menunggu',
  queue_number INT UNSIGNED NULL,
  cancel_reason VARCHAR(255) NULL,
  visit_date DATETIME NOT NULL,
  created_by INT UNSIGNED NULL,
  updated_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_visits_pet FOREIGN KEY (pet_id) REFERENCES pets(id),
  CONSTRAINT fk_visits_creator FOREIGN KEY (created_by) REFERENCES staff(id),
  CONSTRAINT fk_visits_updater FOREIGN KEY (updated_by) REFERENCES staff(id),
  INDEX idx_visit_status (status),
  INDEX idx_visit_urgency_status (urgency, status),
  INDEX idx_visit_date (visit_date)
) ENGINE=InnoDB;

