<?php
declare(strict_types=1);
/** Blog text with pasted Basebase codes. Run: php tests/richtext-test.php (needs mbstring) */
if (!extension_loaded('mbstring')) { echo "Needs mbstring\n"; exit(1); }
require __DIR__ . '/../src/richtext.php';
$fail = 0; $n = 0;
function ok($c, string $w): void { global $fail, $n; $n++; if (!$c) { $fail++; echo "FAIL: $w\n"; } }
function code(int $id, string $q = ''): string { return '<iframe src="https://basebase.ru/embed/product/' . $id . $q . '" width="100%" height="260" style="border:0;max-width:720px" loading="lazy" title="basebase.ru"></iframe><script async src="https://basebase.ru/assets/embed.js"></script>'; }

$r = post_body_html("Hello <b>x</b>\n" . code(40) . "\nBye");
ok(substr_count($r, '<iframe') === 1 && str_contains($r, 'src="https://basebase.ru/embed/product/40"') && str_contains($r, 'Hello &lt;b&gt;x&lt;/b&gt;<br />') && str_contains($r, 'Bye'), 'a pasted block code becomes the block, text stays escaped');
ok(substr_count($r, '<script') === 1 && str_ends_with($r, '<script async src="/assets/embed.js"></script>'), 'one resize script, ours');
ok(!str_contains(post_body_html('plain text'), '<script'), 'no script without a block');
$m = post_body_html(code(40) . "\n\n" . code(41) . "\n " . code(42));
ok(substr_count($m, '<iframe') === 1 && str_contains($m, 'src="https://basebase.ru/embed/products?ids=40,41,42"'), 'product codes in a row make one block');
$m = post_body_html(code(40) . "\nbetween\n" . code(41));
ok(substr_count($m, '<iframe') === 2 && str_contains($m, 'between'), 'text between keeps blocks apart');
ok(substr_count(post_body_html(code(7) . code(7)), '<iframe') === 1 && !str_contains(post_body_html(code(7) . code(7)), 'ids='), 'the same product twice shows once');
$m = post_body_html(code(1, '?shop=8') . code(2));
ok(str_contains($m, 'products?ids=1,2&amp;shop=8'), 'the reseller is kept');
$m = post_body_html(implode('', array_map('code', range(1, 14))));
ok(str_contains($m, 'ids=1,2,3,4,5,6,7,8,9,10,11,12"') && str_contains($m, 'ids=13,14"'), 'twelve cards to a block');
ok(!str_contains(post_body_html('<iframe src="https://evil.example/embed/product/1"></iframe>'), '<iframe') && !str_contains(post_body_html('<iframe src="https://basebase.ru.evil.example/embed/product/1"></iframe>'), '<iframe'), 'only basebase.ru');
ok(!str_contains(post_body_html('<iframe src="https://basebase.ru/embed/product/1" onload="alert(1)"></iframe>'), 'onload'), 'attributes are never copied');

$a = post_body_html('See <a href="https://basebase.ru/product/49?shop=8">Бегущий <телёнок></a> now');
ok(str_contains($a, '<a href="https://basebase.ru/product/49?shop=8">Бегущий &lt;телёнок&gt;</a>') === false && str_contains($a, 'See &lt;a href'), 'a link with markup inside is left as text');
$a = post_body_html('See <a href="https://basebase.ru/product/49?shop=8">Бегущий телёнок</a> now');
ok(str_contains($a, '<a href="https://basebase.ru/product/49?shop=8">Бегущий телёнок</a>') && str_contains($a, 'See ') && str_contains($a, ' now'), 'a link to a Basebase page is a link');
ok(!str_contains(post_body_html('<a href="https://evil.example/x">hi</a>'), '<a ') && !str_contains(post_body_html('<a href="javascript:alert(1)">hi</a>'), '<a '), 'other links stay text');
ok(!str_contains(post_body_html('<a href="https://basebase.ru/product/1" onclick="x()">hi</a>'), 'onclick'), 'link attributes are never copied');

ok(post_excerpt('Intro ' . code(40) . ' and <a href="https://basebase.ru/product/49">a vase</a> end', 100) === 'Intro and a vase end', 'preview: blocks vanish, links shrink to words');
echo $fail ? "\n$fail of $n FAILED\n" : "All $n checks passed\n";
exit($fail ? 1 : 0);
