<?php
declare(strict_types=1);
/**
 * Category editor and partner matching, run against in-memory SQLite copies of the tables.
 * Run:  php tests/categories-test.php   (needs pdo_sqlite and mbstring)
 */
if (!extension_loaded('pdo_sqlite') || !extension_loaded('mbstring')) { echo "Needs pdo_sqlite and mbstring\n"; exit(1); }

function db(): PDO { static $p; return $p ??= new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]); }
function q(string $sql, array $p = []): PDOStatement { $s = db()->prepare($sql); $s->execute($p); return $s; }
function row(string $sql, array $p = []): ?array { return q($sql, $p)->fetch() ?: null; }
function rows(string $sql, array $p = []): array { return q($sql, $p)->fetchAll(); }
function val(string $sql, array $p = []) { $r = q($sql, $p)->fetch(PDO::FETCH_NUM); return $r ? $r[0] : null; }
function N_(string $s): string { return $s; }
require __DIR__ . '/../src/categories.php';

$fail = 0; $n = 0;
function ok($cond, string $what): void { global $fail, $n; $n++; if (!$cond) { $fail++; echo "FAIL: $what\n"; } }
function cat(int $id): ?array { return row('SELECT * FROM categories WHERE id = ?', [$id]); }

q('CREATE TABLE categories (id INTEGER PRIMARY KEY, parent_id INT, name TEXT, name_ru TEXT, slug TEXT UNIQUE, position INT DEFAULT 0, hidden INT DEFAULT 0)');
q('CREATE TABLE category_aliases (alias TEXT PRIMARY KEY, category_id INT)');
q('CREATE TABLE category_gone (id INTEGER PRIMARY KEY, moved_to INT)');
q('CREATE TABLE products (id INTEGER PRIMARY KEY, category_id INT)');
q("INSERT INTO categories (id, parent_id, name, name_ru, slug) VALUES (1,NULL,'Cosmetics','Косметика','cosmetics'), (7,NULL,'Digital Products','Цифровые товары','digital-products'), (11,1,'Skin care','Уход за кожей','skin-care'), (31,NULL,'Kitchen','Кухня','kitchen')");

ok(category_resolve(11) === 11 && category_resolve(0, 'skin CARE') === 11 && category_resolve(0, 'УХОД ЗА КОЖЕЙ') === 11, 'found by id and by either name, any case');
ok(category_resolve(999, 'Kitchen') === 31 && category_resolve(0, 'Nothing') === null && category_resolve(0) === null, 'an unknown id falls back to the name');

ok(category_save(11, ['name' => 'Face care', 'name_ru' => 'Уход за лицом', 'parent_id' => 1, 'position' => 2]) === null && cat(11)['name'] === 'Face care' && (int)cat(11)['position'] === 2, 'renamed');
ok(category_resolve(0, 'Skin care') === 11 && category_resolve(0, 'Уход за кожей') === 11, 'former names still match');
ok(category_save(31, ['name' => 'Skin care', 'name_ru' => 'Кухня']) === null && category_resolve(0, 'Skin care') === 31, 'a current name beats a former one');
ok(category_save(31, ['name' => 'Kitchen', 'name_ru' => 'Кухня']) === null && category_resolve(0, 'Kitchen') === 31 && category_resolve(0, 'Skin care') === 31, 'renaming back');

ok(category_save(0, ['name' => ' ']) !== null && category_save(0, ['name' => 'kitchen']) !== null && category_save(0, ['name' => 'Pots', 'name_ru' => 'кухня']) !== null, 'empty and taken names are refused');
ok(category_save(0, ['name' => 'Garden', 'name_ru' => 'Сад']) === null && category_resolve(0, 'Сад') === (int)val("SELECT id FROM categories WHERE slug = 'garden'"), 'added');
$garden = (int)val("SELECT id FROM categories WHERE slug = 'garden'");
ok($garden === 32 && category_save($garden, ['name' => 'Garden', 'parent_id' => $garden]) !== null, 'new id is the next free one; not its own parent');
ok(category_save(1, ['name' => 'Cosmetics', 'parent_id' => 31]) !== null && category_save($garden, ['name' => 'Garden', 'parent_id' => 11]) !== null, 'two levels only');
ok(category_save(7, ['name' => 'Software', 'hidden' => 1]) !== null && category_save(7, ['name' => 'Software', 'parent_id' => 31]) !== null && category_save(7, ['name' => 'Software']) === null && cat(7)['slug'] === 'digital-products', 'Digital Products: rename only');
ok(category_delete(7) !== null && category_delete(1) !== null, 'Digital Products and a parent of others are not deleted');

q('INSERT INTO products VALUES (1, ?), (2, 11)', [$garden]);
ok(category_delete($garden) !== null && category_delete($garden, $garden) !== null && category_delete($garden, 999) !== null && cat($garden) !== null, 'with products it needs a place to move them');
ok(category_delete($garden, 31) === null && cat($garden) === null && (int)val('SELECT category_id FROM products WHERE id = 1') === 31, 'products moved');
ok(category_resolve($garden) === 31 && category_resolve(0, 'Garden') === 31, 'the deleted id and name follow the products');
ok(category_save(0, ['name' => 'Tools']) === null && (int)val("SELECT id FROM categories WHERE slug = 'tools'") === 33, 'a deleted id is never given out again');
ok(category_delete(31, 33) === null && category_resolve($garden) === 33 && category_resolve(31) === 33, 'moves are followed twice');
ok(category_delete(11, 1) === null && category_resolve(11) === 1 && category_resolve(0, 'Skin care') === 33, 'aliases move with the products');

echo $fail ? "$fail of $n FAILED\n" : "All $n checks passed\n";
exit($fail ? 1 : 0);
