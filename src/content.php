<?php
declare(strict_types=1);

/*
 * Texts written by the administrator (table content_pages): How-to guides, extra FAQ items, the About us page and the
 * names of the How to and About us pages. Rows without a slug are list items (section howto or faq).
 * Each text has a Russian and an English version; a visitor gets their language, or the other one when it is empty.
 * Bodies are formatted text (sizes and styles) cut down to the few tags content_sanitize() writes; older ones are plain
 * text with line breaks. Show a body only through content_html(). Edited in src/pages/admin/content.php.
 */

/** Whether a stored body is formatted HTML (and not plain text). */
function content_is_rich(string $s): bool { return preg_match('~^\s*<(p|h2|h3|ul|ol)>~', $s) === 1; }

/** A stored body as safe HTML. */
function content_html(string $s): string {
    $s = trim($s);
    if ($s === '' || content_is_rich($s)) return content_sanitize($s);
    return implode("\n", array_map(fn($p) => '<p>' . nl2br(e($p), false) . '</p>', preg_split('~\n\s*\n~', str_replace("\r\n", "\n", $s))));
}

/**
 * Rebuilds editor HTML from a short list of tags. Nothing from the input is copied as markup: every tag in the result is
 * written here (the only attribute is a size class) and all text is escaped. Returns '' when there is no visible text.
 */
