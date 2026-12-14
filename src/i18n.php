<?php
declare(strict_types=1);

/*
 * Lightweight i18n. The English text IS the key (gettext style): code says t('Add to cart') and lang/ru.php maps the same
 * English string to Russian. A string without a translation is shown as written (English), never as a raw key.
 *
 *   t('Hello, {name}', ['name' => $n])        plain text; params are inserted as they are (escape them yourself with e())
 *   th('Hello, <b>{name}</b>', ['name' => $n]) HTML text; params are HTML-escaped, the string itself is trusted markup
 *   tn('{n} product', '{n} products', $n)      plurals: ru.php holds the three Russian forms (1 товар / 2 товара / 5 товаров)
 *   N_('Pending')                              marks a string for translation where it sits in a constant / array; translate later with t()
 *   tu($userId, 'Key', [...])                  text in the language of a given user (notifications, wallet notes, emails)
 *
 * Which language is used (current_lang()): the language set with ?lang=xx (stored in a cookie and, for signed-in users, in users.lang)
 * > the signed-in user's saved choice (users.lang) > the cookie > DEFAULT_LANG ('ru').
 */
const LANGS = ['ru' => 'Русский', 'en' => 'English'];
const DEFAULT_LANG = 'ru';
const LANG_COOKIE = 'bb_lang';

function lang_valid($l): bool { return is_string($l) && isset(LANGS[$l]); }

/** The language of the current request. Tests and emails can force one with set_lang(). */
function current_lang(): string {
    if (isset($GLOBALS['BB_LANG_FORCE'])) return $GLOBALS['BB_LANG_FORCE'];
    static $l = null;
    if ($l !== null) return $l;
    $pick = null;
    if (PHP_SAPI !== 'cli') {
        try { $u = function_exists('me') ? me() : null; if ($u && lang_valid($u['lang'] ?? null)) $pick = $u['lang']; } catch (Throwable $e) {}
        if ($pick === null && lang_valid($_COOKIE[LANG_COOKIE] ?? null)) $pick = $_COOKIE[LANG_COOKIE];
    }
    return $l = $pick ?? DEFAULT_LANG;
}
/** Forces a language (null = back to automatic). Returns the previous override. */
function set_lang(?string $l): ?string {
    $old = $GLOBALS['BB_LANG_FORCE'] ?? null;
    if ($l === null) unset($GLOBALS['BB_LANG_FORCE']); else $GLOBALS['BB_LANG_FORCE'] = lang_valid($l) ? $l : DEFAULT_LANG;
    return $old;
}
function with_lang(?string $l, callable $fn) {
    $old = set_lang(lang_valid($l) ? $l : DEFAULT_LANG);
    try { return $fn(); } finally { set_lang($old); }
}

