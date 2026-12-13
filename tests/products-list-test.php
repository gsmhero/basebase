<?php
declare(strict_types=1);
/**
 * My products list: the filter bar, the card / list switch and the data the browser filters by.
 * The real page file is run against a temporary in-memory SQLite database.
 * Run:  php tests/products-list-test.php   (needs pdo_sqlite and mbstring)
 */
if (!extension_loaded('pdo_sqlite') || !extension_loaded('mbstring')) { echo "Needs pdo_sqlite and mbstring\n"; exit(1); }
define('ROOT', dirname(__DIR__));
function db(): PDO { static $p; return $p ??= new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]); }
require ROOT . '/src/helpers.php';
require ROOT . '/src/i18n.php';
require ROOT . '/src/content.php';

foreach ([
    'CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, name TEXT, role TEXT, owner_id INT, perms TEXT, lang TEXT)',
    'CREATE TABLE vendors (id INTEGER PRIMARY KEY, user_id INT, slug TEXT, shop_name TEXT, avatar TEXT, commission_pct REAL)',
    'CREATE TABLE notifications (id INTEGER PRIMARY KEY, user_id INT, is_read INT)',
    'CREATE TABLE messages (id INTEGER PRIMARY KEY, to_id INT, is_read INT)',
    'CREATE TABLE cart_items (user_id INT, qty INT)',
    'CREATE TABLE wishlist (user_id INT, product_id INT)',
    'CREATE TABLE collection_items (product_id INT)',
    'CREATE TABLE categories (id INTEGER PRIMARY KEY, parent_id INT, name TEXT, position INT)',
    'CREATE TABLE products (id INTEGER PRIMARY KEY, vendor_id INT, category_id INT, title TEXT, sku TEXT, status TEXT, image TEXT, price REAL, promo_price REAL, stock INT, is_digital INT DEFAULT 0)',
    "INSERT INTO users (id, email, name, role) VALUES (1, 's@x', 'Supp', 'supplier')",
    "INSERT INTO vendors (id, user_id, slug, shop_name) VALUES (7, 1, 's', 'Supp')",
    "INSERT INTO categories (id, name, position) VALUES (1, 'Skin care', 1), (2, 'Lips', 2), (3, 'Not used', 3)",
    "INSERT INTO products (id, vendor_id, category_id, title, sku, status, image, price, promo_price, stock) VALUES (1, 7, 2, 'Lip mask \"Zozu\"', 'ZZ-1', 'active', '', 145, NULL, 0), (2, 7, 1, 'Nose mask', NULL, 'draft', '', 250, NULL, 3), (3, 7, NULL, 'Old one', NULL, 'archived', '', 1, NULL, 0), (4, 8, 3, 'Someone else', NULL, 'active', '', 1, NULL, 0)",
] as $sql) q($sql);

$fail = 0; $n = 0;
function ok($cond, string $what): void { global $fail, $n; $n++; if (!$cond) { $fail++; echo "FAIL: $what\n"; } }

$_SESSION = ['uid' => 1, 'csrf' => 'tok'];
$_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['REQUEST_URI'] = '/cabinet/products';
$seg = ['cabinet', 'products'];
set_lang('en');
register_shutdown_function(function () {
    global $fail, $n;
    $html = (string)ob_get_clean();
    ok(str_contains($html, 'data-q') && str_contains($html, 'data-view="cards"') && str_contains($html, 'data-view="list"'), 'search and the view switch are there');
    ok(substr_count($html, '<article class="pcard"') === 2, 'only my products that are not archived are listed');
    ok(str_contains($html, 'data-text="Lip mask &quot;Zozu&quot; ZZ-1" data-cat="2" data-status="active"'), 'each card carries what the filters use, escaped');
    preg_match('~<select data-cat>(.*?)</select>~s', $html, $c);
    ok(substr_count($c[1] ?? '', '<option') === 3 && strpos($c[1], 'Lips') < strpos($c[1], 'Skin care') && !str_contains($c[1], 'Not used'), 'only categories in use are offered, by name');
    preg_match('~<select data-status>(.*?)</select>~s', $html, $s);
    ok(str_contains($s[1] ?? '', 'value="active"') && str_contains($s[1] ?? '', 'value="draft"') && !str_contains($s[1] ?? '', 'archived'), 'statuses in the list are offered');
    echo $fail ? "$fail of $n checks failed\n" : "$n checks. All good\n";
    exit($fail ? 1 : 0);
});
ob_start();
require ROOT . '/src/pages/cabinet/products.php';
