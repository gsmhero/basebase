<?php
declare(strict_types=1);

/*
 * Digital products: license keys, their release after payment, and activation.
 * A real key is released only when the administrator confirms the payment; a test payment gives a test key.
 * A subscription key has an end date; paying again (a renewal order) moves it forward, the key stays the same.
 */

const DIGITAL_STOCK = 1000000;                 // "unlimited" for keys generated at sale

/** orders.delivery_method of an order with nothing to ship. */
function digital_delivery(): string { return N_('Digital delivery'); }

const LICENSE_TERMS = ['once' => 0, 'month' => 1, 'year' => 12];   // months paid for

/** 'once', 'month' or 'year' for a product row. */
function license_term(array $p): string {
    $term = (string)($p['license_term'] ?? '');
    return !empty($p['is_digital']) && isset(LICENSE_TERMS[$term]) ? $term : 'once';
}

/** "per month" / "per year" to put next to a price, '' for a one-time payment. */
function price_period(array $p): string {
    return match (license_term($p)) { 'month' => t('per month'), 'year' => t('per year'), default => '' };
}

/** $months later (or earlier), staying inside the month: 31 January + 1 is the end of February. */
function add_months(string $date, int $months): string {
    $d = new DateTimeImmutable($date);
    $to = $d->modify('first day of this month')->modify(sprintf('%+d months', $months));
    return $to->setDate((int)$to->format('Y'), (int)$to->format('n'), min((int)$d->format('j'), (int)$to->format('t')))->format('Y-m-d H:i:s');
}

function license_until(string $term): ?string {
    return (LICENSE_TERMS[$term] ?? 0) ? add_months(date('Y-m-d H:i:s'), LICENSE_TERMS[$term]) : null;
}

function license_date(?string $date): string { return $date ? date('d.m.Y', strtotime($date)) : ''; }

function license_expired(array $k): bool { return !empty($k['expires_at']) && $k['expires_at'] < date('Y-m-d H:i:s'); }

function license_renew_url(int $productId, string $code): string {
    return site_url() . '/renew/' . $productId . '?key=' . rawurlencode($code);
}

function digital_category_id(): int {
    return (int)val("SELECT id FROM categories WHERE slug = 'digital-products'");
}

/** A readable random key, e.g. BB-7K2M-9QXD-4HTR-W8NP (80 bits; no 0/O, 1/I/L look-alikes). */
function license_code(bool $test = false): string {
    $abc = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
    $s = '';
    for ($i = 0; $i < 16; $i++) $s .= $abc[random_int(0, strlen($abc) - 1)];
    return ($test ? 'TEST-' : 'BB-') . implode('-', str_split($s, 4));
}

function license_new(int $productId, bool $test, ?int $itemId = null, string $term = 'once'): string {
    $code = license_code($test);
    q("INSERT INTO license_keys (product_id, code, source, is_test, order_item_id, issued_at, license_term, expires_at) VALUES (?,?,'auto',?,?,?,?,?)", [$productId, $code, $test ? 1 : 0, $itemId, date('Y-m-d H:i:s'), $term, license_until($term)]);
    return $code;
}

/** The product's signing key pair, created the first time it is needed. */
function product_signing(int $productId): array {
    $r = row('SELECT * FROM product_signing WHERE product_id = ?', [$productId]);
    if ($r) return $r;
    $opt = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    if (env('OPENSSL_CONF') !== '') $opt['config'] = env('OPENSSL_CONF');
    $key = openssl_pkey_new($opt);
    if (!$key || !openssl_pkey_export($key, $private, null, $opt)) throw new RuntimeException('Cannot create a signing key: ' . openssl_error_string());
    $public = openssl_pkey_get_details($key)['key'];
    q('INSERT INTO product_signing (product_id, public_pem, private_pem) VALUES (?,?,?)', [$productId, $public, $private]);
    return ['product_id' => $productId, 'public_pem' => $public, 'private_pem' => $private];
}

