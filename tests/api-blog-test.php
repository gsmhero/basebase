<?php
declare(strict_types=1);
/**
 * Partner API: blog and sets, run against an in-memory SQLite copy of the tables.
 * Run:  php tests/api-blog-test.php   (needs pdo_sqlite and mbstring)
 */
if (!extension_loaded('pdo_sqlite') || !extension_loaded('mbstring')) { echo "Needs pdo_sqlite and mbstring\n"; exit(1); }

function db(): PDO { static $p; return $p ??= new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]); }
function q(string $sql, array $p = []): PDOStatement { $s = db()->prepare($sql); $s->execute($p); return $s; }
function rows(string $sql, array $p = []): array { return q($sql, $p)->fetchAll(); }
function row(string $sql, array $p = []): ?array { return q($sql, $p)->fetch() ?: null; }
function val(string $sql, array $p = []) { $r = q($sql, $p)->fetch(PDO::FETCH_NUM); return $r ? $r[0] : null; }
function site_url(): string { return 'https://www.basebase.ru'; }
const SET_SUM_SQL = '(SELECT COALESCE(SUM(p.price * si.qty),0) FROM set_items si JOIN products p ON p.id = si.product_id WHERE si.set_id = s.id)';
require __DIR__ . '/../src/api_blog.php';

$fail = 0; $n = 0;
function ok($cond, string $what): void { global $fail, $n; $n++; if (!$cond) { $fail++; echo "FAIL: $what\n"; } }

foreach ([
    'CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, vendor_id INT, title TEXT, body TEXT, cover TEXT, status TEXT DEFAULT "published", views INT DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT, external_id TEXT, ext_cover_hash TEXT, UNIQUE (vendor_id, external_id))',
    'CREATE TABLE post_items (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INT, kind TEXT, ref INT, label TEXT, pos INT DEFAULT 0)',
    'CREATE TABLE products (id INTEGER PRIMARY KEY, vendor_id INT, price REAL, status TEXT)',
    'CREATE TABLE collection_items (vendor_id INT, product_id INT)',
    'CREATE TABLE product_sets (id INTEGER PRIMARY KEY, vendor_id INT, title TEXT)',
    'CREATE TABLE set_items (set_id INT, product_id INT, qty INT)',
    "INSERT INTO products VALUES (1,10,100,'active'), (2,10,50,'draft'), (3,20,70,'active'), (4,20,30,'active')",
    'INSERT INTO collection_items VALUES (10,3)',
    "INSERT INTO product_sets VALUES (5,10,'Routine'), (6,20,'Other')",
    'INSERT INTO set_items VALUES (5,1,2), (5,3,1)',
] as $sql) q($sql);

$fetched = [];
$fetch = function (string $url) use (&$fetched): ?string { $fetched[] = $url; return str_contains($url, 'broken') ? null : '/uploads/c' . count($fetched) . '.jpg'; };
$call = fn(string $m, string $id = '', array $in = [], string $res = 'posts', int $vid = 10) => api_blog($vid, $m, $res, $id, $in, $fetch);

/* create */
ok($call('POST', '', ['title' => 'T'])[0] === 422, 'create needs external_id');
ok($call('POST', '', ['external_id' => 'sf-a-1', 'title' => '  '])[0] === 422, 'create needs a title');
$new = ['external_id' => 'sf-a-1', 'title' => 'Привет', 'body' => 'Текст', 'status' => 'published', 'products' => [3, 1, 1, 2, 4, 99], 'cover_url' => 'https://site.example/c/1.jpg'];
[$code, $a] = $call('POST', '', $new);
ok($code === 201 && $a['post_id'] === 1 && $a['url'] === 'https://www.basebase.ru/blog/1' && $a['updated_at'] !== '', 'create answers id, url, time');
[$code, $a2] = $call('POST', '', $new);
ok($code === 200 && $a2['post_id'] === 1 && (int)val('SELECT COUNT(*) FROM posts') === 1, 'create is idempotent by external_id');
ok(count($fetched) === 1, 'same cover address is not downloaded twice');

/* list */
[$code, $l] = $call('GET');
$p = $l['posts'][0];
ok($code === 200 && $l['complete'] === true && count($l['posts']) === 1, 'list is complete');
ok(array_column($p['products'], 'product_id') === [3, 1], 'only own or collected active products, in the order sent');
ok($p['title'] === 'Привет' && $p['external_id'] === 'sf-a-1' && $p['cover_url'] === 'https://www.basebase.ru/uploads/c1.jpg' && $p['updated_at'] === $a2['updated_at'],'list fields, absolute cover, same time format as the save answer');
ok($call('GET', '', [], 'posts', 20)[1]['posts'] === [], 'another shop does not see the post');

