<?php
declare(strict_types=1);

/*
 * Texts written by the administrator (table content_pages): How-to guides and the About us page.
 * Each text has a Russian and an English version; a visitor gets their language, or the other one when it is empty.
 * They are plain text: shown escaped, with line breaks kept. Edited in src/pages/admin/content.php.
 */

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

/** How-to guides in the order set by the administrator. Visitors get the published ones only. */
function content_howtos(bool $withDrafts = false): array {
    return rows('SELECT * FROM content_pages WHERE slug IS NULL' . ($withDrafts ? '' : " AND status = 'published'") . ' ORDER BY position, id');
}
function content_howto(int $id): ?array { return row('SELECT * FROM content_pages WHERE id = ? AND slug IS NULL', [$id]); }
function content_about(): ?array { return row("SELECT * FROM content_pages WHERE slug = 'about'"); }

/** The four text fields from a submitted form. */
function content_input(array $in): array {
    $out = [];
    foreach (array_keys(LANGS) as $l) {
        $out["title_$l"] = mb_substr(trim((string)($in["title_$l"] ?? '')), 0, 255);
        $out["body_$l"] = trim(str_replace("\r\n", "\n", (string)($in["body_$l"] ?? '')));
    }
    return $out;
}

/** Adds ($id = 0) or updates a guide. Returns [id, null] or [0, message]. */
function content_save_howto(int $id, array $in): array {
    $v = content_input($in);
    if ($id && !content_howto($id)) return [0, t('Guide not found.')];
    if (content_text($v, 'title') === '' || content_text($v, 'body') === '') return [0, t('Fill in a title and a text in at least one language.')];
    $p = [$v['title_ru'], $v['title_en'], $v['body_ru'], $v['body_en'], max(0, min(9999, (int)($in['position'] ?? 0))), ($in['status'] ?? '') === 'draft' ? 'draft' : 'published'];
    if ($id) q('UPDATE content_pages SET title_ru = ?, title_en = ?, body_ru = ?, body_en = ?, position = ?, status = ? WHERE id = ? AND slug IS NULL', [...$p, $id]);
    else { q('INSERT INTO content_pages (title_ru, title_en, body_ru, body_en, position, status) VALUES (?,?,?,?,?,?)', $p); $id = (int)db()->lastInsertId(); }
    return [$id, null];
}
function content_delete_howto(int $id): void { q('DELETE FROM content_pages WHERE id = ? AND slug IS NULL', [$id]); }

/** Saves the About us page. Empty fields are allowed: an empty page shows the built-in short description. */
function content_save_about(array $in): void {
    $v = content_input($in);
    $p = [$v['title_ru'], $v['title_en'], $v['body_ru'], $v['body_en']];
    if (content_about()) q("UPDATE content_pages SET title_ru = ?, title_en = ?, body_ru = ?, body_en = ? WHERE slug = 'about'", $p);
    else q("INSERT INTO content_pages (slug, title_ru, title_en, body_ru, body_en) VALUES ('about',?,?,?,?)", $p);
}
