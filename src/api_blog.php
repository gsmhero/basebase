<?php
declare(strict_types=1);
/*
 * Partner API v1: the shop's blog and product sets (docs/BASEBASE-SYSFERA-API-v1.md, section 4.3).
 * Called by src/api.php after the seller is checked. Every function returns [HTTP status, answer].
 */

const API_POSTS_MAX = 500;

function api_blog_error(string $code, string $msg, int $http): array { return [$http, ['error' => $code, 'message' => $msg]]; }

/** @param callable $fetch downloads a picture by its https address and returns the stored path, or null */
function api_blog(int $vid, string $method, string $res, string $id, array $in, callable $fetch): array {
    if ($res === 'sets' && $id === '') return $method === 'GET' ? api_blog_sets($vid) : api_blog_error('method_not_allowed', 'Use GET.', 405);
    if ($res !== 'posts') return api_blog_error('not_found', 'Unknown endpoint.', 404);
    if ($id === '') {
        if ($method === 'GET') return api_blog_list($vid);
        if ($method !== 'POST') return api_blog_error('method_not_allowed', 'Use GET or POST.', 405);
        $ext = api_blog_ext($in);
        if ($ext === null) return api_blog_error('validation', 'external_id is required: letters, digits and . _ : - (max 80).', 422);
        return api_blog_save($vid, row('SELECT * FROM posts WHERE vendor_id = ? AND external_id = ?', [$vid, $ext]), $in, $fetch);
    }
    if (!ctype_digit($id)) return api_blog_error('not_found', 'Unknown endpoint.', 404);
    if ($method !== 'PUT' && $method !== 'DELETE') return api_blog_error('method_not_allowed', 'Use PUT or DELETE.', 405);
    $post = row('SELECT * FROM posts WHERE id = ? AND vendor_id = ?', [(int)$id, $vid]);
    if (!$post) return api_blog_error('not_found', 'Post not found.', 404);
    if ($method === 'PUT') return api_blog_save($vid, $post, $in, $fetch);
    q('DELETE FROM post_items WHERE post_id = ?', [$post['id']]);
    q('DELETE FROM posts WHERE id = ?', [$post['id']]);
    return [200, new stdClass()];
}

function api_blog_ext(array $in): ?string {
    $x = $in['external_id'] ?? null;
    return is_string($x) && preg_match('/^[A-Za-z0-9._:-]{1,80}$/D', $x) ? $x : null;
}

function api_blog_time(array $p): string { return date('c', strtotime((string)($p['updated_at'] ?: $p['created_at']))); }

function api_blog_answer(array $p): array { return ['post_id' => (int)$p['id'], 'url' => site_url() . '/blog/' . $p['id'], 'updated_at' => api_blog_time($p)]; }

/** Creates ($post = null) or replaces a post. Fields that are not sent keep their value. */
function api_blog_save(int $vid, ?array $post, array $in, callable $fetch): array {
    $str = fn(string $k): string => is_scalar($in[$k] ?? null) ? trim((string)$in[$k]) : '';
    $title = mb_substr($str('title'), 0, 255);
    if ($title === '') return api_blog_error('validation', 'title is required.', 422);
    $body = array_key_exists('body', $in) ? mb_substr($str('body'), 0, 20000) : (string)($post['body'] ?? '');
    $status = array_key_exists('status', $in) ? ($in['status'] === 'draft' ? 'draft' : 'published') : ($post['status'] ?? 'published');

    // the cover is downloaded only when its address changed; a failed download keeps the old picture and is tried again next time
    $cover = $post['cover'] ?? null; $hash = $post['ext_cover_hash'] ?? null; $url = $str('cover_url');
    if ($url !== '') {
        if (md5($url) !== $hash && ($got = $fetch($url))) { $cover = $got; $hash = md5($url); }
    } elseif (!empty($in['remove_cover'])) { $cover = null; $hash = null; }

    if ($post) {
        $pid = (int)$post['id'];
        q('UPDATE posts SET title = ?, body = ?, cover = ?, status = ?, ext_cover_hash = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?', [$title, $body, $cover, $status, $hash, $pid]);
        // a post written on Basebase learns the partner's number, unless another post already has it
        $ext = api_blog_ext($in);
        if ($ext !== null && (string)$post['external_id'] === '' && !val('SELECT 1 FROM posts WHERE vendor_id = ? AND external_id = ?', [$vid, $ext])) q('UPDATE posts SET external_id = ? WHERE id = ?', [$ext, $pid]);
    } else {
        q('INSERT INTO posts (vendor_id, title, body, cover, status, external_id, ext_cover_hash, updated_at) VALUES (?,?,?,?,?,?,?, CURRENT_TIMESTAMP)', [$vid, $title, $body, $cover, $status, api_blog_ext($in), $hash]);
        $pid = (int)db()->lastInsertId();
    }
    if (is_array($in['products'] ?? null)) api_blog_attach($vid, $pid, $in['products']);
    return [$post ? 200 : 201, api_blog_answer(row('SELECT * FROM posts WHERE id = ?', [$pid]))];
}

