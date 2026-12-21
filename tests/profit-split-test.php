<?php
declare(strict_types=1);
/**
 * Profit split (docs/BASEBASE-SYSFERA-API-v1.md sections 6 and 7): Goodwill % and Support % of the Profit, who gets what on delivery
 * (Basebase wallets, or the Sysfera hub for linked sellers), returns, the form checks and the signed hub request. In-memory SQLite.
 * Run:  php tests/profit-split-test.php   (needs pdo_sqlite and mbstring)
 */
if (!extension_loaded('pdo_sqlite') || !extension_loaded('mbstring')) { echo "Needs pdo_sqlite and mbstring\n"; exit(1); }

function db(): PDO { static $p; return $p ??= new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]); }
function q(string $sql, array $p = []): PDOStatement { $s = db()->prepare(str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $sql)); $s->execute($p); return $s; }
function rows(string $sql, array $p = []): array { return q($sql, $p)->fetchAll(); }
function row(string $sql, array $p = []): ?array { return q($sql, $p)->fetch() ?: null; }
function val(string $sql, array $p = []) { $r = q($sql, $p)->fetch(PDO::FETCH_NUM); return $r ? $r[0] : null; }
function setting(string $k, string $d = ''): string { return $GLOBALS['settings'][$k] ?? $d; }
function t(string $s, array $p = []): string { foreach ($p as $k => $v) $s = str_replace('{' . $k . '}', (string)$v, $s); return $s; }
function tu(int $uid, string $s, array $p = []): string { return t($s, $p); }
function with_lang(string $l, callable $f) { return $f(); }
function lang_of_user(int $uid): string { return 'en'; }
function status_label(string $s): string { return $s; }
function admin_user_id(): int { return 1; }
function wallet_balance(int $uid): float { return (float)val("SELECT COALESCE(SUM(amount),0) FROM wallet_tx WHERE user_id = ? AND status <> 'rejected'", [$uid]); }
function notify(int $uid, string $body, string $url = ''): void {}
function emit_for_user(int $uid, string $event, array $data): void {}
function emit_for_vendor(int $vid, string $event, array $data): void {}
function mail_log(string $m): void { echo "LOG: $m\n"; }
function bb_sign(string $secret, int $ts, string $method, string $uri, string $body): string { return hash_hmac('sha256', $ts . "\n" . strtoupper($method) . "\n" . $uri . "\n" . $body, $secret); }
require __DIR__ . '/../src/split.php';
require __DIR__ . '/../src/hub.php';
require __DIR__ . '/../src/finance.php';

$fail = 0; $n = 0; $settings = [];
function same($a, $b, string $what): void { global $fail, $n; $n++; if ($a !== $b) { $fail++; echo "FAIL: $what (got " . json_encode($a) . ', expected ' . json_encode($b) . ")\n"; } }

foreach ([
    'CREATE TABLE users (id INTEGER PRIMARY KEY, agent_id INT, ext_id TEXT, is_managed INT)',
    'CREATE TABLE vendors (id INTEGER PRIMARY KEY, user_id INT)',
    "CREATE TABLE agents (id INTEGER PRIMARY KEY, user_id INT, domain TEXT, status TEXT)",
    'CREATE TABLE orders (id INTEGER PRIMARY KEY, customer_id INT, status TEXT)',
    'CREATE TABLE order_items (id INTEGER PRIMARY KEY, order_id INT, vendor_id INT, qty INT, price REAL, commission REAL, goodwill_fee REAL DEFAULT 0, support_fee REAL DEFAULT 0, support_user TEXT, reseller_id INT, reseller_fee REAL, agent_id INT, agent_fee REAL, title TEXT, item_status TEXT)',
    'CREATE TABLE license_keys (id INTEGER PRIMARY KEY, order_item_id INT, revoked INT)',
    "CREATE TABLE wallet_tx (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, amount REAL, type TEXT, status TEXT DEFAULT 'done', ref TEXT UNIQUE, note TEXT)",
    "CREATE TABLE hub_credits (id INTEGER PRIMARY KEY AUTOINCREMENT, ref TEXT UNIQUE, sid TEXT, wallet TEXT, cents INT, note TEXT DEFAULT '', status TEXT DEFAULT 'pending', attempts INT DEFAULT 0, next_try INT DEFAULT 0, last_error TEXT)",
    // user 2 = a seller linked to Sysfera (user 12 on sysfera.vaibcode.ru); user 3 = a seller of Basebase only
    "INSERT INTO agents VALUES (7, 4, 'https://sysfera.vaibcode.ru', 'active')",
    "INSERT INTO users VALUES (2, 7, 'sfu-12', 1), (3, NULL, NULL, 0)",
    'INSERT INTO vendors VALUES (10, 2), (11, 3)',
] as $sql) q($sql);