/* update */
q("INSERT INTO post_items (post_id, kind, ref, pos) VALUES (1, 'set', 5, 7)");
q("INSERT INTO post_items (post_id, kind, label, pos) VALUES (1, 'group', 'G', 8)");
q("UPDATE posts SET updated_at = '2020-01-01 00:00:00'");
[$code, $a] = $call('PUT', '1', ['title' => 'New', 'products' => [1]]);
$r = row('SELECT * FROM posts WHERE id = 1');
ok($code === 200 && $r['title'] === 'New' && $r['body'] === 'Текст' && $r['status'] === 'published' && $r['cover'] === '/uploads/c1.jpg', 'update keeps what is not sent');
ok(!str_starts_with($a['updated_at'], '2020'), 'update moves updated_at');
ok(array_column(rows('SELECT kind FROM post_items WHERE post_id = 1 ORDER BY pos'), 'kind') === ['product', 'set', 'group'], 'sets and groups stay attached after the products');
$call('PUT', '1', ['title' => 'New', 'cover_url' => 'https://site.example/broken.jpg']);
ok(val('SELECT cover FROM posts WHERE id = 1') === '/uploads/c1.jpg', 'failed download keeps the old cover');
$call('PUT', '1', ['title' => 'New', 'status' => 'draft', 'remove_cover' => true, 'products' => []]);
$r = row('SELECT * FROM posts WHERE id = 1');
ok($r['cover'] === null && $r['ext_cover_hash'] === null && $r['status'] === 'draft' && (int)val("SELECT COUNT(*) FROM post_items WHERE kind = 'product'") === 0, 'remove cover, draft, detach products');

/* posts written on Basebase */
q("INSERT INTO posts (vendor_id, title, created_at) VALUES (10, 'Cabinet', '2026-10-01 10:00:00')");
$p = $call('GET')[1]['posts'][0];
ok($p['external_id'] === null && $p['cover_url'] === null && $p['body'] === '' && str_starts_with($p['updated_at'], '2026-10-01'), 'never edited post reports its creation time');
$call('PUT', '2', ['title' => 'Cabinet', 'external_id' => 'sf-a-1']);
ok(val('SELECT external_id FROM posts WHERE id = 2') === null, 'a taken external_id is not given twice');
$call('PUT', '2', ['title' => 'Cabinet', 'external_id' => 'sf-a-2']);
ok(val('SELECT external_id FROM posts WHERE id = 2') === 'sf-a-2', 'a Basebase post learns the partner number');

/* limits, errors, delete */
$call('PUT', '2', ['title' => str_repeat('я', 300), 'body' => str_repeat('ю', 20005)]);
$r = row('SELECT * FROM posts WHERE id = 2');
ok(mb_strlen($r['title']) === 255 && mb_strlen($r['body']) === 20000, 'cabinet length limits');
$other = $call('PUT', '1', ['title' => 'x'], 'posts', 20);
ok($other[0] === 404 && $other[1]['message'] === 'Post not found.', 'another shop cannot change the post');
ok($call('DELETE', '1', [], 'posts', 20)[0] === 404 && (int)val('SELECT COUNT(*) FROM posts') === 2, 'another shop cannot delete the post');
[$code, $a] = $call('DELETE', '1');
ok($code === 200 && json_encode($a) === '{}' && (int)val('SELECT COUNT(*) FROM posts') === 1 && (int)val('SELECT COUNT(*) FROM post_items WHERE post_id = 1') === 0, 'delete removes the post and its attachments');
ok($call('DELETE', '1')[1]['message'] === 'Post not found.', 'second delete says Post not found');
ok($call('GET', 'abc')[1]['message'] === 'Unknown endpoint.' && $call('PATCH', '2')[0] === 405 && $call('DELETE')[0] === 405, 'unknown addresses and methods');

/* a cut list is not complete */
for ($i = 0; $i < API_POSTS_MAX; $i++) q("INSERT INTO posts (vendor_id, title) VALUES (10, 'n')");
$l = $call('GET')[1];
ok($l['complete'] === false && count($l['posts']) === API_POSTS_MAX, 'a long blog is cut and marked incomplete');

/* sets */
[$code, $s] = $call('GET', '', [], 'sets');
ok($code === 200 && $s['sets'] === [['set_id' => 5, 'title' => 'Routine', 'items' => 2, 'sum' => 270.0, 'url' => 'https://www.basebase.ru/set/5']], 'sets of the shop with item count and sum');
ok($call('POST', '', [], 'sets')[0] === 405, 'sets are read only');

echo $fail ? "\n$fail of $n FAILED\n" : "All good ($n checks)\n";
exit($fail ? 1 : 0);
