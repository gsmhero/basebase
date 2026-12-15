<?php
/* /sitemap.xml and /robots.txt: what search engines may index. */
$base = site_url();
if (($seg[0] ?? '') === 'robots.txt') {
    header('Content-Type: text/plain; charset=utf-8');
    echo "User-agent: *\nDisallow: /cabinet\nDisallow: /admin\nDisallow: /cart\nDisallow: /do/\nDisallow: /embed/\nDisallow: /api/\nDisallow: /login\nDisallow: /register\nDisallow: /*?*sort=\nDisallow: /*?*q=\n\nSitemap: $base/sitemap.xml\n";
    exit;
}
header('Content-Type: application/xml; charset=utf-8');
$urls = [];
$add = function (string $path, ?string $mod = null) use (&$urls, $base) { $urls[] = '<url><loc>' . htmlspecialchars($base . $path, ENT_XML1) . '</loc>' . ($mod ? '<lastmod>' . date('Y-m-d', (int)strtotime($mod)) . '</lastmod>' : '') . '</url>'; };
foreach (['/', '/products', '/blogs', '/faq', '/howto', '/about', '/disclaimer', '/privacy', '/cookies'] as $p) $add($p);
foreach (rows('SELECT c.slug FROM categories c WHERE c.hidden = 0 AND EXISTS (SELECT 1 FROM products p WHERE p.status = "active" AND (p.category_id = c.id OR p.category_id IN (SELECT id FROM categories WHERE parent_id = c.id)))') as $c) $add('/products/' . $c['slug']);
foreach (rows('SELECT id, title FROM products WHERE status = "active" ORDER BY id DESC LIMIT 20000') as $p) $add(product_path($p));
foreach (rows('SELECT slug FROM vendors WHERE status = "active" AND hidden = 0 AND slug IS NOT NULL AND slug <> ""') as $v) $add('/shop/' . $v['slug']);
foreach (rows('SELECT id, title, created_at FROM posts WHERE status = "published" ORDER BY id DESC LIMIT 20000') as $p) $add(seo_path('blog', (int)$p['id'], (string)$p['title']), $p['created_at']);
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n" . implode("\n", $urls) . "\n</urlset>\n";
