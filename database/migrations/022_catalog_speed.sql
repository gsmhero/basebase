-- the catalog filters by status and sorts by id, price or views: with these indexes a page needs no scan of the table
ALTER TABLE products ADD KEY products_status_id (status, id), ADD KEY products_status_cat_id (status, category_id, id), ADD KEY products_status_price (status, price), ADD KEY products_status_views (status, views);
-- optional: word search; where the database cannot build it, the catalog keeps searching with LIKE
ALTER TABLE products ADD FULLTEXT KEY products_ft (title, short_desc, sku);
