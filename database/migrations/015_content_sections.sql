-- The administrator's lists: How-to guides and FAQ items share content_pages and differ by section
ALTER TABLE content_pages ADD COLUMN section VARCHAR(10) NOT NULL DEFAULT 'howto';
