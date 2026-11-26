-- Blog sync with partner sites: last edit time, the partner's own post number and the address of the downloaded cover
ALTER TABLE posts
  ADD COLUMN updated_at TIMESTAMP NULL DEFAULT NULL,
  ADD COLUMN external_id VARCHAR(80) NULL,
  ADD COLUMN ext_cover_hash CHAR(32) NULL,
  ADD UNIQUE KEY posts_ext (vendor_id, external_id);
