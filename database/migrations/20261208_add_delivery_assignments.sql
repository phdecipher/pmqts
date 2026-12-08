SET @exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_inventory' AND COLUMN_NAME = 'delivery_personnel_id');
SET @ddl = IF(@exists = 0, 'ALTER TABLE tbl_inventory ADD COLUMN delivery_personnel_id INT UNSIGNED NULL', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_inventory' AND CONSTRAINT_NAME = 'fk_inventory_delivery_personnel');
SET @ddl = IF(@exists = 0, 'ALTER TABLE tbl_inventory ADD CONSTRAINT fk_inventory_delivery_personnel FOREIGN KEY (delivery_personnel_id) REFERENCES tbl_users (id) ON UPDATE CASCADE ON DELETE SET NULL', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_requisition_items' AND COLUMN_NAME = 'fulfilled_at');
SET @ddl = IF(@exists = 0, 'ALTER TABLE tbl_requisition_items ADD COLUMN fulfilled_at DATETIME NULL', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_requisition_items' AND COLUMN_NAME = 'fulfilled_by');
SET @ddl = IF(@exists = 0, 'ALTER TABLE tbl_requisition_items ADD COLUMN fulfilled_by INT UNSIGNED NULL', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_requisition_items' AND CONSTRAINT_NAME = 'fk_requisition_items_fulfiller');
SET @ddl = IF(@exists = 0, 'ALTER TABLE tbl_requisition_items ADD CONSTRAINT fk_requisition_items_fulfiller FOREIGN KEY (fulfilled_by) REFERENCES tbl_users (id) ON UPDATE CASCADE ON DELETE SET NULL', 'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

UPDATE tbl_requisition_items ri INNER JOIN tbl_requisitions r ON r.id = ri.requisition_id
SET ri.fulfilled_at = COALESCE(r.fulfilled_at, r.returned_at, r.created_at),
    ri.fulfilled_by = r.fulfilled_by
WHERE r.status IN ('Fulfilled', 'Returned') AND ri.fulfilled_at IS NULL;
