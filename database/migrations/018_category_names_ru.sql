ALTER TABLE categories ADD COLUMN name_ru VARCHAR(120) NULL;
UPDATE categories SET name_ru = CASE slug
  WHEN 'cosmetics' THEN 'Косметика' WHEN 'electronics' THEN 'Электроника' WHEN 'home' THEN 'Дом и быт'
  WHEN 'fashion' THEN 'Мода' WHEN 'kids' THEN 'Детские товары' WHEN 'sport' THEN 'Спорт и отдых'
  WHEN 'skin-care' THEN 'Уход за кожей' WHEN 'makeup' THEN 'Макияж' WHEN 'hair-care' THEN 'Уход за волосами'
  WHEN 'audio' THEN 'Аудиотехника' WHEN 'gadgets' THEN 'Умные гаджеты' WHEN 'e-accessories' THEN 'Аксессуары'
  WHEN 'kitchen' THEN 'Кухня' WHEN 'decor' THEN 'Декор' WHEN 'textile' THEN 'Текстиль'
  WHEN 'women' THEN 'Женщинам' WHEN 'men' THEN 'Мужчинам' WHEN 'bags' THEN 'Сумки'
  WHEN 'toys' THEN 'Игрушки' WHEN 'baby' THEN 'Уход за малышом'
  WHEN 'fitness' THEN 'Фитнес' WHEN 'travel' THEN 'Путешествия'
  WHEN 'digital-products' THEN 'Цифровые товары'
  ELSE name_ru END;
