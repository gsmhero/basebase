-- Digital products: software sold by link, with license keys issued by basebase
INSERT IGNORE INTO categories (id, parent_id, name, slug) VALUES (7, NULL, 'Digital Products', 'digital-products');

ALTER TABLE products
  ADD COLUMN is_digital TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN download_url VARCHAR(1000) NULL,
  ADD COLUMN key_mode ENUM('auto','pool') NOT NULL DEFAULT 'auto',
  ADD COLUMN max_devices INT NOT NULL DEFAULT 2;

-- One key pair per product: the public key goes into the seller's program, the private one never leaves the server
CREATE TABLE product_signing (
  product_id INT UNSIGNED PRIMARY KEY,
  public_pem TEXT NOT NULL,
  private_pem TEXT NOT NULL
) ENGINE=InnoDB;

-- Keys: generated at sale ('auto') or imported by the seller and waiting to be sold ('pool')
CREATE TABLE license_keys (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id INT UNSIGNED NOT NULL,
  code VARCHAR(190) NOT NULL,
  source ENUM('auto','pool') NOT NULL DEFAULT 'auto',
  is_test TINYINT(1) NOT NULL DEFAULT 0,
  order_item_id INT UNSIGNED NULL,
  revoked TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  issued_at DATETIME NULL,
  UNIQUE KEY license_code (product_id, code),
  KEY license_item (order_item_id)
) ENGINE=InnoDB;

CREATE TABLE license_activations (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  license_id INT UNSIGNED NOT NULL,
  device_id VARCHAR(190) NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY activation_device (license_id, device_id)
) ENGINE=InnoDB;
