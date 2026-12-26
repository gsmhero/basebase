<?php
declare(strict_types=1);
/**
 * How-to guides and the About us page: saving, language fallback, what visitors see, the footer link, and that only an
 * administrator can change them. The real page files are run in a child process against a temporary SQLite database.
 * Run:  php tests/content-test.php   (needs pdo_sqlite and mbstring)
 */
if (!extension_loaded('pdo_sqlite') || !extension_loaded('mbstring')) { echo "Needs pdo_sqlite and mbstring\n"; exit(1); }

$child = ($argv[1] ?? '') === '--child';
define('ROOT', dirname(__DIR__));
$dbFile = $child ? $argv[2] : (string)tempnam(sys_get_temp_dir(), 'bbc');
function db(): PDO { static $p; return $p ??= new PDO('sqlite:' . $GLOBALS['dbFile'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]); }
require ROOT . '/src/helpers.php';
require ROOT . '/src/i18n.php';
require ROOT . '/src/content.php';

if ($child) {   // one web request: [page file, signed-in user id, method, url, post]
    [$file, $uid, $method, $url, $post] = json_decode(base64_decode($argv[3]), true);
    ob_start();
    register_shutdown_function(fn() => print("\nSTATUS=" . (http_response_code() ?: 200)));
    $_SESSION = ['csrf' => 'tok'] + ($uid ? ['uid' => $uid] : []);
    $_SERVER['REQUEST_METHOD'] = $method; $_SERVER['REQUEST_URI'] = $url;
    $_POST = $post;
    $seg = explode('/', trim($url, '/'));
    require ROOT . '/src/pages/' . $file;
    exit;
}

register_shutdown_function(fn() => @unlink($dbFile));
foreach ([
    'CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, name TEXT, role TEXT, owner_id INT, perms TEXT, lang TEXT)',
    'CREATE TABLE vendors (id INTEGER PRIMARY KEY, user_id INT, slug TEXT, shop_name TEXT, avatar TEXT, commission_pct REAL)',
    'CREATE TABLE notifications (id INTEGER PRIMARY KEY, user_id INT, is_read INT)',
    'CREATE TABLE messages (id INTEGER PRIMARY KEY, to_id INT, is_read INT)',
    'CREATE TABLE cart_items (user_id INT, qty INT)',
    'CREATE TABLE wishlist (user_id INT, product_id INT)',
    'CREATE TABLE settings (k TEXT, v TEXT)',   // the FAQ reads the commission rate
    "CREATE TABLE content_pages (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT UNIQUE, title_ru TEXT NOT NULL DEFAULT '', title_en TEXT NOT NULL DEFAULT '', body_ru TEXT NOT NULL, body_en TEXT NOT NULL, position INT NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'published')",
    trim(preg_replace('~^--.*$~m', '', file_get_contents(ROOT . '/database/migrations/015_content_sections.sql')), " \r\n;"),
    "INSERT INTO users (id, email, name, role) VALUES (1, 'a@x', 'Admin', 'admin'), (2, 'v@x', 'Seller', 'vendor'), (3, 'c@x', 'Buyer', 'customer'), (4, 'g@x', 'Agent', 'agent'), (5, 's@x', 'Supp', 'supplier')",
    "INSERT INTO users (id, email, name, role, owner_id, perms) VALUES (6, 't@x', 'Admin staff', 'customer', 1, 'blog')",
] as $sql) q($sql);

