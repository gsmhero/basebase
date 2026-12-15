<?php
declare(strict_types=1);

/* ---------- search-friendly addresses ----------
 * /product/47-glass-vase   /blog/12-my-first-post   /set/3-summer-kit   /products/cosmetics
 * The number stays in the address and is what finds the page, so a renamed product keeps working: the old address
 * answers 301 and points to the current one. */

/** A short Latin slug for a title ('' when the title has nothing to make one from). */
function seo_slug(string $title, int $max = 60): string {
    $s = slugify($title);
    if ($s === 'shop' && stripos($title, 'shop') === false && stripos($title, 'шоп') === false) return '';
    return rtrim(substr($s, 0, $max), '-');
}

function seo_path(string $kind, int $id, string $title): string {
    $s = seo_slug($title);
    return '/' . $kind . '/' . $id . ($s !== '' ? '-' . $s : '');
}

/** Address of a product; $shop adds the reseller the buyer came from. */
function product_path(array $p, int $shop = 0): string {
    return seo_path('product', (int)$p['id'], (string)($p['title'] ?? '')) . ($shop ? '?shop=' . $shop : '');
}

/** Address of a catalog category (a row with an id, or an id). Unknown ids fall back to the old query form. */
function category_url($c): string {
    static $slugs = null;
    $id = is_array($c) ? (int)$c['id'] : (int)$c;
    if (is_array($c) && !empty($c['slug'])) return '/products/' . $c['slug'];
    $slugs ??= array_column(rows('SELECT id, slug FROM categories'), 'slug', 'id');
    return isset($slugs[$id]) ? '/products/' . $slugs[$id] : '/products?cat=' . $id;
}

/**
 * Where a request should be sent so that it ends up at its one canonical address; null when it is already there.
 * $drop lists query parameters that the canonical path now carries.
 */
function seo_target(string $uri, string $canonical, array $drop = []): ?string {
    $path = rawurldecode((string)(parse_url($uri, PHP_URL_PATH) ?? '/'));
    parse_str((string)parse_url($uri, PHP_URL_QUERY), $q);
    $had = count($q);
    foreach ($drop as $k) unset($q[$k]);
    if ($path === $canonical && count($q) === $had) return null;
    return $canonical . ($q ? '?' . http_build_query($q) : '');
}

function seo_redirect(string $canonical, array $drop = []): void {
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) return;
    $to = seo_target($_SERVER['REQUEST_URI'] ?? '/', $canonical, $drop);
    if ($to === null) return;
    header('Location: ' . $to, true, 301);
    exit;
}

/** Pages that must not be indexed: the cabinet, carts, forms and anything that is not a normal answer. */
function seo_private(string $path): bool {
    $first = explode('/', trim($path, '/'))[0] ?? '';
    return in_array($first, ['cabinet', 'admin', 'cart', 'login', 'register', 'logout', 'do', 'embed', 'watch', 'renew', 'reset', 'invite', 'api'], true) || http_response_code() >= 400;
}

/** The public address of the site, also where the mailer is not loaded. */
function seo_base(): string {
    return function_exists('site_url') ? site_url() : (!empty($_SERVER['HTTPS']) ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'www.basebase.ru');
}

/** <link rel=canonical>, robots and Open Graph tags for the page being drawn. Pages tune it through $GLOBALS['seo']. */
function seo_head(string $title, string $desc): string {
    $path = (string)(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/');
    $seo = $GLOBALS['seo'] ?? [];
    $o = '';
    if (!empty($seo['noindex']) || seo_private($path)) return '<meta name="robots" content="noindex,follow">' . "\n";
    $page = (int)($_GET['page'] ?? 1);
    $url = seo_base() . ($seo['canonical'] ?? $path) . ($page > 1 ? '?page=' . $page : '');
    $h = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $o .= '<link rel="canonical" href="' . $h($url) . '">' . "\n";
    $o .= '<meta property="og:site_name" content="basebase"><meta property="og:type" content="' . $h($seo['type'] ?? 'website') . '">' . "\n";
    $o .= '<meta property="og:title" content="' . $h($title) . '"><meta property="og:description" content="' . $h($desc) . '"><meta property="og:url" content="' . $h($url) . '">' . "\n";
    if (!empty($seo['image'])) $o .= '<meta property="og:image" content="' . $h(preg_match('~^https?://~', $seo['image']) ? $seo['image'] : seo_base() . '/' . ltrim($seo['image'], '/')) . '"><meta name="twitter:card" content="summary_large_image">' . "\n";
    if (!empty($seo['jsonld'])) $o .= '<script type="application/ld+json">' . json_encode($seo['jsonld'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . '</script>' . "\n";
    return $o;
}
