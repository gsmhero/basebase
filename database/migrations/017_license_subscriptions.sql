-- License keys can be a one-time payment or a subscription renewed each month or year
ALTER TABLE products
  ADD COLUMN license_term ENUM('once','month','year') NOT NULL DEFAULT 'once';

ALTER TABLE license_keys
  ADD COLUMN license_term ENUM('once','month','year') NOT NULL DEFAULT 'once',
  ADD COLUMN expires_at DATETIME NULL;

-- license_term is what was bought; a renewal item points at the key it extends
ALTER TABLE order_items
  ADD COLUMN license_term VARCHAR(5) NULL,
  ADD COLUMN renew_key_id INT UNSIGNED NULL,
  ADD COLUMN renewed_at DATETIME NULL;