$fail = 0; $n = 0;
function ok($cond, string $what): void { global $fail, $n; $n++; if (!$cond) { $fail++; echo "FAIL: $what\n"; } }
/** Runs a page; returns [status, html]. */
function web(string $file, int $uid, string $url, ?array $post = null): array {
    $php = [PHP_BINARY];
    if (!php_ini_loaded_file()) $php = [PHP_BINARY, '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=pdo_sqlite', '-d', 'extension=mbstring'];
    $req = base64_encode(json_encode([$file, $uid, $post === null ? 'GET' : 'POST', $url, $post ?? []]));
    $p = proc_open([...$php, __FILE__, '--child', $GLOBALS['dbFile'], $req], [1 => ['pipe', 'w']], $io);
    $out = stream_get_contents($io[1]); proc_close($p);
    preg_match('/\nSTATUS=(\d+)$/', $out, $m);
    return [(int)($m[1] ?? 0), $out];
}
$count = fn(): int => (int)val('SELECT COUNT(*) FROM content_pages');
$guide = ['_t' => 'tok', 'title_ru' => 'Как собрать товар', 'body_ru' => "Откройте каталог.\r\nНажмите кнопку.", 'title_en' => 'How to collect', 'body_en' => 'Open the catalog.', 'position' => '2', 'status' => 'published'];

/* ---------- only an administrator can change the texts ---------- */
foreach (['guest' => 0, 'vendor' => 2, 'customer' => 3, 'agent' => 4, 'supplier' => 5, 'staff of the admin' => 6] as $who => $uid) {
    [$s1] = web('admin/content.php', $uid, '/admin/content/new', $guide);
    [$s2] = web('admin/content.php', $uid, '/admin/content/about', ['_t' => 'tok', 'body_ru' => 'x']);
    [, $html] = web('admin/content.php', $uid, '/admin/content');
    ok($count() === 0, "$who cannot save");
    ok($uid === 0 ? !str_contains($html, 'name="_t"') : ($s1 === 403 && $s2 === 403), "$who is refused");
}
[$s] = web('admin/content.php', 1, '/admin/content/new', ['_t' => 'wrong'] + $guide);
ok($s === 419 && $count() === 0, 'a form without the right token is refused');

/* ---------- add and edit ---------- */
web('admin/content.php', 1, '/admin/content/new', $guide);
$g = content_items('howto')[0] ?? [];
ok($count() === 1 && $g['title_en'] === 'How to collect' && (int)$g['position'] === 2, 'admin adds a guide');
ok(($g['body_ru'] ?? '') === "Откройте каталог.\nНажмите кнопку.", 'line breaks are normalised');
$id = (int)($g['id'] ?? 0);
web('admin/content.php', 1, "/admin/content/$id", ['title_en' => 'How to collect products'] + $guide);
ok($count() === 1 && content_item('howto', $id)['title_en'] === 'How to collect products', 'admin edits a guide');
[, $html] = web('admin/content.php', 1, "/admin/content/$id");
ok(str_contains($html, 'value="How to collect products"') && str_contains($html, 'Откройте каталог.'), 'the edit form is filled in');
ok(str_contains($html, 'class="rich-bar"') && str_contains($html, '&lt;p&gt;Откройте каталог.&lt;br&gt;'), 'the editor gets the formatting buttons and the old plain text as paragraphs');
[, $html] = web('admin/content.php', 1, '/admin/content/new', ['title_ru' => 'Только заголовок', 'body_ru' => '  ', 'title_en' => '', 'body_en' => ''] + $guide);
ok($count() === 1 && str_contains($html, 'value="Только заголовок"'), 'a guide without a text is not saved and the typed title stays in the form');
web('admin/content.php', 1, '/admin/content/new', ['title_ru' => 'Черновик', 'status' => 'draft', 'position' => '1'] + $guide);
web('admin/content.php', 1, '/admin/content/new', ['title_ru' => '', 'body_ru' => '', 'title_en' => 'English only <script>', 'position' => '3'] + $guide);
ok($count() === 3 && count(content_items('howto')) === 2, 'drafts are not in the public list');
ok(array_column(content_items('howto', true), 'position') == [1, 2, 3], 'guides are in the order set by the admin');

