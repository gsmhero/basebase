<?php
declare(strict_types=1);

/* Money for sellers linked to Sysfera goes to the Sysfera hub wallets (docs/BASEBASE-SYSFERA-API-v1.md section 7). Legs wait in the hub_credits outbox and are sent signed, idempotent by ref. */

function hub_secret(): string { return trim(setting('hub_secret', '')); }
function hub_url(): string { return rtrim(trim(setting('hub_url', '')) ?: 'https://core.sysfera.ru', '/'); }
function hub_on(): bool { return hub_secret() !== ''; }

/** "12" or "12@site.ru" -> "12@site.ru" (a bare number is a user of $ownHost); null when it is neither. */
function hub_sid(string $in, string $ownHost = ''): ?string {
    $in = strtolower(trim($in));
    if (preg_match('/^\d{1,10}$/', $in) && $ownHost !== '') $in .= '@' . $ownHost;
    $in = preg_replace('/@www\./', '@', $in);
    return preg_match('/^\d{1,10}@[a-z0-9.-]{4,190}$/', $in) ? $in : null;
}

/** The Sysfera user id ("12@site.ru") of a seller (user id), or null for a seller who is not a managed seller of an active Agent. */
function hub_sid_for_user(int $userId): ?string {
    $r = row("SELECT u.ext_id, a.domain FROM users u JOIN agents a ON a.id = u.agent_id WHERE u.id = ? AND u.is_managed = 1 AND a.status = 'active'", [$userId]);
    if (!$r || !preg_match('/^sfu-(\d{1,10})$/', (string)$r['ext_id'], $m)) return null;
    $host = strtolower((string)parse_url((string)$r['domain'], PHP_URL_HOST));
    return $host !== '' ? hub_sid($m[1], $host) : null;
}
/** The host of the Sysfera site a seller belongs to (for a Support user typed as a bare number). */
function hub_host_for_user(int $userId): string {
    return strtolower((string)parse_url((string)val("SELECT a.domain FROM users u JOIN agents a ON a.id = u.agent_id WHERE u.id = ? AND a.status = 'active'", [$userId]), PHP_URL_HOST));
}
/** Can money of this seller's items go to the hub? (the hub is configured and the seller is linked) */
function hub_routable(int $vendorUserId): bool { return hub_on() && hub_sid_for_user($vendorUserId) !== null; }

/** Puts a leg in the outbox; the same ref is queued once. */
function hub_queue(string $ref, string $sid, string $wallet, float $amount, string $note): void {
    $cents = (int)round($amount * 100);
    if ($cents === 0 || !in_array($wallet, ['vip', 'invest'], true)) return;
    q('INSERT IGNORE INTO hub_credits (ref, sid, wallet, cents, note) VALUES (?,?,?,?,?)', [mb_substr($ref, 0, 80), $sid, $wallet, $cents, mb_substr($note, 0, 255)]);
    static $hooked = false;
    if (!$hooked && function_exists('fastcgi_finish_request')) { $hooked = true; register_shutdown_function(function () { @fastcgi_finish_request(); hub_flush(20); }); }
}
/** A return: takes back what was sent. A leg not yet sent is simply cancelled. */
function hub_reverse(string $ref): void {
    $o = row('SELECT * FROM hub_credits WHERE ref = ?', [$ref]); if (!$o) return;
    if ($o['status'] === 'pending' || $o['status'] === 'cancelled') { q("UPDATE hub_credits SET status = 'cancelled' WHERE id = ? AND status = 'pending'", [$o['id']]); return; }
    q('INSERT IGNORE INTO hub_credits (ref, sid, wallet, cents, note) VALUES (?,?,?,?,?)', [$ref . ':rev', $o['sid'], $o['wallet'], -(int)$o['cents'], mb_substr('Return: ' . $o['note'], 0, 255)]);
}

/** One request to the hub with $legs (list of ['ref','sid','wallet','cents','note']). @return array{0:int,1:?array} HTTP status (0 = no answer) and the decoded answer */
function hub_post(array $legs): array {
    $uri = '/api/wallets/credit'; $body = json_encode(['legs' => array_values($legs)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); $ts = time();
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 6, 'ignore_errors' => true, 'follow_location' => 0,
        'header' => "Content-Type: application/json\r\nX-BB-Hub: basebase\r\nX-BB-Timestamp: $ts\r\nX-BB-Signature: " . bb_sign(hub_secret(), $ts, 'POST', $uri, (string)$body) . "\r\n", 'content' => $body]]);
    $res = @file_get_contents(hub_url() . $uri, false, $ctx);
    $code = 0; foreach ($http_response_header ?? [] as $h) if (preg_match('~^HTTP/\S+ (\d{3})~', $h, $m)) $code = (int)$m[1];
    return [$code, $res === false ? null : (json_decode($res, true) ?: null)];
}

