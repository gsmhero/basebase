<?php
declare(strict_types=1);
/**
 * TEMPORARY testing mode "Shipped counts as Delivered" (src/finance.php): wallet movement with the switch on and off,
 * never twice, and returns. Runs against an in-memory SQLite copy of the tables.
 * Run:  php tests/shipped-as-delivered-test.php   (needs pdo_sqlite and mbstring)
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
function emit_for_user(int $uid, string $event, array $data): void { $GLOBALS['events'][] = $event; }
function emit_for_vendor(int $vid, string $event, array $data): void { $GLOBALS['events'][] = $event . ':' . $data['status']; }
require __DIR__ . '/../src/hub.php';
require __DIR__ . '/../src/finance.php';

$fail = 0; $n = 0; $settings = []; $events = [];
function same($a, $b, string $what): void { global $fail, $n; $n++; if ($a !== $b) { $fail++; echo "FAIL: $what (got " . json_encode($a) . ', expected ' . json_encode($b) . ")\n"; } }

foreach ([
    'CREATE TABLE vendors (id INTEGER PRIMARY KEY, user_id INT)',
    'CREATE TABLE agents (id INTEGER PRIMARY KEY, user_id INT)',
    'CREATE TABLE orders (id INTEGER PRIMARY KEY, customer_id INT, status TEXT)',
    'CREATE TABLE order_items (id INTEGER PRIMARY KEY, order_id INT, vendor_id INT, qty INT, price REAL, commission REAL, reseller_id INT, reseller_fee REAL, agent_id INT, agent_fee REAL, title TEXT, item_status TEXT)',
    'CREATE TABLE license_keys (id INTEGER PRIMARY KEY, order_item_id INT, revoked INT)',
    "CREATE TABLE hub_credits (id INTEGER PRIMARY KEY AUTOINCREMENT, ref TEXT UNIQUE, sid TEXT, wallet TEXT, cents INT, note TEXT DEFAULT '', status TEXT DEFAULT 'pending', attempts INT DEFAULT 0, next_try INT DEFAULT 0, last_error TEXT)",
    "CREATE TABLE wallet_tx (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, amount REAL, type TEXT, status TEXT DEFAULT 'done', ref TEXT UNIQUE, note TEXT)",
    'INSERT INTO vendors VALUES (10, 2), (11, 3)',
    'INSERT INTO agents VALUES (7, 4)',
] as $sql) q($sql);

/** A fresh order with one item per status given: price 1000, commission 100 (agent 30), blogger 50 → seller 850, blogger 50, agent 30, platform 70. */
function order(array $statuses = ['pending']): array {
    q('DELETE FROM wallet_tx'); q('DELETE FROM order_items'); q('DELETE FROM orders');
    q("INSERT INTO orders VALUES (1, 5, 'new')");
    foreach ($statuses as $i => $s) q("INSERT INTO order_items VALUES (?, 1, 10, 1, 1000, 100, 11, 50, 7, 30, 'Lamp', ?)", [$i + 1, $s]);
    $GLOBALS['events'] = [];
    return $statuses;
}
function move(string $status, int $item = 1): void { apply_item_status(row('SELECT * FROM order_items WHERE id = ?', [$item]), $status); }
function path(string ...$s): void { foreach ($s as $x) move($x); }
function money_now(): array { return array_map('wallet_balance', [2, 3, 4, 1]); }   // seller, blogger, agent, platform
function legs(): int { return (int)val('SELECT COUNT(*) FROM wallet_tx'); }
function order_status(): string { return (string)val('SELECT status FROM orders WHERE id = 1'); }
$paid = [850.0, 50.0, 30.0, 70.0]; $none = [0.0, 0.0, 0.0, 0.0];
function mode(bool $on): void { $GLOBALS['settings'] = $on ? [TEST_SETTING => '1'] : []; }

/* ---------- switch off (default): normal behaviour ---------- */
mode(false); order(); path('prepare', 'shipped');
same(money_now(), $none, 'off: shipped credits nothing');
same(order_status(), 'shipped', 'off: order is shipped');
path('delivered');
same(money_now(), $paid, 'off: delivered credits everybody');
same(order_status(), 'done', 'off: order is done');
path('returned');
same(money_now(), $none, 'off: return after delivered reverses');
$GLOBALS['settings'] = [TEST_SETTING => '0']; order(); path('shipped');
same(money_now(), $none, 'saved "0" is off');
order(); path('shipped', 'returned');
same(legs(), 0, 'off: return after shipped moves nothing');

/* ---------- switch on ---------- */
mode(true); order(); path('prepare', 'shipped');
same(money_now(), $paid, 'on: shipped credits the same as delivered');
same(order_status(), 'done', 'on: order is done');
same((string)val('SELECT item_status FROM order_items WHERE id = 1'), 'shipped', 'on: item stays shipped');
same(in_array('order.status_changed:shipped', $events, true), true, 'on: partner site is told "shipped"');
same(count(array_keys($events, 'wallet.credited')), 4, 'on: four wallet.credited events');
same((int)val("SELECT COUNT(*) FROM wallet_tx WHERE note LIKE '[test] %'"), 4, 'on: test credits are marked');
order(); path('delivered');
same([money_now(), (int)val("SELECT COUNT(*) FROM wallet_tx WHERE note LIKE '[test]%'")], [$paid, 0], 'on: a real delivery is not marked');
order(['pending', 'pending']); move('shipped');
same(order_status(), 'shipped', 'on: order is not done while another item is pending');
move('shipped', 2);
same([order_status(), wallet_balance(2)], ['done', 1700.0], 'on: both shipped, order done, both credited');

/* ---------- never twice ---------- */
mode(true); order(); path('shipped', 'delivered');
same([money_now(), legs()], [$paid, 4], 'shipped then delivered: credited once');
path('shipped', 'on_delivery', 'shipped', 'archived', 'delivered', 'delivered', 'shipped');
same([money_now(), legs()], [$paid, 4], 'going back and forth: still once');
$events = []; path('shipped');
same(in_array('wallet.credited', $events, true), false, 'a repeated update sends no credit event');
order(); path('shipped'); mode(false); path('delivered');
same([money_now(), legs()], [$paid, 4], 'switched off in between: delivered does not credit again');
mode(false); order(); path('delivered'); mode(true); path('shipped');
same([money_now(), legs()], [$paid, 4], 'delivered, then shipped with the switch on: once');

/* ---------- returns ---------- */
mode(true); order(); path('shipped', 'returned');
same([money_now(), legs()], [$none, 8], 'return after a test credit reverses it');
path('returned', 'shipped', 'returned', 'delivered', 'returned');
same([money_now(), legs()], [$none, 8], 'never reversed twice, and no new credit after a return');
order(); path('shipped'); mode(false); path('returned');
same(money_now(), $none, 'return after switching off still reverses');
mode(true); order(); path('shipped', 'on_delivery', 'returned');
same(money_now(), $none, 'return from on_delivery reverses');
order(); path('returned');
same(legs(), 0, 'return of a never credited item moves nothing');

/* ---------- items already shipped when the switch is turned on ---------- */
mode(true); order(['shipped']);
same(legs(), 0, 'already shipped: nothing happens by itself');
path('shipped');
same(legs(), 0, 'already shipped: saving shipped again does nothing');
path('delivered');
same([money_now(), legs()], [$paid, 4], 'already shipped: delivered credits once');
order(['shipped']); path('returned');
same(legs(), 0, 'already shipped, never credited: return moves nothing');

echo $fail ? "$fail of $n checks failed\n" : "$n checks. All good\n";
exit($fail ? 1 : 0);