function content_sanitize(string $html): string {
    static $block = ['p' => 'p', 'div' => 'p', 'blockquote' => 'p', 'h1' => 'h2', 'h2' => 'h2', 'h3' => 'h3', 'h4' => 'h3', 'h5' => 'h3', 'h6' => 'h3'];
    static $inline = ['b' => 'strong', 'strong' => 'strong', 'i' => 'em', 'em' => 'em', 'u' => 'u', 's' => 's', 'strike' => 's', 'del' => 's', 'span' => 'span', 'font' => 'span'];
    static $sizes = ['2' => 's', '3' => 'm', '5' => 'l', '6' => 'xl'];   // <font size> as the browser's editor writes it
    $html = preg_replace('~<!--.*?(-->|$)|<(script|style)\b.*?(</\2\s*>|$)~is', '', $html) ?? '';
    $out = ''; $stack = [];   // open elements: [name, closing tag, source tag of an inline one]
    $at = function (array $names) use (&$stack): int { for ($i = count($stack) - 1; $i >= 0; $i--) if (in_array($stack[$i][0], $names, true)) return $i; return -1; };
    $closeFrom = function (int $i) use (&$stack, &$out): void { while (count($stack) > max(0, $i)) $out .= array_pop($stack)[1]; };
    $open = function (string $name, string $source = '') use (&$stack, &$out): void { $out .= "<$name>"; $stack[] = [$name, "</$name>", $source]; };
    $container = function () use ($at, $open): void {   // text and inline tags need a paragraph, heading or list item around them
        $text = $at(['p', 'h2', 'h3', 'li']); $list = $at(['ul', 'ol']);
        if ($text < 0 && $list < 0) $open('p'); elseif ($text < $list) $open('li');
    };
    foreach (preg_split('~(</?[a-zA-Z!?][^>]*>)~', $html, -1, PREG_SPLIT_DELIM_CAPTURE) as $n => $part) {
        if ($n % 2 === 0) {
            $text = html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($text === '' || (trim($text) === '' && $at(['p', 'h2', 'h3', 'li']) < 0)) continue;
            $container();
            $out .= htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            continue;
        }
        if (!preg_match('~^<(/?)([a-zA-Z][a-zA-Z0-9]*)~', $part, $m)) continue;
        $closing = $m[1] === '/'; $tag = strtolower($m[2]);
        if ($tag === 'br') { $container(); $out .= '<br>'; }
        elseif (isset($block[$tag])) {
            if ($at(['li']) >= 0) continue;   // list items stay one block
            if (!$closing) { $closeFrom(0); $open($block[$tag]); }
            elseif (($i = $at(['p', 'h2', 'h3'])) >= 0) $closeFrom($i);
        } elseif ($tag === 'ul' || $tag === 'ol') {
            if ($closing) { if (($i = $at([$tag])) >= 0) $closeFrom($i); continue; }
            $i = $at(['li']);
            $closeFrom($i >= 0 ? $i + 1 : 0);
            $open($tag);
        } elseif ($tag === 'li') {
            $list = $at(['ul', 'ol']);
            if ($closing) { if (($i = $at(['li'])) > $list) $closeFrom($i); continue; }
            if ($list < 0) { $closeFrom(0); $open('ul'); } else $closeFrom($list + 1);
            $open('li');
        } elseif (isset($inline[$tag])) {
            if ($closing) {   // close the matching source tag, whatever it became
                for ($i = count($stack) - 1; $i >= 0; $i--) if ($stack[$i][2] === $tag) { $closeFrom($i); break; }
                continue;
            }
            $size = null;
            if ($tag === 'span' && preg_match('~\sclass\s*=\s*["\']?fs-(xl|s|m|l)\b~i', $part, $c)) $size = strtolower($c[1]);
            if ($tag === 'font' && preg_match('~\ssize\s*=\s*["\']?(\d)~i', $part, $c)) $size = $sizes[$c[1]] ?? null;
            $container();
            if ($inline[$tag] !== 'span') $open($inline[$tag], $tag);
            elseif ($size !== null) { $out .= '<span class="fs-' . $size . '">'; $stack[] = ['span', '</span>', $tag]; }
            else $stack[] = ['span', '', $tag];   // a span without a size: keep its text only
        }
    }
    $closeFrom(0);
    $out = str_replace('<p></p>', '', $out);   // left behind where the editor wraps a list in a block
    $plain = html_entity_decode(strip_tags($out), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return preg_replace('~[\s\x{00A0}\x{200B}]+~u', '', $plain) === '' ? '' : $out;
}

/** The visible text of a body on one line, for the page description. */
function content_plain(string $s): string {
    $s = html_entity_decode(strip_tags(preg_replace('~<(br|/p|/h2|/h3|/li)>~', ' ', content_html($s))), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace('~\s+~u', ' ', $s));
}

/** The title or body ('title' / 'body') of a row in the visitor's language, falling back to the other language. */
function content_text(?array $row, string $field, ?string $lang = null): string {
    if (!$row) return '';
    $lang ??= current_lang();
    foreach (array_unique([$lang, ...array_keys(LANGS)]) as $l) {
        $s = trim((string)($row[$field . '_' . $l] ?? ''));
        if ($s !== '') return $s;
    }
    return '';
}

/** The items of a section in the order set by the administrator. Visitors get the published ones only. */
function content_items(string $section, bool $withDrafts = false): array {
    return rows('SELECT * FROM content_pages WHERE slug IS NULL AND section = ?' . ($withDrafts ? '' : " AND status = 'published'") . ' ORDER BY position, id', [$section]);
}
function content_item(string $section, int $id): ?array { return row('SELECT * FROM content_pages WHERE id = ? AND slug IS NULL AND section = ?', [$id, $section]); }
/** The row of a page: 'about' (name and text) or 'howto' (name only). */
function content_page(string $slug): ?array { return row('SELECT * FROM content_pages WHERE slug = ?', [$slug]); }

/** Text pages with a standard text in src/content_defaults.php, in footer order. */
const CONTENT_LEGAL = ['disclaimer', 'privacy', 'cookies'];

/** The standard name of a page. */
function content_default_name(string $slug): string {
    return match ($slug) { 'about' => t('About us'), 'disclaimer' => t('Disclaimer'), 'privacy' => t('Privacy policy'), 'cookies' => t('Cookies'), default => t('How to') };
}

/** The text of a legal page in a language: the administrator's, or the standard one in that same language. */
function content_body(string $slug, ?string $lang = null): string {
    static $defaults = null;
    $defaults ??= require __DIR__ . '/content_defaults.php';
    $lang ??= current_lang();
    $own = trim((string)(content_page($slug)['body_' . $lang] ?? ''));
    return $own !== '' ? $own : $defaults[$slug][$lang];
}

/** The name of a page in the visitor's language: the administrator's, or the standard one. */
function content_name(string $slug): string {
    try { $own = trim((string)(content_page($slug)['title_' . current_lang()] ?? '')); }
    catch (Throwable $e) { $own = ''; }   // the footer must not break an error page
    return $own !== '' ? $own : content_default_name($slug);
}

/** The four text fields from a submitted form. */
function content_input(array $in): array {
    $out = [];
    foreach (array_keys(LANGS) as $l) {
        $out["title_$l"] = mb_substr(trim((string)($in["title_$l"] ?? '')), 0, 255);
        $body = trim(str_replace("\r\n", "\n", (string)($in["body_$l"] ?? '')));
        // the editor sends rich=1; without scripts the plain field is saved as typed
        $out["body_$l"] = !empty($in['rich']) || content_is_rich($body) ? content_sanitize($body) : $body;
    }
    return $out;
}

/** Adds ($id = 0) or updates a guide or a FAQ item. Returns [id, null] or [0, message]. */
function content_save_item(string $section, int $id, array $in): array {
    $faq = $section === 'faq';
    $v = content_input($in);
    if ($id && !content_item($section, $id)) return [0, $faq ? t('Question not found.') : t('Guide not found.')];
    if (content_text($v, 'title') === '' || content_text($v, 'body') === '') return [0, $faq ? t('Fill in a question and an answer in at least one language.') : t('Fill in a title and a text in at least one language.')];
    $p = [$v['title_ru'], $v['title_en'], $v['body_ru'], $v['body_en'], max(0, min(9999, (int)($in['position'] ?? 0))), ($in['status'] ?? '') === 'draft' ? 'draft' : 'published'];
    if ($id) q('UPDATE content_pages SET title_ru = ?, title_en = ?, body_ru = ?, body_en = ?, position = ?, status = ? WHERE id = ? AND slug IS NULL', [...$p, $id]);
    else { q('INSERT INTO content_pages (title_ru, title_en, body_ru, body_en, position, status, section) VALUES (?,?,?,?,?,?,?)', [...$p, $section]); $id = (int)db()->lastInsertId(); }
    return [$id, null];
}
function content_delete_item(string $section, int $id): void { q('DELETE FROM content_pages WHERE id = ? AND slug IS NULL AND section = ?', [$id, $section]); }

/** Saves About us or a legal page. Empty fields are allowed: an empty one shows the standard name or text. */
function content_save_page(string $slug, array $in): void {
    $v = content_input($in);
    $p = [$v['title_ru'], $v['title_en'], $v['body_ru'], $v['body_en'], $slug];
    if (content_page($slug)) q('UPDATE content_pages SET title_ru = ?, title_en = ?, body_ru = ?, body_en = ? WHERE slug = ?', $p);
    else q('INSERT INTO content_pages (title_ru, title_en, body_ru, body_en, slug) VALUES (?,?,?,?,?)', $p);
}

/** Saves the name of the How to page; empty means the standard name. */
function content_save_howto_name(array $in): void {
    $v = content_input($in);
    $p = [mb_substr($v['title_ru'], 0, 60), mb_substr($v['title_en'], 0, 60)];
    if (content_page('howto')) q("UPDATE content_pages SET title_ru = ?, title_en = ?, body_ru = '', body_en = '' WHERE slug = 'howto'", $p);
    else q("INSERT INTO content_pages (slug, title_ru, title_en, body_ru, body_en) VALUES ('howto',?,?,'','')", $p);
}