/* ---------- what visitors see ---------- */
[$s, $html] = web('howto.php', 0, '/howto');
ok($s === 200 && str_contains($html, 'Как собрать товар') && !str_contains($html, 'Черновик'), 'visitor sees the published guides in Russian');
ok(str_contains($html, 'English only &lt;script&gt;') && !str_contains($html, 'only <script>'), 'English is shown when Russian is empty, and escaped');
ok(str_contains($html, 'href="/about">О нас</a>') && str_contains($html, 'href="/howto">Инструкции</a>'), 'the footer links to About us and How to');
ok(!str_contains($html, '/admin/content'), 'no edit button for visitors');
ok(content_text(content_item('howto', $id), 'title', 'en') === 'How to collect products', 'English visitors get English');

[$s, $html] = web('about.php', 0, '/about');
ok($s === 200 && str_contains($html, '<h1>О нас</h1>') && str_contains($html, 'Маркетплейс'), 'About us has a built-in text until it is written');
web('admin/content.php', 1, '/admin/content/about', ['_t' => 'tok', 'title_ru' => '', 'body_ru' => 'Мы <b>базабаза</b>', 'title_en' => '', 'body_en' => 'We are basebase']);
web('admin/content.php', 1, '/admin/content/about', ['_t' => 'tok', 'title_ru' => 'Наша команда', 'body_ru' => 'Мы <b>базабаза</b>', 'title_en' => '', 'body_en' => 'We are basebase']);
ok((int)val("SELECT COUNT(*) FROM content_pages WHERE slug = 'about'") === 1, 'About us is one page, updated in place');
[, $html] = web('about.php', 0, '/about');
ok(str_contains($html, '<h1>Наша команда</h1>') && str_contains($html, '<p>Мы &lt;b&gt;базабаза&lt;/b&gt;</p>'), 'visitor sees the admin text; plain text stays escaped');
ok(content_text(content_page('about'), 'body', 'en') === 'We are basebase' && content_text(content_page('about'), 'title', 'en') === 'Наша команда', 'language fallback on About us');
ok(count(content_items('howto', true)) === 3 && content_item('howto', (int)content_page('about')['id']) === null, 'About us is not one of the guides');

/* ---------- formatted text ---------- */
$rich = '<h2>T</h2><p><strong>a</strong> <em>b</em> <u>c</u> <s>d</s></p><ul><li>x</li></ul><ol><li><span class="fs-xl">y</span></li></ol>';
ok(content_sanitize($rich) === $rich, 'sizes, styles and lists are kept');
ok(content_sanitize('<div><b>a</b> <i>b</i> <font size="5">c</font></div>') === '<p><strong>a</strong> <em>b</em> <span class="fs-l">c</span></p>', 'browser editor tags are normalised');
ok(content_sanitize('one<div>two</div>') === '<p>one</p><p>two</p>', 'loose text gets a paragraph');
ok(content_sanitize('<p><ul><li>a</li></ul></p>') === '<ul><li>a</li></ul>', 'a list inside a paragraph is moved out');
$out = content_sanitize('<p onclick="a()" style="x">hi<script>alert(1)</script><img src=x onerror=a()><a href="javascript:a()">link</a><span class="x" style="y">s</span><iframe src=x></iframe><svg/onload=a()> &lt;script&gt; <scr<script></script>ipt>z</p><!-- c -->');
ok(!preg_match('~<(?!/?(p|strong|em|u|s|ul|ol|li|h2|h3|br)>|/span>|span class="fs-(s|m|l|xl)">)~', $out) && !str_contains($out, 'alert') && str_contains($out, '&lt;script&gt;') && str_contains($out, 'link'), 'scripts, links, attributes and unknown tags are removed');
ok(content_sanitize('<div><ul><li>a</li></ul></div>') === '<ul><li>a</li></ul>', 'no empty paragraph is left around a list');
ok(content_sanitize('<p><br></p><p>&nbsp;</p>') === '', 'an editor with no text is empty');
ok(content_sanitize('<p><b>a</p><p>b</b></p>') === '<p><strong>a</strong></p><p>b</p>', 'unclosed tags are closed');
ok(content_input(['rich' => '1', 'body_ru' => 'a <img src=x>'])['body_ru'] === '<p>a </p>', 'editor input is always cleaned');
$before = $count();
web('admin/content.php', 1, '/admin/content/new', ['_t' => 'tok', 'rich' => '1', 'title_ru' => 'Пустой', 'body_ru' => '<p><br></p>', 'title_en' => '', 'body_en' => '<br>', 'position' => '9', 'status' => 'published']);
ok($count() === $before, 'a guide with an empty editor is not saved');
web('admin/content.php', 1, '/admin/content/about', ['_t' => 'tok', 'rich' => '1', 'title_ru' => '', 'body_ru' => '<h2>Кто мы</h2><p><font size="6">Мы</font><img src=x onerror=a()></p>', 'title_en' => '', 'body_en' => '<p><br></p>']);
[, $html] = web('about.php', 0, '/about');
ok(str_contains($html, '<h2>Кто мы</h2><p><span class="fs-xl">Мы</span></p>') && !str_contains($html, 'onerror'), 'visitor sees the formatting and nothing else');
ok(content_page('about')['body_en'] === '' && str_contains($html, 'content="Кто мы Мы"'), 'empty language stays empty; the description is plain text');

