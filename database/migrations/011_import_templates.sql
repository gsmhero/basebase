CREATE TABLE IF NOT EXISTS import_templates (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  vendor_id INT UNSIGNED NOT NULL,
  name VARCHAR(190) NOT NULL,
  signature CHAR(40) NOT NULL,
  mapping MEDIUMTEXT NOT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_import_tpl (vendor_id, signature),
  FOREIGN KEY (vendor_id) REFERENCES vendors(id) ON DELETE CASCADE
) ENGINE=InnoDB;

ALTER TABLE products ADD KEY idx_products_vendor_sku (vendor_id, sku);