/* ---------- the split of the Profit ---------- */
$settings = ['platform_commission' => '10'];
$p = ['price' => 1000, 'promo_price' => 600, 'goodwill_pct' => 20, 'support_pct' => 10];   // Profit 400
same(item_extras($p, 1000.0, 1), [80.0, 40.0], 'goodwill 20% and support 10% of the Profit (400)');
same(item_extras($p, 1000.0, 2), [160.0, 80.0], 'two units');
same(item_split($p, 1000.0, 1, false), [40.0, 0.0], 'no blogger: platform 10% of the Profit, the seller keeps the rest');
same(item_split($p, 1000.0, 1, true), [40.0, 240.0], 'blogger gets what is left after platform, goodwill and support (400-40-80-40)');
same(item_split(['price' => 1000, 'promo_price' => 600], 1000.0, 1, true), [40.0, 360.0], 'without goodwill and support it is as before');
same(item_extras(['price' => 1000, 'promo_price' => 0, 'goodwill_pct' => 50], 1000.0, 1), [0.0, 0.0], 'no Selling Price: no Profit, nothing to split');
same(item_split(['price' => 1000, 'promo_price' => 600, 'goodwill_pct' => 60, 'support_pct' => 40], 1000.0, 1, true)[1], 0.0, 'never a negative blogger share');

/* ---------- linking and ids ---------- */
$settings = [];
same(hub_on(), false, 'hub off without a key');
same(hub_routable(2), false, 'a linked seller is not routable while the hub is off');
$settings = ['hub_secret' => 'k'];
same(hub_sid_for_user(2), '12@sysfera.vaibcode.ru', 'seller id from the agent site and the "sfu-" number');
same(hub_sid_for_user(3), null, 'a Basebase-only seller has none');
same([hub_routable(2), hub_routable(3)], [true, false], 'routable: linked seller with the hub on');
same([hub_sid('12', 'a.ru'), hub_sid('12@A.ru'), hub_sid('12@www.a.ru'), hub_sid('x'), hub_sid('12')], ['12@a.ru', '12@a.ru', '12@a.ru', null, null], 'support user ids: bare number, case, www, nonsense');
same([support_profile_url('12@a.ru'), support_profile_url('bad')], ['https://a.ru/p/myblog/u/12', null], 'public profile address');

/* ---------- the product form checks ---------- */
$in = ['goodwill_pct' => '5', 'support_pct' => '3', 'support_user' => '7', 'support_title' => ' School ', 'support_desc' => 'Why'];
same(profit_split_input($in, 2), [5.0, 3.0, '7@sysfera.vaibcode.ru', 'School', 'Why', null], 'valid input; a bare number is a user of the seller\'s own site');
same(profit_split_input($in, 3), [0.0, 0.0, null, null, null, null], 'a seller not linked to Sysfera has no split');
same(profit_split_input(['goodwill_pct' => '101'] + $in, 2)[5] !== null, true, 'over 100% is refused');
same(profit_split_input(['goodwill_pct' => '50', 'support_pct' => '45'] + $in, 2)[5] !== null, true, 'platform 10 + 50 + 45 is over 100');
same(profit_split_input(['support_user' => ''] + $in, 2)[5] !== null, true, 'Support % needs a Support user');
same(profit_split_input(['support_title' => ''] + $in, 2)[5] !== null, true, 'Support % needs a title');
same(profit_split_input(['support_pct' => '0', 'support_user' => 'junk'] + $in, 2), [5.0, 0.0, null, null, null, null], 'no Support %: the Support fields are cleared');