/* ---------- page names ---------- */
web('admin/content.php', 1, '/admin/content', ['_t' => 'tok', 'do' => 'name', 'title_ru' => 'Помощь <b>', 'title_en' => '']);
[, $html] = web('howto.php', 0, '/howto');
ok(str_contains($html, '<h1>Помощь &lt;b&gt;</h1>') && str_contains($html, 'href="/howto">Помощь &lt;b&gt;</a>'), 'the How to page and footer use the new name, escaped');
ok(content_name('howto') !== 'How to' && count(content_items('howto', true)) === 3, 'the name row is not a guide');
web('admin/content.php', 1, '/admin/content', ['_t' => 'tok', 'do' => 'name', 'title_ru' => '', 'title_en' => '']);
[, $html] = web('howto.php', 0, '/howto');
ok(str_contains($html, '<h1>Инструкции</h1>'), 'an empty name gives the standard one back');
web('admin/content.php', 1, '/admin/content/about', ['_t' => 'tok', 'rich' => '1', 'title_ru' => 'О проекте', 'body_ru' => '<p>Текст</p>', 'title_en' => '', 'body_en' => '']);
[, $html] = web('howto.php', 0, '/howto');
ok(str_contains($html, 'href="/about">О проекте</a>'), 'the footer uses the About us name');
foreach ([0, 2] as $uid) web('admin/content.php', $uid, '/admin/content', ['_t' => 'tok', 'do' => 'name', 'title_ru' => 'Взлом']);
ok(!str_contains((string)(content_page('howto')['title_ru'] ?? ''), 'Взлом'), 'only an administrator can rename');

/* ---------- FAQ items ---------- */
$item = ['_t' => 'tok', 'rich' => '1', 'title_ru' => 'Есть ли доставка?', 'body_ru' => '<p><b>Да</b><img src=x onerror=a()></p>', 'title_en' => '', 'body_en' => '', 'position' => '1', 'status' => 'published'];
foreach ([0, 2, 3, 6] as $uid) web('admin/content.php', $uid, '/admin/content/faq/new', $item);
ok(content_items('faq', true) === [], 'only an administrator can add questions');
web('admin/content.php', 1, '/admin/content/faq/new', $item);
web('admin/content.php', 1, '/admin/content/faq/new', ['title_ru' => 'Скрытый вопрос', 'status' => 'draft'] + $item);
$qid = (int)(content_items('faq')[0]['id'] ?? 0);
ok($qid > 0 && count(content_items('faq', true)) === 2 && count(content_items('howto', true)) === 3, 'questions are kept apart from guides');
[$s, $html] = web('faq.php', 0, '/faq');
ok($s === 200 && str_contains($html, 'Что такое basebase') && str_contains($html, 'Есть ли доставка?') && str_contains($html, '<strong>Да</strong>') && !str_contains($html, 'onerror') && !str_contains($html, 'Скрытый'), 'visitors see the standard questions and the published own ones');
[, $html] = web('howto.php', 0, '/howto');
ok(!str_contains($html, 'Есть ли доставка?'), 'questions are not on the How to page');
web('admin/content.php', 1, "/admin/content/faq/$qid", ['title_ru' => 'Как доставляете?'] + $item);
ok(content_item('faq', $qid)['title_ru'] === 'Как доставляете?', 'admin edits a question');
web('admin/content.php', 1, '/admin/content', ['_t' => 'tok', 'do' => 'delete', 'id' => (string)$qid]);
ok(content_item('faq', $qid) !== null, 'the guide delete button cannot remove a question');
web('admin/content.php', 1, '/admin/content/faq', ['_t' => 'tok', 'do' => 'delete', 'id' => (string)$qid]);
ok(content_item('faq', $qid) === null, 'admin deletes a question');

