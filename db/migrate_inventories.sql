-- Run once against the existing Railway MySQL database before deploying the
-- multi-inventory application changes. Take a database backup first.

CREATE TABLE IF NOT EXISTS inventories (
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

INSERT INTO inventories (name, inventory_type, status, starts_at, created_by)
SELECT 'Legacy Inventory - September 2026', 'physical', 'active', CURDATE(), id
FROM users WHERE login='admin'
  AND NOT EXISTS (SELECT 1 FROM inventories);

SET @legacy_inventory_id = (SELECT id FROM inventories ORDER BY id LIMIT 1);

ALTER TABLE inventory_labels ADD COLUMN inventory_id INT NULL AFTER id;
UPDATE inventory_labels SET inventory_id=@legacy_inventory_id WHERE inventory_id IS NULL;
ALTER TABLE inventory_labels MODIFY inventory_id INT NOT NULL;
ALTER TABLE inventory_labels DROP INDEX label_id;
ALTER TABLE inventory_labels ADD CONSTRAINT fk_labels_inventory
    FOREIGN KEY (inventory_id) REFERENCES inventories(id);
ALTER TABLE inventory_labels ADD UNIQUE KEY uq_inventory_label (inventory_id, label_id);

ALTER TABLE inventory_records ADD COLUMN inventory_id INT NULL AFTER id;
UPDATE inventory_records SET inventory_id=@legacy_inventory_id WHERE inventory_id IS NULL;
ALTER TABLE inventory_records MODIFY inventory_id INT NOT NULL;
ALTER TABLE inventory_records DROP INDEX label_id;
ALTER TABLE inventory_records ADD CONSTRAINT fk_records_inventory
    FOREIGN KEY (inventory_id) REFERENCES inventories(id);
ALTER TABLE inventory_records ADD UNIQUE KEY uq_inventory_record_label (inventory_id, label_id);