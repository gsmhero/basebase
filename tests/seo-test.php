<?php
declare(strict_types=1);
/** Search-friendly addresses: slugs, canonical redirects, noindex rules. Run: php tests/seo-test.php (needs mbstring) */
if (!extension_loaded('mbstring')) { echo "Needs mbstring\n"; exit(1); }
// slugify() lives in helpers.php, which needs the whole app: take the real function from there
preg_match('/^function slugify\(.*?^}/ms', file_get_contents(__DIR__ . '/../src/helpers.php'), $m);
eval($m[0]);
function rows(string $sql, array $p = []): array { return [['id' => 3, 'slug' => 'cosmetics']]; }
require __DIR__ . '/../src/seo.php';

$fail = 0; $n = 0;
function ok($c, string $w): void { global $fail, $n; $n++; if (!$c) { $fail++; echo "FAIL: $w\n"; } }

ok(seo_slug('Стеклянная ваза «Лето»') === 'steklyannaya-vaza-leto', 'Russian titles become Latin');
ok(seo_slug('  Glass  Vase, 30 cm! ') === 'glass-vase-30-cm', 'punctuation and spaces');
ok(seo_slug('') === '' && seo_slug('★★★') === '', 'nothing to make a slug from');
ok(seo_slug('Shop kit') === 'shop-kit', 'a real title starting with "shop" is kept');
ok(strlen(seo_slug(str_repeat('word ', 40))) <= 60 && !str_ends_with(seo_slug(str_repeat('word ', 40)), '-'), 'long titles are cut cleanly');
ok(seo_path('product', 47, 'Glass vase') === '/product/47-glass-vase' && seo_path('blog', 5, '★') === '/blog/5', 'paths keep the number');
ok(product_path(['id' => 9, 'title' => 'Mug'], 4) === '/product/9-mug?shop=4', 'the reseller travels in the query');
ok(category_url(['id' => 3, 'slug' => 'cosmetics']) === '/products/cosmetics' && category_url(3) === '/products/cosmetics' && category_url(99) === '/products?cat=99', 'category addresses');

ok(seo_target('/product/47-glass-vase', '/product/47-glass-vase') === null, 'already canonical: no redirect');
ok(seo_target('/product/47', '/product/47-glass-vase') === '/product/47-glass-vase', 'bare id redirects');
ok(seo_target('/product/47-old-name?shop=4', '/product/47-glass-vase') === '/product/47-glass-vase?shop=4', 'an old title redirects and keeps the query');
ok(seo_target('/products?cat=3&q=x', '/products/cosmetics', ['cat']) === '/products/cosmetics?q=x', 'old category query moves into the path');
ok(seo_target('/products/cosmetics?q=x', '/products/cosmetics', ['cat']) === null, 'filters on a category page stay');
ok(seo_target('/products/cosmetics?cat=3', '/products/cosmetics', ['cat']) === '/products/cosmetics', 'a leftover cat parameter is dropped');
ok(seo_target('/product/47-%D0%B2', '/product/47-glass-vase') === '/product/47-glass-vase', 'encoded paths are compared decoded');

ok(seo_private('/cabinet/products') && seo_private('/cart') && seo_private('/embed/product/3') && !seo_private('/product/3-x') && !seo_private('/'), 'private areas are not indexed');

function site_url(): string { return 'https://basebase.ru'; }
$_SERVER['REQUEST_URI'] = '/product/47-glass-vase?shop=4';
$GLOBALS['seo'] = ['canonical' => '/product/47-glass-vase', 'type' => 'product', 'image' => '/uploads/a.jpg', 'jsonld' => ['@type' => 'Product', 'name' => 'A</script>']];
$h = seo_head('Glass vase · basebase', 'A vase');
ok(str_contains($h, '<link rel="canonical" href="https://basebase.ru/product/47-glass-vase">') && !str_contains($h, 'shop=4'), 'canonical has no tracking query');
ok(str_contains($h, 'og:image" content="https://basebase.ru/uploads/a.jpg"') && str_contains($h, 'og:type" content="product"'), 'Open Graph');
ok(substr_count($h, '</script>') === 1 && str_contains($h, '</script>'), 'structured data cannot break out of its tag');
$_SERVER['REQUEST_URI'] = '/cabinet/products'; $GLOBALS['seo'] = [];
ok(str_contains(seo_head('x', 'y'), 'noindex') && !str_contains(seo_head('x', 'y'), 'canonical'), 'cabinet: noindex');
$_SERVER['REQUEST_URI'] = '/products'; $GLOBALS['seo'] = ['noindex' => true];
ok(str_contains(seo_head('x', 'y'), 'noindex'), 'filtered catalog: noindex');
$_SERVER['REQUEST_URI'] = '/products/cosmetics?page=2'; $_GET['page'] = '2'; $GLOBALS['seo'] = ['canonical' => '/products/cosmetics'];
ok(str_contains(seo_head('x', 'y'), 'href="https://basebase.ru/products/cosmetics?page=2"'), 'page 2 is its own canonical');

echo $fail ? "\n$fail of $n FAILED\n" : "All $n checks passed\n";
exit($fail ? 1 : 0);
