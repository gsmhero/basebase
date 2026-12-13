<?php
declare(strict_types=1);

/*
 * Digital products: license keys, their release after payment, and activation.
 * A real key is released only when the administrator confirms the payment; a test payment gives a test key.
 */

const DIGITAL_STOCK = 1000000;                 // "unlimited" for keys generated at sale

/** orders.delivery_method of an order with nothing to ship. */
function digital_delivery(): string { return N_('Digital delivery'); }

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

function license_new(int $productId, bool $test, ?int $itemId = null): string {
    $code = license_code($test);
    q("INSERT INTO license_keys (product_id, code, source, is_test, order_item_id, issued_at) VALUES (?,?,'auto',?,?,?)", [$productId, $code, $test ? 1 : 0, $itemId, date('Y-m-d H:i:s')]);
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
            WHERE oi.product_id = ? AND o.payment_status = 'unpaid' AND oi.item_status <> 'returned'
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
                if (!q('UPDATE license_keys SET order_item_id = ?, issued_at = ? WHERE id = ? AND order_item_id IS NULL', [$iid, date('Y-m-d H:i:s'), $k])->rowCount()) { $have--; continue; }
                if (!license_free($pid)) license_pool_empty($pid);
            } else license_new($pid, (bool)$test, $iid);
            $new++;
        }
        digital_sync_stock($pid);
        if (!$test && $have >= (int)$it['qty'] && $it['item_status'] !== 'delivered') apply_item_status($it, 'delivered');
    }
    return $new;
}

/** Released keys of an order, grouped by order item: [item id => ['url' => download link, 'keys' => [codes], 'test' => bool]]. */
function digital_order_keys(int $oid): array {
    $out = [];
    foreach (rows('SELECT k.code, k.is_test, k.order_item_id, p.download_url FROM license_keys k JOIN order_items oi ON oi.id = k.order_item_id JOIN products p ON p.id = k.product_id WHERE oi.order_id = ? AND k.revoked = 0 ORDER BY k.id', [$oid]) as $r) {
        $i = (int)$r['order_item_id'];
        $out[$i] ??= ['url' => (string)$r['download_url'], 'keys' => [], 'test' => (bool)$r['is_test']];
        $out[$i]['keys'][] = $r['code'];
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

    $license = json_encode(['product_id' => $productId, 'key' => $code, 'device_id' => $deviceId, 'test' => (bool)$k['is_test'], 'activated_at' => date('c')], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!openssl_sign($license, $sig, product_signing($productId)['private_pem'], OPENSSL_ALGO_SHA256)) throw new RuntimeException('Signing failed: ' . openssl_error_string());
    return [200, ['license' => base64_encode($license), 'signature' => base64_encode($sig), 'test' => (bool)$k['is_test']]];
}

/** The text a seller pastes into an AI coder. English on purpose: it is read by the AI, not by the seller. */
function license_ai_prompt(int $productId): string {
    $url = site_url() . '/api/v1/license/activate';
    $public = trim(product_signing($productId)['public_pem']);
    return <<<TXT
Add license activation to my program. The license server is basebase.ru.

Product ID: {$productId}
Activation URL: {$url}
Public key (safe to embed in the program):
{$public}

How it must work:
1. At start, look for a saved license. If there is a valid one, run without using the network.
2. Otherwise ask the user for the license key.
3. Make a stable device_id for this computer: the SHA-256 hex of a machine identifier (never send personal data).
4. Send POST to the activation URL with JSON {"product_id": {$productId}, "key": "<key>", "device_id": "<device_id>"}.
5. Success (HTTP 200): {"license": "<base64>", "signature": "<base64>", "test": false}.
6. Verify: base64-decode both; check the signature over the decoded license bytes with RSA PKCS#1 v1.5 and SHA-256 using the public key above.
7. Then parse the license JSON and check that product_id is {$productId} and device_id is this computer. Only then save "license" and "signature" to disk.
8. Repeat the checks of steps 6 and 7 every time the saved license is loaded.
9. Errors come as {"error": "...", "message": "..."}: 404 invalid_key, 403 revoked, 409 device_limit, 422 validation. Show the message to the user.
10. A license with "test": true is for development only. A release build must refuse it.
Never put any private key or password into the program.
TXT;
}
