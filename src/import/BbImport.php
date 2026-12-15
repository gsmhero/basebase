<?php
declare(strict_types=1);

/* The importer is a standalone library: outside Basebase (tests, Sysfera) these fall back to the English text. Inside Basebase src/i18n.php defines the real ones. */
if (!function_exists('t')) { function t(string $key, array $p = []): string { $m = []; foreach ($p as $k => $v) $m['{' . $k . '}'] = (string)$v; return strtr($key, $m); } }
if (!function_exists('N_')) { function N_(string $s): string { return $s; } }

/**
 * Basebase product import: validation / planning (pure, unit-tested) and the thin database layer.
 * Parsing and column mapping live in SheetReader + ImportKit (shared with Sysfera).
 */
final class BbImport {
    public const MAX_IMAGES = 8;       // main image + 7 gallery images, same cap as the API and the product form
    public const TIME_BUDGET = 18;     // seconds of work per request; the page then continues by itself

    public static function catalog(): array { static $c; return $c ??= require __DIR__ . '/catalog.php'; }

    /** Marks duplicate SKUs inside the file: the first row wins, later ones are reported and skipped. @return array<int,int> line => first line */
    public static function duplicates(array $rows): array {
        $seen = []; $dupe = [];
        foreach ($rows as $r) {
            $sku = self::key($r['v']['sku'] ?? '');
            if ($sku === '') continue;
            if (isset($seen[$sku])) $dupe[$r['line']] = $seen[$sku]; else $seen[$sku] = $r['line'];
        }
        return $dupe;
    }

    public static function key(string $s): string { return ImportKit::lower(trim($s)); }

    /**
     * Decides what to do with one extracted row.
     * @param array|null $existing the seller's product with the same SKU (or title when the row has no SKU)
     * @param array $opts ['status' => 'active'|'draft']
     * @param callable $category name => category id|null
     * @return array{action:string,errors:list<string>,warnings:list<string>,d:array}
     *   action: create | update | error ; d = normalised values (only what the row provides)
     */
    public static function plan(array $row, ?array $existing, array $opts, callable $category): array {
        $v = $row['v']; $errors = []; $warn = []; $priceBad = false;
        foreach ($row['errors'] as $e) {
            $label = ['price' => t('Price'), 'promo' => t('Promo Price'), 'stock' => t('Stock')][$e['field']] ?? $e['field'];
            $errors[] = $e['code'] === 'bad_int' ? t('{label}: “{value}” is not a valid number.', ['label' => $label, 'value' => $e['value']]) : t('{label}: “{value}” is not a valid amount.', ['label' => $label, 'value' => $e['value']]);
            if ($e['field'] === 'price') $priceBad = true;
        }
        $d = [];
        $sku = trim((string)($v['sku'] ?? ''));
        if ($sku !== '') { if (ImportKit::len($sku) > 80) { $warn[] = t('SKU is longer than 80 characters and was cut.'); $sku = ImportKit::cut($sku, 80); } $d['sku'] = $sku; }
        elseif (!$existing) $warn[] = t('No SKU in this row: re-importing the file will match it by product name.');

        $title = trim((string)($v['title'] ?? ''));
        if ($title !== '') { if (ImportKit::len($title) > 255) { $warn[] = t('Name is longer than 255 characters and was cut.'); $title = ImportKit::cut($title, 255); } $d['title'] = $title; }
        elseif (!$existing) $errors[] = t('Product name is missing.');

        $price = $v['price'] ?? null;
        if ($price !== null && $price <= 0) { $errors[] = t('Price must be greater than zero.'); $priceBad = true; $price = null; }
        if ($price === null && !$existing && !$priceBad) $errors[] = t('Price is missing.');
        if ($price !== null) $d['price'] = round($price, 2);

        if (array_key_exists('promo', $v)) {
            $basis = $d['price'] ?? ($existing ? (float)$existing['price'] : 0.0);
            if ($v['promo'] > 0 && $v['promo'] < $basis) $d['promo'] = round($v['promo'], 2);
            else $warn[] = t('Promo Price must be lower than Price: ignored.');
        }
        if (array_key_exists('stock', $v)) { if ($v['stock'] < 0) { $warn[] = t('Negative stock set to 0.'); $d['stock'] = 0; } else $d['stock'] = min(10000000, $v['stock']); }

        $short = trim((string)($v['short'] ?? ''));
        if ($short !== '') $d['short'] = ImportKit::cut($short, 500);
        $desc = trim((string)($v['desc'] ?? ''));
        if ($desc !== '') $d['desc'] = ImportKit::cut($desc, 20000);

        if (!empty($v['category'])) {
            $cid = $category((string)$v['category']);
            if ($cid) $d['category'] = $cid; else $warn[] = t('Category “{name}” does not exist on Basebase: left empty.', ['name' => ImportKit::cut((string)$v['category'], 60)]);
        }

        if (!empty($v['images'])) {
            $urls = [];
            foreach ($v['images'] as $u) { if (str_starts_with(strtolower($u), 'http://')) $u = 'https://' . substr($u, 7); $urls[] = $u; }
            if (count($urls) > self::MAX_IMAGES) $warn[] = t('Only the first {n} images are used.', ['n' => self::MAX_IMAGES]);
            $d['images'] = array_slice($urls, 0, self::MAX_IMAGES);
        }

        $attrs = [];
        foreach (array_slice($row['attrs'], 0, 60) as $a) $attrs[] = $a;
        if (count($row['attrs']) > 60) $warn[] = t('Only the first 60 characteristics are kept.');
        if ($attrs) $d['attrs'] = $attrs;

        if ($errors) return ['action' => 'error', 'errors' => $errors, 'warnings' => $warn, 'd' => $d];
        return ['action' => $existing ? 'update' : 'create', 'errors' => [], 'warnings' => $warn, 'd' => $d];
    }

