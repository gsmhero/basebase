<?php
declare(strict_types=1);

/* ---------- blog text with Basebase codes ----------
 * Post text is plain text. Two kinds of codes pasted into it come alive: the shop-block embed code (iframe, with or without
 * its script) and links to Basebase pages. Everything else is escaped, and the markup is rebuilt here, never copied. */

function post_body_re(): string {
    $h = 'https://(?:www\.)?basebase\.ru';
    return '~<iframe\s+src="(' . $h . '/embed/(?:product|set|shop|group)/\d{1,10}(?:\?[A-Za-z0-9=&%._-]{0,200})?|' . $h . '/embed/products\?ids=[0-9,]{1,60}(?:&[A-Za-z0-9=&%._-]{0,100})?)"[^>]*>\s*</iframe>(?:\s*<script\s+async\s+src="' . $h . '/assets/embed\.js">\s*</script>)?'
        . '|<a\s+href="(' . $h . '/(?:product|shop|set|blog|products)(?:/[A-Za-z0-9._%-]{1,120})?(?:\?[A-Za-z0-9=&%._-]{0,200})?)"[^>]*>([^<]{1,200})</a>~i';
}

/** The text of a post as HTML. Product codes that follow each other (only blanks between) become one widget of cards. */
function post_body_html(string $body): string {
    $esc = fn(string $t): string => nl2br(htmlspecialchars($t, ENT_QUOTES, 'UTF-8'));
    $frames = false; $out = ''; $run = null; $pos = 0;
    $frame = function (string $u) use (&$frames): string {
        $frames = true;
        return '<iframe src="' . htmlspecialchars(html_entity_decode($u), ENT_QUOTES, 'UTF-8') . '" width="100%" height="260" style="border:0;max-width:720px;display:block;margin:14px 0" loading="lazy" title="basebase.ru"></iframe>';
    };
    $flush = function () use (&$out, &$run, $frame): void {
        if ($run) $out .= $frame(count($run['ids']) > 1 ? $run['host'] . '/embed/products?ids=' . implode(',', $run['ids']) . ($run['q'] !== '' ? '&' . $run['q'] : '') : $run['url']);
        $run = null;
    };
    preg_match_all(post_body_re(), $body, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    foreach ($all as $m) {
        $text = substr($body, $pos, $m[0][1] - $pos); $pos = $m[0][1] + strlen($m[0][0]);
        $isFrame = ($m[1][1] ?? -1) >= 0;
        $prod = $isFrame && preg_match('~^(https://(?:www\.)?basebase\.ru)/embed/product/(\d{1,10})(?:\?(.*))?$~i', $m[1][0], $pm) ? $pm : null;
        if ($run && $prod && trim($text) === '' && $run['host'] === strtolower($pm[1]) && count($run['ids']) < 12) {
            if (!in_array((int)$pm[2], $run['ids'], true)) $run['ids'][] = (int)$pm[2];
            continue;
        }
        $flush();
        if ($text !== '') $out .= $esc($text);
        if ($prod) $run = ['host' => strtolower($pm[1]), 'ids' => [(int)$pm[2]], 'q' => $pm[3] ?? '', 'url' => $m[1][0]];
        elseif ($isFrame) $out .= $frame($m[1][0]);
        else $out .= '<a href="' . htmlspecialchars(html_entity_decode($m[2][0]), ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($m[3][0], ENT_QUOTES, 'UTF-8') . '</a>';
    }
    $flush();
    $tail = substr($body, $pos);
    if ($tail !== '') $out .= $esc($tail);
    return $out . ($frames ? '<script async src="/assets/embed.js"></script>' : '');
}

/** The text of a post for a short preview: codes shrink to their words (links) or vanish (shop blocks). */
function post_excerpt(string $body, int $len): string {
    $s = preg_replace(post_body_re(), '$3', $body);
    $s = trim((string)preg_replace('/\s+/', ' ', $s));
    return mb_strimwidth($s, 0, $len, '…');
}
