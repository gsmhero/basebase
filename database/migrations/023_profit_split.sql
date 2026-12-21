-- Profit split: Goodwill % and Support % of the Profit (Public Price - Selling Price), set per product; paid out to Sysfera hub wallets.
ALTER TABLE products ADD COLUMN goodwill_pct DECIMAL(5,2) NOT NULL DEFAULT 0, ADD COLUMN support_pct DECIMAL(5,2) NOT NULL DEFAULT 0, ADD COLUMN support_user VARCHAR(220) NULL, ADD COLUMN support_title VARCHAR(190) NULL, ADD COLUMN support_desc VARCHAR(1000) NULL;

ALTER TABLE order_items ADD COLUMN goodwill_fee DECIMAL(10,2) NOT NULL DEFAULT 0, ADD COLUMN support_fee DECIMAL(10,2) NOT NULL DEFAULT 0, ADD COLUMN support_user VARCHAR(220) NULL;

-- Legs waiting to be sent to the Sysfera hub (outbox, retried with back-off); ref is unique so a leg is made once
CREATE TABLE IF NOT EXISTS hub_credits (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ref VARCHAR(80) NOT NULL UNIQUE,
  sid VARCHAR(220) NOT NULL,
  wallet VARCHAR(12) NOT NULL,
  cents BIGINT NOT NULL,
  note VARCHAR(255) NOT NULL DEFAULT '',
  status ENUM('pending','sent','failed','cancelled') NOT NULL DEFAULT 'pending',
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  next_try INT UNSIGNED NOT NULL DEFAULT 0,
  last_error VARCHAR(60) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_due (status, next_try)
) ENGINE=InnoDB;
