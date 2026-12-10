-- Texts the administrator writes: How-to guides (slug is NULL) and the About us page (slug 'about'), in both languages
CREATE TABLE IF NOT EXISTS content_pages (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug VARCHAR(40) NULL,
  title_ru VARCHAR(255) NOT NULL DEFAULT '',
  title_en VARCHAR(255) NOT NULL DEFAULT '',
  body_ru MEDIUMTEXT NOT NULL,
  body_en MEDIUMTEXT NOT NULL,
  position INT NOT NULL DEFAULT 0,
  status ENUM('published','draft') NOT NULL DEFAULT 'published',
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_content_slug (slug)
) ENGINE=InnoDB;
