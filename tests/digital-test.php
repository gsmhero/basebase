<?php
declare(strict_types=1);
/**
 * Digital products: keys are released only after payment, test payments give test keys, imported keys run out,
 * and activation signs a license the seller's program can verify. Runs against an in-memory SQLite database.
 * Run:  php tests/digital-test.php   (needs pdo_sqlite, mbstring and openssl)
 */
if (!extension_loaded('pdo_sqlite') || !extension_loaded('mbstring') || !extension_loaded('openssl')) { echo "Needs pdo_sqlite, mbstring and openssl\n"; exit(1); }
define('ROOT', dirname(__DIR__));

/** SQLite stand-in for MySQL: the two bits of syntax it does not know are rewritten. */
class TestDb extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        return parent::prepare(str_replace(['INSERT IGNORE', ' FOR UPDATE'], ['INSERT OR IGNORE', ''], $query), $options);
    }
}
function db(): PDO { static $p; return $p ??= new TestDb('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]); }
function env(string $k, string $d = ''): string { return (string)($_ENV[$k] ?? $d); }
require ROOT . '/src/helpers.php';
require ROOT . '/src/i18n.php';
require ROOT . '/src/mail.php';
require ROOT . '/src/finance.php';
function emit_for_user(int $uid, string $event, array $data): void {}      // partner-site webhooks are not under test
function emit_for_vendor(int $vid, string $event, array $data): void {}
if (is_file($cnf = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf')) $_ENV['OPENSSL_CONF'] = $cnf;   // Windows builds need it
$_ENV['SITE_URL'] = 'https://basebase.ru';

foreach ([
    'CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, name TEXT, role TEXT, lang TEXT, agent_id INT)',
    'CREATE TABLE vendors (id INTEGER PRIMARY KEY, user_id INT)',
    'CREATE TABLE agents (id INTEGER PRIMARY KEY, user_id INT, agency_fee REAL, status TEXT, webhook_url TEXT, api_secret TEXT)',
    'CREATE TABLE settings (k TEXT, v TEXT)',
    'CREATE TABLE notifications (id INTEGER PRIMARY KEY, user_id INT, body TEXT, url TEXT)',
    'CREATE TABLE products (id INTEGER PRIMARY KEY, vendor_id INT, title TEXT, status TEXT, price REAL, promo_price REAL, stock INT, variants TEXT, is_dropship INT DEFAULT 0, external_id TEXT, is_digital INT DEFAULT 0, download_url TEXT, key_mode TEXT, max_devices INT, license_term TEXT DEFAULT \'once\')',
    'CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INT, total REAL, status TEXT, name TEXT, phone TEXT, address TEXT, delivery_method TEXT, payment_method TEXT, payment_status TEXT, notes TEXT)',
    "CREATE TABLE hub_credits (id INTEGER PRIMARY KEY AUTOINCREMENT, ref TEXT UNIQUE, sid TEXT, wallet TEXT, cents INT, note TEXT DEFAULT '', status TEXT DEFAULT 'pending', attempts INT DEFAULT 0, next_try INT DEFAULT 0, last_error TEXT)",
    'CREATE TABLE order_items (id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INT, product_id INT, vendor_id INT, qty INT, price REAL, commission REAL, goodwill_fee REAL DEFAULT 0, support_fee REAL DEFAULT 0, support_user TEXT, agent_id INT, agent_fee REAL, fulfillment TEXT, item_status TEXT, reseller_id INT, reseller_fee REAL, title TEXT, variant TEXT, license_term TEXT, renew_key_id INT, renewed_at TEXT)',
    "CREATE TABLE wallet_tx (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, amount REAL, type TEXT, status TEXT DEFAULT 'done', ref TEXT UNIQUE, note TEXT)",
    'CREATE TABLE product_signing (product_id INTEGER PRIMARY KEY, public_pem TEXT, private_pem TEXT)',
    "CREATE TABLE license_keys (id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INT, code TEXT, source TEXT DEFAULT 'auto', is_test INT DEFAULT 0, order_item_id INT, revoked INT DEFAULT 0, issued_at TEXT, license_term TEXT DEFAULT 'once', expires_at TEXT, UNIQUE(product_id, code))",
    'CREATE TABLE license_activations (id INTEGER PRIMARY KEY AUTOINCREMENT, license_id INT, device_id TEXT, UNIQUE(license_id, device_id))',
    "INSERT INTO users (id, email, name, role, lang) VALUES (1, 'admin@basebase.ru', 'Admin', 'admin', 'en'), (2, 's@x', 'Supp', 'supplier', 'en'), (5, 'b@x', 'Buyer', 'customer', 'en')",
    'INSERT INTO vendors VALUES (10, 2)',
    "INSERT INTO products (id, vendor_id, title, status, price, stock, is_digital, download_url, key_mode, max_devices) VALUES
        (1, 10, 'Editor', 'active', 1000, 1000000, 1, 'https://example.com/editor.zip', 'auto', 2),
        (2, 10, 'Pool app', 'active', 500, 0, 1, 'https://example.com/pool.zip', 'pool', 1),
        (3, 10, 'Lamp', 'active', 100, 5, 0, NULL, 'auto', 2)",
] as $sql) q($sql);

$fail = 0; $n = 0;
function ok($cond, string $what): void { global $fail, $n; $n++; if (!$cond) { $fail++; echo "FAIL: $what\n"; } }

function buy(int $pid, string $pay, int $qty = 1): int {
    $p = row('SELECT * FROM products WHERE id = ?', [$pid]);
    return place_order(5, [['pid' => $pid, 'qty' => $qty, 'variant' => '', 'unit' => (float)$p['price'], 'shop_id' => 0, 'title' => $p['title']]], ['name' => 'Buyer', 'phone' => '', 'address' => 'x', 'delivery' => 'CDEK', 'notes' => ''], $pay);
}
function confirm(int $oid): void { q("UPDATE orders SET payment_status = 'paid', payment_method = 'manual' WHERE id = ?", [$oid]); digital_release($oid); }
function codes(int $oid): array { $all = []; foreach (digital_order_keys($oid) as $k) $all = [...$all, ...$k['keys']]; return $all; }
function stock(int $pid): int { return (int)val('SELECT stock FROM products WHERE id = ?', [$pid]); }
function seller_money(): float { return wallet_balance(2); }

/* ---------- not paid: nothing is released ---------- */
$o = buy(1, 'cod');
ok(codes($o) === [], 'no key before payment');
ok(row('SELECT * FROM orders WHERE id = ?', [$o])['delivery_method'] === 'Digital delivery' && row('SELECT * FROM orders WHERE id = ?', [$o])['address'] === '', 'a digital order has nothing to ship');
ok((bool)val("SELECT 1 FROM notifications WHERE user_id = 1 AND body LIKE '%confirm the payment%'"), 'the administrator is asked to confirm');

/* ---------- confirmed payment ---------- */
confirm($o);
$k = codes($o);
ok(count($k) === 1 && preg_match('/^BB(-[2-9A-HJKMNP-Z]{4}){4}$/', $k[0] ?? ''), 'a real key after confirmation');
ok(val('SELECT item_status FROM order_items WHERE order_id = ?', [$o]) === 'delivered' && seller_money() > 0, 'the item is delivered and the seller is credited');
digital_release($o);
ok(codes($o) === $k, 'releasing again gives no second key');
ok(str_contains(mail_keys_block($o), $k[0]) && str_contains(mail_keys_block($o), 'https://example.com/editor.zip'), 'the email carries the key and the link');
ok(count(codes((function () { $o = buy(1, 'cod', 3); confirm($o); return $o; })())) === 3, 'one key per unit');

/* ---------- test payment ---------- */
$before = seller_money();
$to = buy(1, 'test');
$tk = codes($to);
ok(count($tk) === 1 && str_starts_with($tk[0], 'TEST-'), 'a test payment gives a test key at once');
ok(seller_money() === $before && val('SELECT item_status FROM order_items WHERE order_id = ?', [$to]) === 'pending', 'a test payment credits nothing by itself');
confirm($to);
ok(count(codes($to)) === 1 && str_starts_with(codes($to)[0], 'BB-'), 'confirmation replaces the test key with a real one');
ok(license_activate(1, $tk[0], 'pc1')[0] === 403, 'the replaced test key no longer works');

/* ---------- activation ---------- */
[$code, $res] = license_activate(1, $k[0], 'pc1');
ok($code === 200 && $res['test'] === false, 'a sold key activates');
$license = base64_decode($res['license'] ?? '');
ok(openssl_verify($license, base64_decode($res['signature'] ?? ''), product_signing(1)['public_pem'], OPENSSL_ALGO_SHA256) === 1, 'the signature verifies with the public key');
$data = json_decode($license, true);
ok($data['product_id'] === 1 && $data['device_id'] === 'pc1' && $data['key'] === $k[0], 'the license names the product, key and computer');
ok(license_activate(1, $k[0], 'pc1')[0] === 200, 'the same computer may activate again');
ok(license_activate(1, $k[0], 'pc2')[0] === 200, 'a second computer within the limit');
ok(license_activate(1, $k[0], 'pc3')[1]['error'] === 'device_limit', 'a third computer is refused');
ok(license_activate(2, $k[0], 'pc1')[0] === 404, 'a key of another product is unknown');
ok(license_activate(1, 'BB-NOPE', 'pc1')[0] === 404 && license_activate(1, $k[0], '')[0] === 422, 'wrong key and missing computer id');
ok(str_contains(license_ai_prompt(1), 'BEGIN PUBLIC KEY') && !str_contains(license_ai_prompt(1), 'PRIVATE KEY'), 'the AI instructions carry the public key only');

/* ---------- refund and return ---------- */
q("UPDATE orders SET payment_status = 'refunded' WHERE id = ?", [$o]); digital_release($o);
ok(codes($o) === [] && license_activate(1, $k[0], 'pc1')[1]['error'] === 'revoked', 'a refund cancels the key');
$r = buy(1, 'cod'); confirm($r);
apply_item_status(row('SELECT * FROM order_items WHERE order_id = ?', [$r]), 'returned');
ok(codes($r) === [], 'a returned item loses its key');

/* ---------- the seller's own keys ---------- */
ok(license_import(2, "AAA-1\nAAA-2\n\nAAA-1\n") === 2, 'import skips blanks and repeats');
digital_sync_stock(2);
ok(stock(2) === 2, 'stock is the number of unsold keys');
ok(license_activate(2, 'AAA-1', 'pc1')[0] === 404, 'an unsold key cannot be activated');
$a = buy(2, 'cod');
ok(stock(2) === 1, 'an unpaid order holds a key back');
confirm($a);
ok(codes($a) === ['AAA-1'] && stock(2) === 1, 'the first key goes to the first buyer');
$t2 = buy(2, 'test');
ok(str_starts_with(codes($t2)[0] ?? '', 'TEST-') && license_free(2) === 1 && stock(2) === 1, 'a test payment does not use up an imported key');
$b = buy(2, 'cod'); confirm($b);
ok(codes($b) === ['AAA-2'] && stock(2) === 0, 'the last key is sold, never twice');
ok((bool)val("SELECT 1 FROM notifications WHERE user_id = 2 AND body LIKE '%No license keys left%'"), 'the seller hears the keys ran out');
$none = false; try { buy(2, 'cod'); } catch (RuntimeException $e) { $none = true; }
ok($none, 'no keys, no sale');

/* ---------- subscriptions ---------- */
q("INSERT INTO products (id, vendor_id, title, status, price, stock, is_digital, download_url, key_mode, max_devices, license_term) VALUES (4, 10, 'Sub app', 'active', 200, 1000000, 1, 'https://example.com/sub.zip', 'auto', 2, 'month')");
function keyrow(string $code): array { return row('SELECT * FROM license_keys WHERE code = ?', [$code]); }
function near(?string $a, string $b): bool { return $a !== null && abs(strtotime($a) - strtotime($b)) < 120; }

ok(add_months('2026-01-31 10:00:00', 1) === '2026-02-28 10:00:00' && add_months('2026-12-15 00:00:00', 12) === '2027-12-15 00:00:00', 'months stay inside the month');
ok(keyrow($k[0])['expires_at'] === null, 'a one-time key never expires');
$s = buy(4, 'cod'); confirm($s);
$sk = codes($s)[0];
$until = keyrow($sk)['expires_at'];
ok(near($until, add_months(date('Y-m-d H:i:s'), 1)), 'a monthly key runs a month from confirmation');
[$code, $res] = license_activate(4, $sk, 'pc1');
$lic = json_decode(base64_decode($res['license']), true);
ok($code === 200 && strtotime($lic['expires_at']) === strtotime($until) && $lic['renew_url'] === 'https://basebase.ru/renew/4?key=' . $sk, 'the license says when it ends and where to renew');
ok(str_contains(mail_keys_block($s), '/renew/4?key=' . $sk), 'the email has the renewal link');

$money = seller_money();
$rn = license_renew_order(license_renewal_key(4, $sk), 'test');
ok($rn > 0 && row('SELECT * FROM orders WHERE id = ?', [$rn])['payment_status'] === 'unpaid' && keyrow($sk)['expires_at'] === $until, 'a test payment cannot extend a real key');
ok(license_renew_order(license_renewal_key(4, $sk), 'cod') === 0, 'only one renewal waits at a time');
confirm($rn);
$next = keyrow($sk)['expires_at'];
ok($next === add_months($until, 1) && codes($rn) === [$sk], 'confirmation adds a month to the same key');
ok(seller_money() > $money, 'the seller is paid for the renewal');
digital_release($rn);
ok(keyrow($sk)['expires_at'] === $next, 'releasing again adds nothing');
q("UPDATE orders SET payment_status = 'refunded' WHERE id = ?", [$rn]); digital_release($rn);
ok(keyrow($sk)['expires_at'] === $until && !keyrow($sk)['revoked'], 'a refunded renewal takes the month back and keeps the key');

q("UPDATE license_keys SET expires_at = '2020-01-01 00:00:00' WHERE code = ?", [$sk]);
$gone = license_activate(4, $sk, 'pc1');
ok($gone[0] === 403 && $gone[1]['error'] === 'expired' && str_contains($gone[1]['renew_url'], '/renew/4?key='), 'an expired key is refused with the renewal link');
$late = license_renew_order(license_renewal_key(4, $sk), 'cod'); confirm($late);
ok(near(keyrow($sk)['expires_at'], add_months(date('Y-m-d H:i:s'), 1)) && license_activate(4, $sk, 'pc1')[0] === 200, 'a late renewal runs from today');

$tc = license_new(4, true, null, 'month');
q("UPDATE license_keys SET expires_at = '2020-01-01 00:00:00' WHERE code = ?", [$tc]);
license_renew_order(license_renewal_key(4, $tc), 'test');
ok(!license_expired(keyrow($tc)), 'the seller can try renewal with a test key');
ok(license_renewal_key(1, $k[0]) === null && license_renewal_key(4, 'BB-NOPE') === null, 'nothing to renew for one-time or unknown keys');
ok(str_contains(license_ai_prompt(4), 'monthly subscription') && str_contains(license_ai_prompt(4), 'renew_url'), 'the AI instructions cover renewal');

/* ---------- ordinary products are untouched ---------- */
$p = buy(3, 'cod');
ok(row('SELECT * FROM orders WHERE id = ?', [$p])['delivery_method'] === 'CDEK' && !digital_order($p) && stock(3) === 4, 'a physical order keeps its delivery and stock');

echo $fail ? "$fail of $n checks failed\n" : "All good ($n checks)\n";
exit($fail ? 1 : 0);