    /** Merges imported characteristics into the stored ones (same section+name is replaced, others stay). */
    public static function mergeAttrs(array $old, array $new): array {
        $idx = [];
        foreach ($old as $i => $a) $idx[self::key(($a['section'] ?? '') . '|' . ($a['name'] ?? ''))] = $i;
        foreach ($new as $a) {
            $k = self::key($a['section'] . '|' . $a['name']);
            if (isset($idx[$k])) $old[$idx[$k]] = $a; else { $old[] = $a; $idx[$k] = count($old) - 1; }
        }
        return array_values($old);
    }

    public static function shortFrom(string $desc): string {
        return ImportKit::cut(trim(preg_replace('/\s+/u', ' ', $desc)), 200);
    }

    /* ---------------- database layer ---------------- */

    /** The seller's live product for this row: by SKU, else (rows without SKU) by name. */
    public static function find(int $vid, array $row): ?array {
        $p = self::match($vid, $row);
        return empty($p['is_digital']) ? $p : null;   // a spreadsheet never overwrites a digital product
    }

    private static function match(int $vid, array $row): ?array {
        $sku = trim((string)($row['v']['sku'] ?? ''));
        if ($sku !== '') return row("SELECT * FROM products WHERE vendor_id = ? AND status <> 'archived' AND sku = ? ORDER BY id LIMIT 1", [$vid, $sku]);
        $t = trim((string)($row['v']['title'] ?? ''));
        return $t === '' ? null : row("SELECT * FROM products WHERE vendor_id = ? AND status <> 'archived' AND (sku IS NULL OR sku = '') AND LOWER(title) = LOWER(?) ORDER BY id LIMIT 1", [$vid, $t]);
    }

    public static function categoryId(string $name): ?int {
        static $cache = [];
        $k = self::key($name);
        if (!array_key_exists($k, $cache)) $cache[$k] = (int)val('SELECT id FROM categories WHERE LOWER(name) = LOWER(?) OR LOWER(name_ru) = LOWER(?) ORDER BY parent_id DESC LIMIT 1', [trim($name), trim($name)]) ?: null;
        return $cache[$k];
    }

