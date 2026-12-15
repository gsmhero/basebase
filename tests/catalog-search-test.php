<?php
declare(strict_types=1);
/** Catalog list: capped count, LIKE fallback when the FULLTEXT index is missing, word query, windowed pager. Run: php tests/catalog-search-test.php (needs pdo_sqlite and mbstring) */
if (!extension_loaded('pdo_sqlite') || !extension_loaded('mbstring')) { echo "Needs pdo_sqlite and mbstring\n"; exit(1); }
define('ROOT', dirname(__DIR__));
function db(): PDO { static $p; return $p ??= new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]); }
require ROOT . '/src/helpers.php';
$n = 0; $fail = 0; function ok(bool $c, string $m): void { global $n, $fail; $n++; if (!$c) { $fail++; echo "  FAIL $m\n"; } else echo "  ok   $m\n"; }
q('CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT)'); q("INSERT INTO categories VALUES (1, 'Skin')");
q('CREATE TABLE products (id INTEGER PRIMARY KEY, category_id INT, title TEXT, short_desc TEXT, sku TEXT, status TEXT, price REAL, views INT)');
db()->beginTransaction();
for ($i = 1; $i <= 2500; $i++) q('INSERT INTO products (category_id, title, short_desc, sku, status, price, views) VALUES (1,?,?,?,?,?,?)', [$i % 10 === 0 ? "Face cream $i" : "Item $i", 'desc', "SKU-$i", $i % 7 === 0 ? 'draft' : 'active', $i, 0]);
db()->commit();
$base = ["p.status='active'"];
[$t, $items, $more] = product_list($base, [], '', 'p.id DESC', 24, 1);
ok($t === 2000 && $more && count($items) === 24 && $items[0]['cat_name'] === 'Skin', 'a big list is counted up to 2000 and flagged as "more"');
[$t, $items, $more] = product_list($base, [], '', 'p.id DESC', 24, 9999);
ok(count($items) === 24 && $items[0]['id'] <= 2500, 'a page far beyond the end is clamped to the last page that is shown');
[$t, $items, $more] = product_list($base, [], 'cream', 'p.id DESC', 24, 1);
ok($t === 215 && !$more && count($items) === 24 && str_contains($items[0]['title'], 'Face cream'), 'search falls back to LIKE where FULLTEXT does not exist (here: SQLite)');
[$t] = product_list($base, [], 'ream 2', 'p.id DESC', 24, 1);
ok($t > 0, 'a word taken from the middle still matches through the fallback');
[$t, $items] = product_list($base, [], 'nothing-here', 'p.id DESC', 24, 1);
ok($t === 0 && $items === [], 'no match gives an empty list');
[$t] = product_list([...$base, 'p.price <= ?'], [100], '', 'p.price ASC', 24, 1);
ok($t === 86, 'other filters keep their values in order');
ok(fulltext_query('Face  Cream!') === '+face* +cream*' && fulltext_query('крем для лица') === '+крем* +для* +лица*' && fulltext_query('крем на лице') === null && fulltext_query('ab cream') === null && fulltext_query('   ') === null && fulltext_query('a b c d e f g h i') === null, 'the word query: prefixes, Russian, too short or too many words go to LIKE');
$p = pager(2000, 24, 40, ['q' => 'x']);
ok(substr_count($p, '<a ') < 12 && str_contains($p, '>1<') && str_contains($p, '>84<') && str_contains($p, '>40<') && str_contains($p, '…') && pager(30, 24, 1) !== '' && pager(5, 24, 1) === '', 'the pager shows first, last and the pages around the current one');
echo $fail ? "$fail of $n checks failed\n" : "$n checks. All good\n"; exit($fail ? 1 : 0);