/** Adds the seller's own keys (one per line) to the product's pool; repeated and too long lines are skipped. */
function license_import(int $productId, string $text): int {
    $added = 0;
    foreach (array_slice(preg_split('/\R/', $text), 0, 5000) as $line) {
        $code = trim($line);
        if ($code === '' || mb_strlen($code) > 190) continue;
        if (val('SELECT 1 FROM license_keys WHERE product_id = ? AND code = ?', [$productId, $code])) continue;
        q("INSERT INTO license_keys (product_id, code, source) VALUES (?,?,'pool')", [$productId, $code]);
        $added++;
    }
    return $added;
}

/** Imported keys nobody has bought yet. */
function license_free(int $productId): int {
    return (int)val("SELECT COUNT(*) FROM license_keys WHERE product_id = ? AND source = 'pool' AND order_item_id IS NULL AND revoked = 0", [$productId]);
}

/** Keeps products.stock true for a digital product: unlimited, or imported keys minus those promised to unpaid orders. */
function digital_sync_stock(int $productId): void {
    $p = row('SELECT key_mode, is_digital FROM products WHERE id = ?', [$productId]);
    if (!$p || !$p['is_digital']) return;
    $stock = DIGITAL_STOCK;
    if ($p['key_mode'] === 'pool') {
        $promised = (int)val("SELECT COALESCE(SUM(oi.qty),0) FROM order_items oi JOIN orders o ON o.id = oi.order_id
            WHERE oi.product_id = ? AND o.payment_status = 'unpaid' AND oi.item_status <> 'returned' AND oi.renew_key_id IS NULL
              AND NOT EXISTS (SELECT 1 FROM license_keys k WHERE k.order_item_id = oi.id)", [$productId]);
        $stock = max(0, license_free($productId) - $promised);
    }
    q('UPDATE products SET stock = ? WHERE id = ?', [$stock, $productId]);
}

/** Tells the seller that the last imported key has just been sold. */
function license_pool_empty(int $productId): void {
    $p = row('SELECT vendor_id, title FROM products WHERE id = ?', [$productId]);
    $su = $p ? (int)val('SELECT user_id FROM vendors WHERE id = ?', [$p['vendor_id']]) : 0;
    if ($su) notify($su, tu($su, 'No license keys left for “{title}”. Import more keys.', ['title' => $p['title']]), '/cabinet/digital/' . $productId);
}

/**
 * Brings the keys of an order in line with its payment: paid releases them, anything else blocks them.
 * A test payment releases test keys only. Safe to repeat. Returns the number of newly released keys.
 */
function digital_release(int $oid): int {
    $o = row('SELECT payment_status, payment_method FROM orders WHERE id = ?', [$oid]);
    if (!$o) return 0;
    $items = rows('SELECT oi.*, p.key_mode FROM order_items oi JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ? AND p.is_digital = 1', [$oid]);
    $new = 0;
    foreach ($items as $it) {
        $iid = (int)$it['id']; $pid = (int)$it['product_id'];
        $term = (string)($it['license_term'] ?: 'once');
        if (!empty($it['renew_key_id'])) {   // a renewal: no new key, the old one lasts longer
            if ($o['payment_status'] !== 'paid' || $it['item_status'] === 'returned') { license_unrenew($iid); continue; }
            $test = $o['payment_method'] === 'test' ? 1 : 0;
            $k = row('SELECT * FROM license_keys WHERE id = ?', [$it['renew_key_id']]);
            if (!$k || $k['revoked'] || (int)$k['is_test'] !== $test) continue;
            if (!$it['renewed_at']) {
                $from = max((string)$k['expires_at'], date('Y-m-d H:i:s'));   // early renewal loses no days
                q('UPDATE license_keys SET expires_at = ?, license_term = ? WHERE id = ?', [add_months($from, LICENSE_TERMS[$term] * (int)$it['qty']), $term, $k['id']]);
                q('UPDATE order_items SET renewed_at = ? WHERE id = ?', [date('Y-m-d H:i:s'), $iid]);
                $new++;
            }
            if (!$test && $it['item_status'] !== 'delivered') apply_item_status($it, 'delivered');
            continue;
        }
        if ($o['payment_status'] !== 'paid' || $it['item_status'] === 'returned') {
            q('UPDATE license_keys SET revoked = 1 WHERE order_item_id = ?', [$iid]);
            digital_sync_stock($pid);
            continue;
        }
        $test = $o['payment_method'] === 'test' ? 1 : 0;
        q('UPDATE license_keys SET revoked = CASE WHEN is_test = ? THEN 0 ELSE 1 END WHERE order_item_id = ?', [$test, $iid]);
        $have = (int)val('SELECT COUNT(*) FROM license_keys WHERE order_item_id = ? AND is_test = ?', [$iid, $test]);
        for (; $have < (int)$it['qty']; $have++) {
            if (!$test && $it['key_mode'] === 'pool') {
                $k = (int)val("SELECT id FROM license_keys WHERE product_id = ? AND source = 'pool' AND order_item_id IS NULL AND revoked = 0 ORDER BY id LIMIT 1", [$pid]);
                if (!$k) break;
                // the condition repeats so that two orders can never take the same key
                if (!q('UPDATE license_keys SET order_item_id = ?, issued_at = ?, license_term = ?, expires_at = ? WHERE id = ? AND order_item_id IS NULL', [$iid, date('Y-m-d H:i:s'), $term, license_until($term), $k])->rowCount()) { $have--; continue; }
                if (!license_free($pid)) license_pool_empty($pid);
            } else license_new($pid, (bool)$test, $iid, $term);
            $new++;
        }
        digital_sync_stock($pid);
        if (!$test && $have >= (int)$it['qty'] && $it['item_status'] !== 'delivered') apply_item_status($it, 'delivered');
    }
    return $new;
}

/** Takes back the time a renewal order item added (refund, return). */
function license_unrenew(int $itemId): void {
    $it = row('SELECT * FROM order_items WHERE id = ?', [$itemId]);
    if (!$it || empty($it['renew_key_id']) || !$it['renewed_at']) return;
    $until = val('SELECT expires_at FROM license_keys WHERE id = ?', [$it['renew_key_id']]);
    if ($until) q('UPDATE license_keys SET expires_at = ? WHERE id = ?', [add_months((string)$until, -(LICENSE_TERMS[(string)$it['license_term']] ?? 0) * (int)$it['qty']), $it['renew_key_id']]);
    q('UPDATE order_items SET renewed_at = NULL WHERE id = ?', [$itemId]);
}

/** A key that can be renewed: sold, not cancelled, a subscription, and the product is still sold as one. */
function license_renewal_key(int $productId, string $code): ?array {
    return row("SELECT k.* FROM license_keys k JOIN products p ON p.id = k.product_id
        WHERE k.product_id = ? AND k.code = ? AND k.issued_at IS NOT NULL AND k.revoked = 0 AND k.license_term <> 'once'
          AND p.is_digital = 1 AND p.status = 'active' AND p.license_term <> 'once'", [$productId, trim($code)]);
}

function license_renewal_pending(int $keyId): bool {
    return (bool)val("SELECT 1 FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE oi.renew_key_id = ? AND o.payment_status = 'unpaid' AND oi.item_status <> 'returned'", [$keyId]);
}

/** Orders one more period for a key, for the original buyer. Returns the order id, or 0 if one is already waiting. */
function license_renew_order(array $k, string $pay): int {
    if (license_renewal_pending((int)$k['id'])) return 0;
    $p = row('SELECT * FROM products WHERE id = ?', [$k['product_id']]);
    $first = $k['order_item_id'] ? row('SELECT o.customer_id, o.name, oi.reseller_id FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE oi.id = ?', [$k['order_item_id']]) : null;
    $first ??= ['customer_id' => val('SELECT user_id FROM vendors WHERE id = ?', [$p['vendor_id']]), 'name' => '', 'reseller_id' => 0];   // a test key from the cabinet: the seller
    if (!$k['is_test']) $pay = 'cod';   // a test payment never extends a real key
    return place_order((int)$first['customer_id'], [['pid' => (int)$p['id'], 'qty' => 1, 'variant' => '', 'unit' => eff_price($p), 'shop_id' => (int)$first['reseller_id'], 'title' => $p['title'], 'renew' => (int)$k['id']]],
        ['name' => (string)$first['name'], 'phone' => '', 'address' => '', 'delivery' => '', 'notes' => ''], $pay);
}

/** Released keys of an order, grouped by order item: [item id => ['url', 'keys' => [codes], 'until' => [code => end date or null], 'product' => id, 'test' => bool]]. */
function digital_order_keys(int $oid): array {
    $out = [];
    $sql = 'SELECT k.code, k.is_test, k.expires_at, k.product_id, oi.id AS item_id, p.download_url FROM order_items oi
        JOIN license_keys k ON (k.order_item_id = oi.id OR (k.id = oi.renew_key_id AND oi.renewed_at IS NOT NULL))
        JOIN products p ON p.id = k.product_id WHERE oi.order_id = ? AND k.revoked = 0 ORDER BY k.id';
    foreach (rows($sql, [$oid]) as $r) {
        $i = (int)$r['item_id'];
        $out[$i] ??= ['url' => (string)$r['download_url'], 'keys' => [], 'until' => [], 'product' => (int)$r['product_id'], 'test' => (bool)$r['is_test']];
        $out[$i]['keys'][] = $r['code'];
        $out[$i]['until'][$r['code']] = $r['expires_at'];
    }
    return $out;
}

function digital_order(int $oid): bool {
    return (bool)val('SELECT 1 FROM order_items oi JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ? AND p.is_digital = 1 LIMIT 1', [$oid]);
}

/* ---------- activation (called by the seller's program) ---------- */
/**
 * Activates a key on a computer and returns a license the program can check offline with the product's public key.
 * @return array{0:int,1:array} HTTP status and the response body
 */
function license_activate(int $productId, string $code, string $deviceId): array {
    $code = trim($code); $deviceId = trim($deviceId);
    if (!$productId || $code === '' || $deviceId === '' || mb_strlen($code) > 190 || mb_strlen($deviceId) > 190) return [422, ['error' => 'validation', 'message' => 'product_id, key and device_id (up to 190 characters) are required.']];
    $k = row('SELECT k.*, p.max_devices FROM license_keys k JOIN products p ON p.id = k.product_id WHERE k.product_id = ? AND k.code = ? AND p.is_digital = 1', [$productId, $code]);
    if (!$k || $k['issued_at'] === null) return [404, ['error' => 'invalid_key', 'message' => 'This key does not exist for this product.']];
    if ($k['revoked']) return [403, ['error' => 'revoked', 'message' => 'This key has been cancelled.']];
    $renew = $k['expires_at'] ? license_renew_url($productId, $code) : null;
    if (license_expired($k)) return [403, ['error' => 'expired', 'message' => 'The subscription has ended. Renew it to continue.', 'renew_url' => $renew]];

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') val('SELECT id FROM license_keys WHERE id = ? FOR UPDATE', [$k['id']]);   // one activation at a time per key
        if (!val('SELECT 1 FROM license_activations WHERE license_id = ? AND device_id = ?', [$k['id'], $deviceId])) {
            if ((int)val('SELECT COUNT(*) FROM license_activations WHERE license_id = ?', [$k['id']]) >= max(1, (int)$k['max_devices'])) {
                $pdo->rollBack();
                return [409, ['error' => 'device_limit', 'message' => 'This key is already used on the maximum number of computers. Ask the seller to reset it.']];
            }
            q('INSERT INTO license_activations (license_id, device_id) VALUES (?,?)', [$k['id'], $deviceId]);
        }
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }

    $license = json_encode(['product_id' => $productId, 'key' => $code, 'device_id' => $deviceId, 'test' => (bool)$k['is_test'], 'activated_at' => date('c'), 'expires_at' => $k['expires_at'] ? date('c', strtotime($k['expires_at'])) : null, 'renew_url' => $renew], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!openssl_sign($license, $sig, product_signing($productId)['private_pem'], OPENSSL_ALGO_SHA256)) throw new RuntimeException('Signing failed: ' . openssl_error_string());
    return [200, ['license' => base64_encode($license), 'signature' => base64_encode($sig), 'test' => (bool)$k['is_test']]];
}

/** The text a seller pastes into an AI coder. English on purpose: it is read by the AI, not by the seller. */
function license_ai_prompt(?int $productId): string {   // null: the general file, to be filled in by the seller
    $url = site_url() . '/api/v1/license/activate';
    if ($productId === null) {
        $intro = "# Add basebase.ru license activation to my program\n\nBefore you start, ask me for two values from my basebase cabinet (Digital Products, open the product, \"Instructions for your AI\"): the Product ID and the public key. Use them in place of YOUR_PRODUCT_ID and PASTE_THE_PUBLIC_KEY_HERE.\n\n";
        $id = 'YOUR_PRODUCT_ID'; $public = 'PASTE_THE_PUBLIC_KEY_HERE'; $type = 'one-time payment, monthly or yearly subscription';
    } else {
        $intro = ''; $id = $productId;
        $public = trim(product_signing($productId)['public_pem']);
        $term = license_term(row('SELECT is_digital, license_term FROM products WHERE id = ?', [$productId]) ?? []);
        $type = ['once' => 'one-time payment', 'month' => 'monthly subscription', 'year' => 'yearly subscription'][$term];
    }
    return $intro . <<<TXT
Add license activation to my program. The license server is basebase.ru.

Product ID: {$id}
License type now: {$type} (handle both types as below, it can change)
Activation URL: {$url}
Public key (safe to embed in the program):
{$public}

How it must work:
1. At start, look for a saved license. If there is a valid one, run without using the network.
2. Otherwise ask the user for the license key.
3. Make a stable device_id for this computer: the SHA-256 hex of a machine identifier (never send personal data).
4. Send POST to the activation URL with JSON {"product_id": {$id}, "key": "<key>", "device_id": "<device_id>"}.
5. Success (HTTP 200): {"license": "<base64>", "signature": "<base64>", "test": false}.
6. Verify: base64-decode both; check the signature over the decoded license bytes with RSA PKCS#1 v1.5 and SHA-256 using the public key above.
7. Then parse the license JSON and check that product_id is {$id} and device_id is this computer. Only then save "license" and "signature" to disk.
8. Repeat the checks of steps 6 and 7 every time the saved license is loaded.
9. The license JSON also has "expires_at" (ISO 8601, or null = never expires) and "renew_url" (or null).
10. If expires_at is in the past, do not run on that license. Also save the latest time the program has seen, and refuse if the computer clock is more than a day earlier than it.
11. When a subscription has expired or ends within 7 days, send the activation request again with the same key and device_id: after a renewal the answer holds a new expires_at.
12. When online, repeat the activation request about once a week; if the answer is "revoked", delete the saved license and stop.
13. Errors come as {"error": "...", "message": "..."}: 404 invalid_key, 403 revoked, 403 expired (with "renew_url"), 409 device_limit, 422 validation. Show the message to the user.
14. Show a "Renew license" button when the license has expired or ends within 7 days; it opens renew_url in the web browser. Keep renew_url saved. After paying, the user keeps the same key.
15. A license with "test": true is for development only. A release build must refuse it.
Never put any private key or password into the program.
TXT;
}