/* ---------- legal pages ---------- */
foreach (CONTENT_LEGAL as $slug) {
    [$s, $html] = web("$slug.php", 0, "/$slug");
    ok($s === 200 && str_contains($html, '<h2>') && str_contains($html, 'href="/' . $slug . '">') && !str_contains($html, '/admin/content'), "$slug has a standard text and a footer link");
    foreach (array_keys(LANGS) as $l) ok(content_sanitize(content_body($slug, $l)) !== '' && content_page($slug) === null, "$slug $l default");
}
foreach ([0, 2, 6] as $uid) web('admin/content.php', $uid, '/admin/content/privacy', ['_t' => 'tok', 'body_ru' => 'Взлом']);
ok(content_page('privacy') === null, 'only an administrator can edit legal pages');
[, $html] = web('admin/content.php', 1, '/admin/content/cookies');
ok(str_contains($html, 'bb_lang'), 'the editor starts from the standard text');
web('admin/content.php', 1, '/admin/content/privacy', ['_t' => 'tok', 'rich' => '1', 'title_ru' => 'Конфиденциальность', 'body_ru' => '<p>Свой текст<script>a()</script></p>', 'title_en' => '', 'body_en' => '']);
[, $html] = web('privacy.php', 0, '/privacy');
ok(str_contains($html, '<h1>Конфиденциальность</h1>') && str_contains($html, '<p>Свой текст</p>') && !str_contains($html, 'a()'), 'visitor sees the edited name and text');
ok(str_contains(content_body('privacy', 'en'), 'We do not sell personal data.'), 'the empty language keeps the standard text');
web('admin/content.php', 1, '/admin/content/privacy', ['_t' => 'tok', 'rich' => '1', 'title_ru' => '', 'body_ru' => '<p><br></p>', 'title_en' => '', 'body_en' => '']);
ok(str_contains(content_body('privacy', 'ru'), 'Мы не продаём персональные данные.'), 'emptying the text brings the standard one back');

/* ---------- delete ---------- */
web('admin/content.php', 1, '/admin/content', ['_t' => 'tok', 'do' => 'delete', 'id' => (string)content_page('about')['id']]);
ok(content_page('about') !== null, 'the guide delete button cannot remove About us');
web('admin/content.php', 1, '/admin/content', ['_t' => 'tok', 'do' => 'delete', 'id' => (string)$id]);
ok(content_item('howto', $id) === null && count(content_items('howto', true)) === 2, 'admin deletes a guide');
ok(isset(cabinet_menu_items(['role' => 'admin', 'sub' => false, 'perms' => []])['content']) && !isset(cabinet_menu_items(['role' => 'vendor', 'sub' => false, 'perms' => []])['content']), 'Site pages is in the admin menu only');

echo $fail ? "$fail of $n checks failed\n" : "$n checks. All good\n";
exit($fail ? 1 : 0);
