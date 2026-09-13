-- ============================================================
-- SUPRAJIT PLANT 6000 — PHYSICAL INVENTORY APPLICATION
-- Database Schema
-- ============================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- ------------------------------------------------------------
-- AREAS
-- ------------------------------------------------------------
CREATE TABLE areas (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    area_code   VARCHAR(20) NOT NULL UNIQUE,
    area_name   VARCHAR(100) NOT NULL,
    active      TINYINT(1) DEFAULT 1,
    created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

INSERT INTO areas (area_code, area_name) VALUES
('AREA_1','Area 1'),('AREA_2','Area 2'),('AREA_3','Area 3'),
('AREA_4','Area 4'),('AREA_5','Area 5'),('AREA_6','Area 6'),
('AREA_7','Area 7'),('AREA_8','Area 8'),('AREA_9','Area 9'),
('AREA_10','Area 10'),('AREA_11','Area 11');

-- ------------------------------------------------------------
-- USERS
-- ------------------------------------------------------------
CREATE TABLE users (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(100) NOT NULL,
    login       VARCHAR(50)  NOT NULL UNIQUE,
    password    VARCHAR(255) NOT NULL,
    role        ENUM('admin','user') DEFAULT 'user',
    active      TINYINT(1) DEFAULT 1,
    created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
    last_login  DATETIME NULL
) ENGINE=InnoDB;

-- Default admin (password: Admin@1234)
INSERT INTO users (name, login, password, role) VALUES
('Administrator','admin', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'admin');

-- ------------------------------------------------------------
-- USER AREA PERMISSIONS
-- ------------------------------------------------------------
CREATE TABLE user_area_permissions (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    user_id         INT NOT NULL,
    area_id         INT NOT NULL,
    can_data_entry  TINYINT(1) DEFAULT 0,
    can_control     TINYINT(1) DEFAULT 0,
    UNIQUE KEY uq_user_area (user_id, area_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (area_id) REFERENCES areas(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- PART NUMBER MASTER DATA
-- ------------------------------------------------------------
CREATE TABLE part_master (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    part_number VARCHAR(50) NOT NULL UNIQUE,
    description VARCHAR(255),
    unit        VARCHAR(20) NOT NULL DEFAULT 'PCS',
    allow_decimal TINYINT(1) DEFAULT 0,
    active      TINYINT(1) DEFAULT 1,
    created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- INVENTORIES / CYCLE COUNTS
-- ------------------------------------------------------------
CREATE TABLE inventories (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(120) NOT NULL,
    inventory_type ENUM('physical','cycle_count') NOT NULL DEFAULT 'physical',
    status      ENUM('draft','active','closed') NOT NULL DEFAULT 'draft',
    starts_at   DATE NULL,
    ends_at     DATE NULL,
    created_by  INT NOT NULL,
    created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
    closed_at   DATETIME NULL,
    FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- INVENTORY LABELS (pre-generated list per area)
-- ------------------------------------------------------------
CREATE TABLE inventory_labels (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    inventory_id INT NOT NULL,
    label_id    VARCHAR(20) NOT NULL,
    area_id     INT NOT NULL,
    FOREIGN KEY (inventory_id) REFERENCES inventories(id),
    FOREIGN KEY (area_id) REFERENCES areas(id),
    UNIQUE KEY uq_inventory_label (inventory_id, label_id)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- INVENTORY RECORDS
-- ------------------------------------------------------------
CREATE TABLE inventory_records (
    id                      INT AUTO_INCREMENT PRIMARY KEY,
    inventory_id            INT NOT NULL,
    label_id                VARCHAR(20) NOT NULL,
    area_id                 INT NOT NULL,
    part_master_id          INT NULL,
    part_number             VARCHAR(50) NOT NULL,
    quantity                DECIMAL(12,3) NOT NULL,
    unit                    VARCHAR(20) NOT NULL,
    observation             TEXT NULL,
    status                  ENUM('waiting_control','controlled','controlled_corrected') DEFAULT 'waiting_control',
    entered_by              INT NOT NULL,
    entered_at              DATETIME DEFAULT CURRENT_TIMESTAMP,
    controlled              TINYINT(1) DEFAULT 0,
    controlled_by           INT NULL,
    controlled_at           DATETIME NULL,
    corrected_during_control TINYINT(1) DEFAULT 0,
    created_at              DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at              DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (area_id)        REFERENCES areas(id),
    FOREIGN KEY (inventory_id)   REFERENCES inventories(id),
    FOREIGN KEY (part_master_id) REFERENCES part_master(id) ON DELETE SET NULL,
    FOREIGN KEY (entered_by)     REFERENCES users(id),
    FOREIGN KEY (controlled_by)  REFERENCES users(id)
    ,UNIQUE KEY uq_inventory_record_label (inventory_id, label_id)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- AUDIT LOG
-- ------------------------------------------------------------
CREATE TABLE audit_log (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    inventory_record_id INT NULL,
    label_id            VARCHAR(20) NULL,
    action              VARCHAR(50) NOT NULL,
    field_changed       VARCHAR(50) NULL,
    old_value           TEXT NULL,
    new_value           TEXT NULL,
    user_id             INT NOT NULL,
    ip_address          VARCHAR(45) NULL,
    timestamp           DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- SESSIONS
-- ------------------------------------------------------------
CREATE TABLE sessions (
    id          VARCHAR(128) PRIMARY KEY,
    user_id     INT NOT NULL,
    ip_address  VARCHAR(45),
    user_agent  TEXT,
    created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
    expires_at  DATETIME NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Indexes for performance
CREATE INDEX idx_inv_area     ON inventory_records(area_id);
CREATE INDEX idx_inv_status   ON inventory_records(status);
CREATE INDEX idx_inv_entered  ON inventory_records(entered_by);
CREATE INDEX idx_audit_record ON audit_log(inventory_record_id);
CREATE INDEX idx_audit_label  ON audit_log(label_id);
CREATE INDEX idx_part_pn      ON part_master(part_number);
CREATE INDEX idx_label_area   ON inventory_labels(area_id);
