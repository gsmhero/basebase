<?php
// The marketplace's category list: editing it (Admin → Categories) and matching what partner sites send.
// Names change, ids do not: a renamed category keeps its old names as aliases, and a deleted id is remembered
// (with where its products went) and never given out again.

/** The category a product belongs in, from an id and/or a name (current or former, either language). */
function category_resolve(int $id, string $name = ''): ?int {
    if ($id > 0) {
        if (val('SELECT 1 FROM categories WHERE id = ?', [$id])) return $id;
        $moved = (int)val('SELECT moved_to FROM category_gone WHERE id = ?', [$id]);
        if ($moved) return $moved;
    }
    $key = mb_strtolower(trim($name));
    if ($key === '') return null;
    $hit = null;
    foreach (rows('SELECT id, parent_id, name, name_ru FROM categories') as $c)
        if (mb_strtolower((string)$c['name']) === $key || mb_strtolower((string)$c['name_ru']) === $key) if ($hit === null || $c['parent_id']) $hit = (int)$c['id'];
    return $hit ?? ((int)val('SELECT a.category_id FROM category_aliases a JOIN categories c ON c.id = a.category_id WHERE a.alias = ?', [$key]) ?: null);
}

/** Add ($id = 0) or change a category. @return ?string what is wrong (an English string for t()), null when saved */
function category_save(int $id, array $in): ?string {
    $old = $id ? row('SELECT * FROM categories WHERE id = ?', [$id]) : null;
    if ($id && !$old) return N_('Category not found.');
    $name = mb_substr(trim((string)($in['name'] ?? '')), 0, 120);
    $ru = mb_substr(trim((string)($in['name_ru'] ?? '')), 0, 120);
    $parent = (int)($in['parent_id'] ?? 0);
    $position = max(0, min(9999, (int)($in['position'] ?? 0)));
    $hidden = empty($in['hidden']) ? 0 : 1;
    if ($name === '') return N_('Enter the category name in English.');

    $mine = array_values(array_filter([mb_strtolower($name), mb_strtolower($ru)], fn($s) => $s !== ''));
    foreach (rows('SELECT name, name_ru FROM categories WHERE id <> ?', [$id]) as $c)
        if (array_intersect($mine, [mb_strtolower((string)$c['name']), mb_strtolower((string)$c['name_ru'])])) return N_('Another category already has this name.');

    if ($old && $old['slug'] === 'digital-products' && ($parent || $hidden)) return N_('The Digital Products category cannot be moved, hidden or deleted.');
    if ($parent) {
        $p = row('SELECT * FROM categories WHERE id = ?', [$parent]);
        if (!$p || $p['parent_id'] || $parent === $id) return N_('Choose a top-level category as the parent.');
        if ($id && val('SELECT 1 FROM categories WHERE parent_id = ? LIMIT 1', [$id])) return N_('A category with subcategories cannot go under another one.');
    }

    if (!$old) {
        $id = 1 + max((int)val('SELECT MAX(id) FROM categories'), (int)val('SELECT MAX(id) FROM category_gone'));
        $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-') ?: 'category';
        if (val('SELECT 1 FROM categories WHERE slug = ?', [$slug])) $slug .= '-' . $id;
        q('INSERT INTO categories (id, parent_id, name, name_ru, slug, position, hidden) VALUES (?,?,?,?,?,?,?)', [$id, $parent ?: null, $name, $ru ?: null, mb_substr($slug, 0, 120), $position, $hidden]);
    } else {
        q('UPDATE categories SET parent_id = ?, name = ?, name_ru = ?, position = ?, hidden = ? WHERE id = ?', [$parent ?: null, $name, $ru ?: null, $position, $hidden, $id]);
        foreach ([(string)$old['name'], (string)$old['name_ru']] as $was)   // sites that still send the old name keep matching
            if ($was !== '' && !in_array(mb_strtolower($was), $mine, true)) q('REPLACE INTO category_aliases (alias, category_id) VALUES (?, ?)', [mb_strtolower($was), $id]);
    }
    foreach ($mine as $s) q('DELETE FROM category_aliases WHERE alias = ?', [$s]);
    return null;
}

/** Delete a category; its products go to $moveTo. @return ?string what is wrong, null when deleted */
function category_delete(int $id, int $moveTo = 0): ?string {
    $c = row('SELECT * FROM categories WHERE id = ?', [$id]);
    if (!$c) return N_('Category not found.');
    if ($c['slug'] === 'digital-products') return N_('The Digital Products category cannot be moved, hidden or deleted.');
    if (val('SELECT 1 FROM categories WHERE parent_id = ? LIMIT 1', [$id])) return N_('Move or delete its subcategories first.');
    if ($moveTo && ($moveTo === $id || !val('SELECT 1 FROM categories WHERE id = ?', [$moveTo]))) return N_('Choose where to move its products.');
    if (!$moveTo && val('SELECT 1 FROM products WHERE category_id = ? LIMIT 1', [$id])) return N_('Choose where to move its products.');

    db()->beginTransaction();
    try {
        if ($moveTo) {
            q('UPDATE products SET category_id = ? WHERE category_id = ?', [$moveTo, $id]);
            q('UPDATE category_aliases SET category_id = ? WHERE category_id = ?', [$moveTo, $id]);
            foreach ([(string)$c['name'], (string)$c['name_ru']] as $was) if ($was !== '') q('REPLACE INTO category_aliases (alias, category_id) VALUES (?, ?)', [mb_strtolower($was), $moveTo]);
        } else q('DELETE FROM category_aliases WHERE category_id = ?', [$id]);
        q('UPDATE category_gone SET moved_to = ? WHERE moved_to = ?', [$moveTo ?: null, $id]);
        q('REPLACE INTO category_gone (id, moved_to) VALUES (?, ?)', [$id, $moveTo ?: null]);
        q('DELETE FROM categories WHERE id = ?', [$id]);
        db()->commit();
    } catch (Throwable $e) { db()->rollBack(); throw $e; }
    return null;
}