/** Handles ?lang=xx on any URL: remembers the choice (cookie + the user's profile) and redirects to the same page without the parameter. */
function lang_switch_boot(): void {
    $want = $_GET['lang'] ?? null;
    if (!lang_valid($want)) return;
    setcookie(LANG_COOKIE, $want, ['expires' => time() + 365 * 86400, 'path' => '/', 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
    $_COOKIE[LANG_COOKIE] = $want;
    save_user_lang($want);
    $qs = $_GET; unset($qs['lang']);
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    redirect($path . ($qs ? '?' . http_build_query($qs) : ''));
}
/** Saves the choice on the signed-in account (staff accounts keep their own). */
function save_user_lang(string $l): void {
    try {
        $uid = (int)(function_exists('me') && ($u = me()) ? ($u['sub_id'] ?? $u['id']) : 0);
        if ($uid && lang_valid($l)) q('UPDATE users SET lang = ? WHERE id = ?', [$l, $uid]);
    } catch (Throwable $e) {}
}
/** Language of a user (their saved choice, else the default). */
function lang_of_user(int $uid): string {
    static $c = [];
    if (!isset($c[$uid])) { try { $v = $uid ? val('SELECT lang FROM users WHERE id = ?', [$uid]) : null; } catch (Throwable $e) { $v = null; } $c[$uid] = lang_valid($v) ? $v : DEFAULT_LANG; }
    return $c[$uid];
}

function lang_dict(string $l): array {
    static $d = [];
    return $d[$l] ??= (is_file($f = ROOT . '/lang/' . $l . '.php') ? (require $f) : []);
}
function i18n_fill(string $s, array $p, bool $escape = false): string {
    if (!$p) return $s;
    $map = [];
    foreach ($p as $k => $v) $map['{' . $k . '}'] = $escape ? e($v) : (string)$v;
    return strtr($s, $map);
}
function t(string $key, array $p = []): string {
    $l = current_lang();
    $s = $l === 'en' ? $key : (lang_dict($l)[$key] ?? $key);
    if (!is_string($s) || $s === '') $s = $key;
    return i18n_fill($s, $p);
}
/** Like t() for strings that contain trusted HTML: the parameters are escaped. */
function th(string $key, array $p = []): string {
    $l = current_lang();
    $s = $l === 'en' ? $key : (lang_dict($l)[$key] ?? $key);
    if (!is_string($s) || $s === '') $s = $key;
    return i18n_fill($s, $p, true);
}
/** Marks a string for translation without translating it (constants, arrays). Pass the result to t() when showing it. */
function N_(string $s): string { return $s; }

/** Index of the plural form: Russian 1 / 2-4 / 5+ (0 = one, 1 = few, 2 = many); English 1 / other. */
function plural_form(string $l, int $n): int {
    if ($l === 'ru') {
        $n = abs($n); $m10 = $n % 10; $m100 = $n % 100;
        if ($m10 === 1 && $m100 !== 11) return 0;
        if ($m10 >= 2 && $m10 <= 4 && ($m100 < 12 || $m100 > 14)) return 1;
        return 2;
    }
    return abs($n) === 1 ? 0 : 1;
}
/** tn('{n} product', '{n} products', $n): {n} is filled with the formatted number; more params are allowed. */
function tn(string $one, string $many, int $n, array $p = []): string {
    $l = current_lang();
    $forms = $l === 'en' ? null : (lang_dict($l)[$one] ?? null);
    if (is_array($forms) && count($forms) === 3 && ($forms[0] !== '' && $forms[1] !== '' && $forms[2] !== '')) $s = $forms[plural_form($l, $n)];
    else $s = $n === 1 ? $one : $many;
    return i18n_fill($s, ['n' => num($n)] + $p);
}
/** Text in the language of a user (notifications and wallet notes are stored in the language of whoever reads them). */
function tu(int $uid, string $key, array $p = []): string {
    return with_lang(lang_of_user($uid), fn() => t($key, $p));
}

/* ---------- formatting ---------- */
const RU_MONTHS = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
/** Date for display: 23.11.2026 (Russian: 23 ноября 2026 with $long). $ts is a timestamp or a date string. */
function fdate($ts, bool $long = false): string {
    $t = is_int($ts) ? $ts : (int)strtotime((string)$ts);
    if ($long && current_lang() === 'ru') return date('j', $t) . ' ' . RU_MONTHS[(int)date('n', $t) - 1] . ' ' . date('Y', $t);
    return date('d.m.Y', $t);
}
function fdatetime($ts): string {
    $t = is_int($ts) ? $ts : (int)strtotime((string)$ts);
    return date('d.m.Y H:i', $t);
}
/** Relative time ("5 мин. назад" / "5 min ago"), falling back to the date after a day. */
function ago(string $ts): string {
    $d = time() - (int)strtotime($ts);
    if ($d < 60) return t('just now');
    if ($d < 3600) return t('{n} min ago', ['n' => intdiv($d, 60)]);
    if ($d < 86400) return t('{n} h ago', ['n' => intdiv($d, 3600)]);
    return fdate($ts);
}

/** Strings the browser scripts need (exported to window.BB_I18N by the layout). */
const JS_STRINGS = [
    'Copied ✓', 'Something went wrong. Please try again.', 'Enlarge image', 'Close', 'Previous image', 'Next image', 'Without a promo price the whole price goes to you.',
    'Direct sale: you receive {you} · platform {fee}. Via a blogger: you receive {promo} · blogger {blogger} · platform {fee}.',
];
function js_i18n(): string {
    $o = [];
    foreach (JS_STRINGS as $k) $o[$k] = t($k);
    return '<script>window.BB_I18N=' . json_encode(['lang' => current_lang(), 's' => $o], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>';
}

/** Language switcher links for the header / footer. */
function lang_switcher(string $cls = 'langsw'): string {
    $cur = current_lang();
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $qs = $_GET; unset($qs['lang']);
    $o = '<span class="' . $cls . '">';
    foreach (LANGS as $code => $name) {
        $href = $path . '?' . http_build_query($qs + ['lang' => $code]);
        $o .= '<a href="' . e($href) . '" hreflang="' . $code . '" lang="' . $code . '" title="' . e($name) . '"' . ($code === $cur ? ' class="on" aria-current="true"' : '') . '>' . strtoupper($code) . '</a>';
    }
    return $o . '</span>';
}