/** Sends the legs that are due (with back-off); a leg the hub refuses for good is marked failed. */
function hub_flush(int $limit = 20): void {
    if (!hub_on()) return;
    try {
        $due = rows("SELECT * FROM hub_credits WHERE status = 'pending' AND next_try <= ? ORDER BY id LIMIT " . (int)$limit, [time()]);
        if (!$due) return;
        [$code, $ans] = hub_post(array_map(fn($d) => ['ref' => $d['ref'], 'sid' => $d['sid'], 'wallet' => $d['wallet'], 'cents' => (int)$d['cents'], 'note' => $d['note']], $due));
        $by = []; foreach ((array)($ans['results'] ?? []) as $r) $by[(string)($r['ref'] ?? '')] = (string)($r['status'] ?? '');
        foreach ($due as $d) {
            $st = $code === 200 ? ($by[$d['ref']] ?? 'error') : 'unreachable';
            if ($st === 'ok' || $st === 'duplicate') { q("UPDATE hub_credits SET status = 'sent', attempts = attempts + 1, last_error = NULL WHERE id = ?", [$d['id']]); continue; }
            $n = (int)$d['attempts'] + 1; $final = in_array($st, ['funds', 'bad_wallet', 'bad_amount'], true) || $n >= 8;
            q('UPDATE hub_credits SET attempts = ?, status = ?, next_try = ?, last_error = ? WHERE id = ?', [$n, $final ? 'failed' : 'pending', time() + (int)(60 * (2 ** $n)), mb_substr($st, 0, 60), $d['id']]);
        }
    } catch (Throwable $e) { mail_log('hub_flush: ' . $e->getMessage()); }
}

/* ---------- the product form: Goodwill % and Support % of the Profit ---------- */

/** Reads and checks the profit split of a product form (or API body). Only sellers linked to Sysfera (with the hub configured) have it; for others everything is 0.
 *  @return array{0:float,1:float,2:?string,3:?string,4:?string,5:?string} goodwill %, support %, support user, title, description, error text */
function profit_split_input(array $in, int $userId, ?array $product = null): array {
    if (!hub_routable($userId)) return [0.0, 0.0, null, null, null, null];
    $num = fn($k) => (float)str_replace(',', '.', (string)($in[$k] ?? 0));
    $gw = $num('goodwill_pct'); $sp = $num('support_pct');
    if ($gw < 0 || $gw > 100 || $sp < 0 || $sp > 100) return [0.0, 0.0, null, null, null, t('Goodwill and Support percentages are between 0 and 100.')];
    if (platform_pct() + $gw + $sp > 100.0001) return [0.0, 0.0, null, null, null, t('Platform {p}% + Goodwill + Support must not exceed 100%.', ['p' => rtrim(rtrim(number_format(platform_pct(), 2), '0'), '.')])];
    if ($sp <= 0) return [round($gw, 2), 0.0, null, null, null, null];
    $user = hub_sid((string)($in['support_user'] ?? ''), hub_host_for_user($userId));
    $title = mb_substr(trim((string)($in['support_title'] ?? '')), 0, 190); $desc = mb_substr(trim((string)($in['support_desc'] ?? '')), 0, 1000);
    if ($user === null || $title === '' || $desc === '') return [round($gw, 2), round($sp, 2), null, null, null, t('For Support enter the user ID, a title and a description.')];
    return [round($gw, 2), round($sp, 2), $user, $title, $desc, null];
}

/** The fields on the product form (nothing for a seller who is not linked to Sysfera). */
function profit_split_fields(array $v, int $userId): void {
    if (!hub_routable($userId)) return;
    ?>
      <h4 style="margin:6px 0"><?= t('Profit split') ?></h4>
      <p class="muted sm"><?= t('Profit = Public Price − Selling Price. Platform + Agent + Goodwill + Support share the Profit; you receive the Selling Price and whatever of the Profit is left.') ?></p>
      <?= field(t('Goodwill, %'), 'goodwill_pct', $v['goodwill_pct'], 'number', 'step="0.01" min="0" max="100"') ?>
      <p class="muted sm" style="margin-top:-8px"><?= t('Goodwill: this share of the Profit goes to your Invest VIP Wallet.') ?></p>
      <?= field(t('Target Support, %'), 'support_pct', $v['support_pct'], 'number', 'step="0.01" min="0" max="100"') ?>
      <p class="muted sm" style="margin-top:-8px"><?= t('Target Support: this share of the Profit goes to the VIP Wallet of the user you support.') ?></p>
      <?= field(t('Support user ID'), 'support_user', $v['support_user'] ?? '', 'text', 'maxlength="220" placeholder="12 / 12@site.ru"') ?>
      <?= field(t('Support title'), 'support_title', $v['support_title'] ?? '', 'text', 'maxlength="190"') ?>
      <?= field(t('Support description'), 'support_desc', $v['support_desc'] ?? '', 'text', 'maxlength="1000"') ?>
    <?php
}

/** The Public Profile address in Sysfera of a Support user ("12@site.ru"), or null. */
function support_profile_url(?string $sid): ?string {
    return $sid !== null && preg_match('/^(\d{1,10})@([a-z0-9.-]{4,190})$/', $sid, $m) ? 'https://' . $m[2] . '/p/myblog/u/' . $m[1] : null;
}
