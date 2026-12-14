<?php
declare(strict_types=1);
/**
 * Partner API: renaming a seller's shop, run against an in-memory SQLite copy of the table.
 * Run:  php tests/api-shop-test.php   (needs pdo_sqlite and mbstring)
 */
if (!extension_loaded('pdo_sqlite') || !extension_loaded('mbstring')) { echo "Needs pdo_sqlite and mbstring\n"; exit(1); }

function db(): PDO { static $p; return $p ??= new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]); }
function q(string $sql, array $p = []): PDOStatement { $s = db()->prepare($sql); $s->execute($p); return $s; }
function val(string $sql, array $p = []) { $r = q($sql, $p)->fetch(PDO::FETCH_NUM); return $r ? $r[0] : null; }
require __DIR__ . '/../src/api_shop.php';

$fail = 0; $n = 0;
function ok($cond, string $what): void { global $fail, $n; $n++; if (!$cond) { $fail++; echo "FAIL: $what\n"; } }
function name(int $id): string { return (string)val('SELECT shop_name FROM vendors WHERE id = ?', [$id]); }

q('CREATE TABLE vendors (id INTEGER PRIMARY KEY, user_id INT, slug TEXT, shop_name TEXT)');
q("INSERT INTO vendors VALUES (10,1,'olga','Olga'), (20,2,'ivan','Ivan Store'), (30,3,'twin','Twin'), (40,4,'twin-2','Twin')");

[$code, $a] = api_rename_shop(10, ['shop_name' => '  Olga Flowers ']);
ok($code === 200 && $a['shop_name'] === 'Olga Flowers' && name(10) === 'Olga Flowers', 'renamed, trimmed');
ok((int)val('SELECT COUNT(*) FROM vendors') === 4 && val('SELECT slug FROM vendors WHERE id = 10') === 'olga', 'same shop, same address, no second shop');
ok(name(20) === 'Ivan Store', 'other shops untouched');
[$code, $a] = api_rename_shop(10, ['shop_name' => 'ivan store']);
ok($code === 409 && $a['error'] === 'name_taken' && name(10) === 'Olga Flowers', 'a taken name is refused, whatever the case');
ok(api_rename_shop(10, ['shop_name' => 'OLGA FLOWERS'])[0] === 200 && name(10) === 'OLGA FLOWERS', 'own name in another case');
ok(api_rename_shop(30, ['shop_name' => 'Twin'])[0] === 200, 'keeping a name that already had a twin is fine');
ok(api_rename_shop(10, ['shop_name' => ' '])[0] === 422 && api_rename_shop(10, ['shop_name' => ['x']])[0] === 422 && api_rename_shop(10, [])[0] === 422, 'empty or not a text');
ok(api_rename_shop(10, ['shop_name' => str_repeat('я', 300)])[0] === 200 && mb_strlen(name(10)) === 190, 'cut to 190 characters');

echo $fail ? "$fail of $n FAILED\n" : "All $n checks passed\n";
exit($fail ? 1 : 0);