/* ---------- delivery: where the money goes ---------- */
function item(int $vendor, array $x = []): void {
    q('DELETE FROM wallet_tx'); q('DELETE FROM order_items'); q('DELETE FROM orders'); q('DELETE FROM hub_credits');
    q("INSERT INTO orders VALUES (1, 5, 'new')");
    $x += ['commission' => 40, 'gw' => 80, 'sp' => 40, 'su' => '7@sysfera.vaibcode.ru', 'rf' => 0];
    q("INSERT INTO order_items VALUES (1, 1, ?, 1, 1000, ?, ?, ?, ?, NULL, ?, NULL, 0, 'Lamp', 'pending')", [$vendor, $x['commission'], $x['gw'], $x['sp'], $x['su'], $x['rf']]);
}
function deliver(string $s = 'delivered'): void { apply_item_status(row('SELECT * FROM order_items WHERE id = 1'), $s); }
function hub(): array { return array_map(fn($r) => [$r['ref'], $r['sid'], $r['wallet'], (int)$r['cents'], $r['status']], rows('SELECT * FROM hub_credits ORDER BY id')); }

$settings = ['hub_secret' => 'k', 'platform_commission' => '10'];
item(10); deliver();
same(hub(), [['oi1:s', '12@sysfera.vaibcode.ru', 'vip', 84000, 'pending'], ['oi1:w', '12@sysfera.vaibcode.ru', 'invest', 8000, 'pending'], ['oi1:u', '7@sysfera.vaibcode.ru', 'vip', 4000, 'pending']], 'linked seller: net 840 to VIP, goodwill 80 to Invest, support 40 to the Support user\'s VIP');
same([wallet_balance(2), wallet_balance(1)], [0.0, 40.0], 'linked seller: nothing in the Basebase wallet of the seller; the platform keeps its margin');
same(840.0 + 80.0 + 40.0 + 40.0, 1000.0, 'the four parts make the price');
deliver('shipped'); same(count(hub()), 3, 'a repeated status does not queue twice');
deliver('returned');
same(hub(), [['oi1:s', '12@sysfera.vaibcode.ru', 'vip', 84000, 'cancelled'], ['oi1:w', '12@sysfera.vaibcode.ru', 'invest', 8000, 'cancelled'], ['oi1:u', '7@sysfera.vaibcode.ru', 'vip', 4000, 'cancelled']], 'a return before the legs were sent cancels them');
item(10); deliver(); q("UPDATE hub_credits SET status = 'sent'"); deliver('returned');
same(array_map(fn($r) => [$r[0], $r[3]], hub()), [['oi1:s', 84000], ['oi1:w', 8000], ['oi1:u', 4000], ['oi1:s:rev', -84000], ['oi1:w:rev', -8000], ['oi1:u:rev', -4000]], 'a return after sending queues the opposite legs');

item(10, ['su' => null]); deliver();
same(hub()[0], ['oi1:s', '12@sysfera.vaibcode.ru', 'vip', 88000, 'pending'], 'no valid Support user: the seller keeps the support part');
same(count(hub()), 2, '…and only the net and the goodwill are sent');

item(11, ['gw' => 0, 'sp' => 0]); deliver();
same([hub(), wallet_balance(3)], [[], 960.0], 'a Basebase-only seller is paid into the Basebase wallet as before');
$settings = ['platform_commission' => '10'];
item(10); deliver();
same([hub(), wallet_balance(2)], [[], 1000.0 - 40.0], 'hub switched off: a linked seller keeps everything in the Basebase wallet (nothing is lost)');

/* ---------- the signed request ---------- */
$ts = 1700000000; $body = '{"legs":[]}';
same(bb_sign('k', $ts, 'POST', '/api/wallets/credit', $body), hash_hmac('sha256', "1700000000\nPOST\n/api/wallets/credit\n{\"legs\":[]}", 'k'), 'signature format of section 3');

echo $fail ? "$fail of $n checks failed\n" : "$n checks. All good\n";
exit($fail ? 1 : 0);
