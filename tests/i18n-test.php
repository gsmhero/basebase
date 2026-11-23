<?php
declare(strict_types=1);
/**
 * i18n check. The English text is the key (see src/i18n.php), so "every English key has a Russian key and the reverse" means:
 *   - every string the code passes to t() / th() / tn() / tu() / N_() (and the browser-script list) has an entry in lang/ru.php,
 *   - every entry of lang/ru.php is still used by the code (no stale keys),
 *   - no empty values, {placeholders} identical in the English text and the Russian one, plural entries have three non-empty forms,
 *   - the default language resolves to Russian, an explicit choice wins, plural forms and RUB / date formatting are right.
 * Run:  php tests/i18n-test.php            (dump the keys the code uses:  php tests/i18n-test.php --keys)
 */
define('ROOT', dirname(__DIR__));
require ROOT . '/src/i18n.php';
function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
if (!function_exists('money')) {
    function money($v): string { $v = (float)$v; return number_format($v, fmod($v, 1.0) ? 2 : 0, ',', "\u{00A0}") . "\u{00A0}₽"; }
    function num($v): string { return number_format((float)$v, 0, ',', "\u{00A0}"); }
}

/** Every translatable string used by the code: [key => ['plural' => bool, 'many' => string|null, 'where' => 'file:line']]. */
function i18n_scan(): array {
    $found = [];
    $files = [];
    foreach ([ROOT . '/src', ROOT . '/public'] as $dir) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) if ($f->isFile() && substr($f->getFilename(), -4) === '.php') $files[] = $f->getPathname();
    }
    sort($files);
    foreach ($files as $file) {
        $tok = array_values(array_filter(token_get_all(file_get_contents($file)), fn($t) => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $rel = str_replace('\\', '/', substr($file, strlen(ROOT) + 1));
        $lit = function (int $i) use ($tok): ?string {   // single-quoted string literal at $i
            if (!isset($tok[$i]) || !is_array($tok[$i]) || $tok[$i][0] !== T_CONSTANT_ENCAPSED_STRING) return null;
            $s = $tok[$i][1];
            if ($s[0] !== "'") return null;
            return str_replace(["\\'", '\\\\'], ["'", '\\'], substr($s, 1, -1));
        };
        $n = count($tok);
        for ($i = 0; $i < $n - 2; $i++) {
            if (!is_array($tok[$i]) || $tok[$i][0] !== T_STRING || $tok[$i + 1] !== '(') continue;
            $fn = $tok[$i][1];
            if ($i > 0 && is_array($tok[$i - 1]) && in_array($tok[$i - 1][0], [T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) continue;
            $line = $tok[$i][2];
            $one = null; $many = null;
            if (in_array($fn, ['t', 'th', 'N_'], true)) { $one = $lit($i + 2); }
            elseif ($fn === 'tn') { $one = $lit($i + 2); $many = ($tok[$i + 3] ?? null) === ',' ? $lit($i + 4) : null; }
            elseif ($fn === 'tu') { $one = ($tok[$i + 3] ?? null) === ',' ? null : null; /* uid may be any expression: find the first top-level comma */
                $d = 0; for ($j = $i + 2; $j < $n; $j++) { if ($tok[$j] === '(' || $tok[$j] === '[') $d++; elseif ($tok[$j] === ')' || $tok[$j] === ']') { if ($d === 0) break; $d--; } elseif ($tok[$j] === ',' && $d === 0) { $one = $lit($j + 1); break; } } }
            if ($one === null || $one === '') continue;
            $found[$one] ??= ['plural' => false, 'many' => null, 'where' => "$rel:$line"];
            if ($fn === 'tn') { $found[$one]['plural'] = true; $found[$one]['many'] = $many; }
        }
    }
    foreach (JS_STRINGS as $s) $found[$s] ??= ['plural' => false, 'many' => null, 'where' => 'src/i18n.php:JS_STRINGS'];
    return $found;
}
function i18n_placeholders(string $s): array { preg_match_all('/\{(\w+)\}/', $s, $m); $p = array_unique($m[1]); sort($p); return $p; }

if (in_array('--keys', $argv ?? [], true)) { foreach (i18n_scan() as $k => $i) echo ($i['plural'] ? '[plural] ' : '') . $k . "\n"; exit(0); }

$fail = 0; $n = 0;
function ok($cond, string $what): void { global $fail, $n; $n++; if (!$cond) { $fail++; echo "FAIL: $what\n"; } }

$ru = require ROOT . '/lang/ru.php';
$used = i18n_scan();
ok(count($used) > 300, 'the scanner found the translatable strings (' . count($used) . ')');

/* ---------- parity ---------- */
$missing = array_diff_key($used, $ru);
foreach ($missing as $k => $i) ok(false, 'no Russian translation for: ' . $k . '   (' . $i['where'] . ')');
$stale = array_diff_key($ru, $used);
foreach ($stale as $k => $_) ok(false, 'Russian key is not used by the code (stale or misspelled): ' . $k);
ok(!$missing && !$stale, 'English and Russian key sets are identical (' . count($used) . ' keys)');

/* ---------- values ---------- */
foreach ($ru as $k => $v) {
    $isPlural = $used[$k]['plural'] ?? false;
    if ($isPlural) {
        ok(is_array($v) && count($v) === 3, "plural entry needs 3 forms: $k");
        if (!is_array($v)) continue;
        foreach ($v as $idx => $form) {
            ok(is_string($form) && trim($form) !== '', "empty plural form #$idx: $k");
            $eng = i18n_placeholders($k); $got = i18n_placeholders((string)$form);
            ok($got === $eng, "placeholders differ in plural form #$idx of '$k': English " . json_encode($eng) . ' vs Russian ' . json_encode($got));
        }
        continue;
    }
    ok(is_string($v), "value must be a string (a plural entry used with t()?): $k");
    if (!is_string($v)) continue;
    ok(trim($v) !== '', "empty Russian value: $k");
    $eng = i18n_placeholders($k); $got = i18n_placeholders($v);
    ok($got === $eng, "placeholders differ in '$k': English " . json_encode($eng) . ' vs Russian ' . json_encode($got));
    // markup must survive translation (same tags, so a translator cannot break the page)
    preg_match_all('/<\/?(\w+)/', $k, $a); preg_match_all('/<\/?(\w+)/', $v, $b); sort($a[1]); sort($b[1]);
    ok($a[1] === $b[1], "HTML tags differ in '$k'");
}
// a plural English pair must both be present as plural forms in the code (one = ru key)
foreach ($used as $k => $i) if ($i['plural']) ok(is_array($ru[$k] ?? null), "tn() key must be a 3-form array in ru.php: $k");

/* ---------- default language ---------- */
ok(DEFAULT_LANG === 'ru', 'DEFAULT_LANG is ru');
ok(current_lang() === 'ru', 'a visitor with no cookie and no saved choice gets ru');
$_COOKIE[LANG_COOKIE] = 'en';   // (cli: cookies are not read, so test the resolver through the override instead)
ok(current_lang() === 'ru', 'cli request ignores cookies (still ru)');
ok(with_lang('en', fn() => current_lang()) === 'en', 'an explicit language (switcher / saved choice) wins');
ok(with_lang('xx', fn() => current_lang()) === 'ru', 'an unknown language code falls back to ru');
ok(current_lang() === 'ru', 'with_lang restores the previous language');
ok(lang_valid('ru') && lang_valid('en') && !lang_valid('de') && !lang_valid(null), 'lang_valid');

/* ---------- lookup, fallback, plurals ---------- */
ok(t('Dashboard') === 'Панель' || t('Dashboard') === $ru['Dashboard'], 'ru is used by default');
ok(with_lang('en', fn() => t('Dashboard')) === 'Dashboard', 'English keeps working');
ok(t('A string that has no translation yet') === 'A string that has no translation yet', 'missing key falls back to the English text, never a raw key');
ok(with_lang('en', fn() => tn('{n} product', '{n} products', 1)) === '1 product', 'en plural: 1');
ok(with_lang('en', fn() => tn('{n} product', '{n} products', 2)) === '2 products', 'en plural: 2');
$exp = ['1' => 'товар', '2' => 'товара', '5' => 'товаров', '11' => 'товаров', '21' => 'товар', '22' => 'товара', '25' => 'товаров', '111' => 'товаров', '0' => 'товаров'];
foreach ($exp as $cnt => $word) ok(str_ends_with(tn('{n} product', '{n} products', (int)$cnt), $word), "ru plural of $cnt → $word (got " . tn('{n} product', '{n} products', (int)$cnt) . ')');
ok(tn('{n} product', '{n} products', 1234) === "1\u{00A0}234 товара" || str_starts_with(tn('{n} product', '{n} products', 1234), "1\u{00A0}234"), 'plural numbers use a non-breaking space as thousands separator');
ok(plural_form('ru', 1) === 0 && plural_form('ru', 3) === 1 && plural_form('ru', 12) === 2 && plural_form('ru', 101) === 0, 'plural_form ru');

/* ---------- formatting ---------- */
ok(money(300) === "300\u{00A0}₽", 'money: 300 ₽');
ok(money(1234567.5) === "1\u{00A0}234\u{00A0}567,50\u{00A0}₽", 'money: space thousands, comma decimals');
ok(fdate('2026-11-23 10:05:00') === '23.11.2026', 'date: dd.mm.yyyy');
ok(fdate('2026-11-23 10:05:00', true) === '23 ноября 2026', 'long date in Russian');
ok(with_lang('en', fn() => fdate('2026-11-23 10:05:00', true)) === '23.11.2026', 'long date in English falls back to dd.mm.yyyy');
ok(fdatetime('2026-11-23 10:05:00') === '23.11.2026 10:05', 'datetime');

echo "$n checks" . ($fail ? ", $fail FAILED\n" : ". All good\n");
exit($fail ? 1 : 0);