/** Replaces the attached products (own or collected, active); attached sets and groups stay, after the products. */
function api_blog_attach(int $vid, int $pid, array $wanted): void {
    $ids = array_slice(array_values(array_unique(array_filter(array_map(fn($x) => is_scalar($x) ? (int)$x : 0, $wanted), fn($x) => $x > 0))), 0, 200);
    $ok = [];
    if ($ids) $ok = array_map('intval', array_column(rows("SELECT id FROM products WHERE status = 'active' AND (vendor_id = ? OR id IN (SELECT product_id FROM collection_items WHERE vendor_id = ?)) AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', [$vid, $vid, ...$ids]), 'id'));
    $rest = rows("SELECT id FROM post_items WHERE post_id = ? AND kind <> 'product' ORDER BY pos, id", [$pid]);
    q("DELETE FROM post_items WHERE post_id = ? AND kind = 'product'", [$pid]);
    $pos = 0;
    foreach ($ids as $x) if (in_array($x, $ok, true)) q("INSERT INTO post_items (post_id, kind, ref, pos) VALUES (?, 'product', ?, ?)", [$pid, $x, $pos++]);
    foreach ($rest as $r) q('UPDATE post_items SET pos = ? WHERE id = ?', [$pos++, $r['id']]);
}

function api_blog_list(int $vid): array {
    $posts = rows('SELECT * FROM posts WHERE vendor_id = ? ORDER BY id DESC LIMIT ' . (API_POSTS_MAX + 1), [$vid]);
    $complete = count($posts) <= API_POSTS_MAX;   // a cut list must say so: the partner removes posts missing from a complete one
    $posts = array_slice($posts, 0, API_POSTS_MAX);
    $products = [];
    foreach (rows("SELECT i.post_id, i.ref FROM post_items i JOIN posts po ON po.id = i.post_id WHERE po.vendor_id = ? AND i.kind = 'product' ORDER BY i.pos, i.id", [$vid]) as $i) $products[$i['post_id']][] = ['product_id' => (int)$i['ref']];
    return [200, ['posts' => array_map(function (array $p) use ($products): array {
        $c = (string)($p['cover'] ?? '');
        return ['post_id' => (int)$p['id'], 'external_id' => $p['external_id'], 'title' => (string)$p['title'], 'body' => (string)$p['body'], 'status' => $p['status'], 'products' => $products[$p['id']] ?? [],
            'cover_url' => $c === '' ? null : ($c[0] === '/' ? site_url() . $c : $c), 'url' => site_url() . '/blog/' . $p['id'], 'created_at' => date('c', strtotime((string)$p['created_at'])), 'updated_at' => api_blog_time($p)];
    }, $posts), 'complete' => $complete]];
}

function api_blog_sets(int $vid): array {
    $sets = rows('SELECT s.id, s.title, (SELECT COUNT(*) FROM set_items WHERE set_id = s.id) n, ' . SET_SUM_SQL . ' AS sum FROM product_sets s WHERE s.vendor_id = ? ORDER BY s.id DESC', [$vid]);
    return [200, ['sets' => array_map(fn(array $s): array => ['set_id' => (int)$s['id'], 'title' => (string)$s['title'], 'items' => (int)$s['n'], 'sum' => (float)$s['sum'], 'url' => site_url() . '/set/' . $s['id']], $sets)]];
}