    /** Writes one planned row. @return array{id:int,created:bool,images_ok:?bool} */
    public static function apply(int $vid, array $plan, ?array $p, array $opts): array {
        $d = $plan['d'];
        $imagesOk = null;
        $image = $p['image'] ?? null; $gallery = json_decode((string)($p['gallery'] ?? '[]'), true) ?: []; $hash = $p['ext_img_hash'] ?? null;
        if (!empty($d['images'])) {
            $h = md5(implode('|', $d['images']));
            if ($h !== $hash || !$image) {
                $saved = []; $t0 = microtime(true);
                foreach ($d['images'] as $u) {
                    if (microtime(true) - $t0 > 25) break;      // dead CDN links must not stall the whole import
                    if ($f = api_fetch_image($u)) $saved[] = $f;
                }
                if ($saved) { $image = $saved[0]; $gallery = array_slice($saved, 1); $hash = $h; $imagesOk = count($saved) === count($d['images']); }
                else $imagesOk = false;
            }
        }
        $attrs = json_decode((string)($p['attrs'] ?? '[]'), true) ?: [];
        if (!empty($d['attrs'])) $attrs = self::mergeAttrs($attrs, $d['attrs']);

        $title = $d['title'] ?? $p['title'];
        $price = $d['price'] ?? (float)$p['price'];
        $promo = array_key_exists('promo', $d) ? $d['promo'] : ($p ? ($p['promo_price'] !== null && (float)$p['promo_price'] < $price ? $p['promo_price'] : null) : null);
        $stock = $d['stock'] ?? (int)($p['stock'] ?? 0);
        $desc = $d['desc'] ?? (string)($p['description'] ?? '');
        $short = $d['short'] ?? (isset($d['desc']) ? self::shortFrom($d['desc']) : (string)($p['short_desc'] ?? ''));
        $cat = $d['category'] ?? ($p['category_id'] ?? null);
        $sku = $d['sku'] ?? ($p['sku'] ?? null);
        if ($p && !empty(json_decode((string)($p['variants'] ?? 'null'), true))) $stock = (int)$p['stock'];   // stock of variable products is counted per option
        $data = [$title, $short, $desc, $price, $promo, $stock, $cat, $sku, $image, json_encode($gallery), json_encode($attrs, JSON_UNESCAPED_UNICODE), $hash];
        if ($p) {
            q('UPDATE products SET title=?, short_desc=?, description=?, price=?, promo_price=?, stock=?, category_id=?, sku=?, image=?, gallery=?, attrs=?, ext_img_hash=? WHERE id=? AND vendor_id=?', [...$data, $p['id'], $vid]);
            return ['id' => (int)$p['id'], 'created' => false, 'images_ok' => $imagesOk];
        }
        q('INSERT INTO products (title, short_desc, description, price, promo_price, stock, category_id, sku, image, gallery, attrs, ext_img_hash, status, vendor_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
          [...$data, ($opts['status'] ?? 'active') === 'draft' ? 'draft' : 'active', $vid]);
        return ['id' => (int)db()->lastInsertId(), 'created' => true, 'images_ok' => $imagesOk];
    }

    /* ---------------- job files (uploaded file + parsed state), private to the seller ---------------- */

    public static function dir(): string { $d = ROOT . '/storage/import'; if (!is_dir($d)) @mkdir($d, 0775, true); return $d; }
    public static function path(int $vid, string $token, string $ext): ?string {
        return preg_match('/^[a-f0-9]{24}$/', $token) ? self::dir() . "/$vid-$token.$ext" : null;
    }
    public static function load(int $vid, string $token): ?array {
        $f = self::path($vid, $token, 'json');
        if (!$f || !is_file($f)) return null;
        $j = json_decode((string)file_get_contents($f), true);
        return is_array($j) ? $j : null;
    }
    public static function save(int $vid, string $token, array $job): void {
        $f = self::path($vid, $token, 'json');
        if ($f) file_put_contents($f, json_encode($job, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
    }
    public static function sweep(): void {
        foreach (glob(self::dir() . '/*') ?: [] as $f) if (is_file($f) && basename($f) !== '.gitkeep' && filemtime($f) < time() - 2 * 86400) @unlink($f);
    }
}
