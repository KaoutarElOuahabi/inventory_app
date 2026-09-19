-- ============================================================
-- Reset operational data for a fresh inventory setup
-- WARNING: This clears all master data, inventory data, labels,
-- audit history, permissions and active sessions.
-- It keeps the schema and user/area definitions intact.
-- ============================================================

SET FOREIGN_KEY_CHECKS = 0;

TRUNCATE TABLE audit_log;
TRUNCATE TABLE inventory_records;
TRUNCATE TABLE inventory_labels;
TRUNCATE TABLE inventories;
TRUNCATE TABLE user_area_permissions;
TRUNCATE TABLE part_master;
TRUNCATE TABLE sessions;

SET FOREIGN_KEY_CHECKS = 1;

-- Reset auto-increment counters after truncation
ALTER TABLE audit_log AUTO_INCREMENT = 1;
ALTER TABLE inventory_records AUTO_INCREMENT = 1;
ALTER TABLE inventory_labels AUTO_INCREMENT = 1;
ALTER TABLE inventories AUTO_INCREMENT = 1;
ALTER TABLE user_area_permissions AUTO_INCREMENT = 1;
ALTER TABLE part_master AUTO_INCREMENT = 1;

-- Optional: if you also want to remove all area definitions, uncomment the next line.
-- TRUNCATE TABLE areas;
-- ALTER TABLE areas AUTO_INCREMENT = 1;

-- Optional: if you also want to remove all user accounts, uncomment the next lines.
-- TRUNCATE TABLE users;
-- ALTER TABLE users AUTO_INCREMENT = 1;
