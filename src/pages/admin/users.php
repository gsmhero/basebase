<?php
$u = require_role('admin');
if (is_post()) {
    csrf_check();
    $do = $_POST['do'] ?? ''; $id = (int)($_POST['id'] ?? 0);
    if ($do === 'role' && $id !== (int)$u['id'] && in_array($_POST['role'] ?? '', ['customer', 'vendor', 'supplier', 'agent', 'admin'], true)) {
        q('UPDATE users SET role = ? WHERE id = ?', [$_POST['role'], $id]);
        if ($_POST['role'] !== 'customer' && !val('SELECT 1 FROM vendors WHERE user_id = ?', [$id])) make_vendor($id, (string)val('SELECT COALESCE(NULLIF(name,\'\'), email) FROM users WHERE id = ?', [$id]));
        flash(t('Role updated.'));
    } elseif ($do === 'commission') {
        $c = max(0, min(100, round((float)str_replace(',', '.', (string)($_POST['pct'] ?? 10)), 2)));
        q('INSERT INTO settings (k, v) VALUES ("platform_commission", ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [(string)$c]);
        flash(t('Platform commission set to {pct}%.', ['pct' => $c]));
    } elseif ($do === 'hub') {   // the Sysfera hub: wallets of sellers linked to Sysfera (docs section 7)
        $url = rtrim(trim((string)($_POST['hub_url'] ?? '')), '/');
        if ($url !== '' && !preg_match('~^https://[A-Za-z0-9.-]+(:\d+)?$~', $url)) { flash(t('The hub address must look like https://core.sysfera.ru.'), 'bad'); back('/admin/users'); }
        q('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', ['hub_url', $url]);
        if (!empty($_POST['hub_clear'])) q('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', ['hub_secret', '']);
        elseif (trim((string)($_POST['hub_secret'] ?? '')) !== '') q('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', ['hub_secret', trim((string)$_POST['hub_secret'])]);
        flash(t('Saved.'));
    } elseif ($do === 'hub-retry') {
        q("UPDATE hub_credits SET status = 'pending', attempts = 0, next_try = 0 WHERE status = 'failed'"); hub_flush(20); flash(t('Failed legs were sent again.'));
    } elseif ($do === 'test-mode') {   // TEMPORARY, see src/finance.php
        $on = ($_POST['on'] ?? '') === '1';
        q('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [TEST_SETTING, $on ? '1' : '0']);
        flash($on ? t('Testing mode is on: Shipped counts as Delivered.') : t('Testing mode is off.'));
    } elseif ($do === 'vendor-status' && in_array($_POST['status'] ?? '', ['active', 'suspended'], true)) {
        q('UPDATE vendors SET status = ? WHERE user_id = ?', [$_POST['status'], $id]); flash(t('Shop status updated.'));
    } elseif ($do === 'delete' && $id !== (int)$u['id']) {
        [$ok, $msg] = delete_user_account($id); flash($msg, $ok ? 'ok' : 'bad');
    } elseif ($do === 'payout' && in_array($_POST['res'] ?? '', ['done', 'rejected'], true)) {
        q("UPDATE wallet_tx SET status = ? WHERE id = ? AND type = 'withdraw' AND status = 'pending'", [$_POST['res'], $id]); flash($_POST['res'] === 'done' ? t('Withdrawal marked as paid.') : t('Withdrawal rejected.'));
    }
    back('/admin/users');
}
$roles = ['customer', 'vendor', 'supplier', 'agent', 'admin'];
$f = $_GET['role'] ?? 'all';
if (!in_array($f, array_merge($roles, ['staff', 'all']), true)) $f = 'all';
$srch = trim((string)($_GET['q'] ?? ''));
$sortMap = ['id' => 'u.id', 'name' => 'u.name', 'role' => "FIELD(u.role, 'admin', 'agent', 'supplier', 'vendor', 'customer')", 'shop' => 'v.shop_name', 'products' => 'pc', 'seen' => 'u.last_seen'];
$sort = isset($sortMap[$_GET['sort'] ?? '']) ? $_GET['sort'] : 'id';
$dir = ($_GET['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
$w = []; $a = [];
if ($f === 'staff') $w[] = 'u.owner_id IS NOT NULL';
elseif ($f !== 'all') { $w[] = 'u.role = ? AND u.owner_id IS NULL'; $a[] = $f; }
if ($srch !== '') { $w[] = '(u.name LIKE ? OR u.email LIKE ? OR v.shop_name LIKE ?)'; array_push($a, "%$srch%", "%$srch%", "%$srch%"); }
$users = rows('SELECT u.*, v.status vstatus, v.shop_name, v.slug, (SELECT COUNT(*) FROM products p WHERE p.vendor_id = v.id) pc FROM users u LEFT JOIN vendors v ON v.user_id = u.id' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . " ORDER BY {$sortMap[$sort]} $dir, u.id DESC LIMIT 200", $a);
$counts = array_column(rows('SELECT IF(owner_id IS NOT NULL, "staff", role) r, COUNT(*) n FROM users GROUP BY r'), 'n', 'r');
$totalUsers = array_sum($counts);
$pay = rows("SELECT w.*, u.email, u.name FROM wallet_tx w JOIN users u ON u.id = w.user_id WHERE w.type = 'withdraw' AND w.status = 'pending' ORDER BY w.id");
$demo = (int)val("SELECT COUNT(*) FROM users WHERE email LIKE '%@demo.basebase'");
layout(t('Users manager'), function () use ($users, $pay, $u, $demo, $roles, $f, $srch, $sort, $dir, $counts, $totalUsers) {
    $link = function (array $o) use ($f, $srch, $sort, $dir) { $q = array_merge(['role' => $f, 'q' => $srch, 'sort' => $sort, 'dir' => strtolower($dir)], $o); $q = array_filter($q, fn($v) => $v !== '' && $v !== 'all'); return '/admin/users' . ($q ? '?' . http_build_query($q) : ''); };
    $th = function (string $label, string $key, string $cls = '') use ($sort, $dir, $link) { $on = $sort === $key; $nd = $on && $dir === 'ASC' ? 'desc' : 'asc'; return '<th class="' . $cls . '"><a href="' . e($link(['sort' => $key, 'dir' => $nd])) . '" style="white-space:nowrap">' . $label . ($on ? ($dir === 'ASC' ? ' ↑' : ' ↓') : '') . '</a></th>'; };
?>
<div class="card-h"><div><h2 style="margin:0"><?= t('Users manager') ?></h2><span class="muted"><?= e(t('{shown} of {total} users', ['shown' => count($users), 'total' => $totalUsers])) ?></span></div>
  <form method="post" action="/admin/seed" data-confirm="<?= e($demo ? t('Remove all demo data?') : t('Create demo suppliers, bloggers and products?')) ?>"><?= csrf_field() ?><input type="hidden" name="do" value="<?= $demo ? 'clear' : 'load' ?>"><button class="btn <?= $demo ? 'danger' : 'gold' ?>"><?= $demo ? t('Remove demo data') : t('Load demo data') ?></button></form></div>
<section class="card"><div class="card-h"><div><h3><?= t('Platform commission') ?></h3><span class="muted sm"><?= t('Share of the margin (Price − Promo price) kept by the platform when a blogger sells a product. Admin wallet:') ?> <b><?= money(wallet_balance(admin_user_id())) ?></b></span></div>
  <form method="post" class="share-box" style="flex:none"><?= csrf_field() ?><input type="hidden" name="do" value="commission"><input name="pct" type="number" min="0" max="100" step="0.5" value="<?= e(platform_pct()) ?>" style="width:90px"><span>%</span><button class="btn dark sm"><?= t('Save') ?></button></form></div></section>
<?php $test = shipped_counts_as_delivered(); /* TEMPORARY, see src/finance.php */ ?>
<section class="card"><div class="card-h"><div><h3><?= t('Testing mode: Shipped counts as Delivered') ?> <span class="badge <?= $test ? 'warn' : 'mute' ?>"><?= $test ? t('On') : t('Off') ?></span></h3><span class="muted sm"><?= t('Temporary. While it is on, an item moved to Shipped credits the wallets as if it were Delivered, even if the order is not paid. Items that are already Shipped are not credited. Money credited this way stays in the wallets after you switch it off.') ?></span></div>
  <form method="post" style="flex:none"><?= csrf_field() ?><input type="hidden" name="do" value="test-mode"><input type="hidden" name="on" value="<?= $test ? '0' : '1' ?>"><button class="btn sm <?= $test ? 'danger' : 'dark' ?>"><?= $test ? t('Switch off') : t('Switch on') ?></button></form></div></section>
<?php $hq = row("SELECT SUM(status = 'pending') pend, SUM(status = 'failed') fail, SUM(status = 'sent') sent FROM hub_credits") ?: []; $hfail = rows("SELECT ref, sid, wallet, cents, last_error FROM hub_credits WHERE status = 'failed' ORDER BY id DESC LIMIT 10"); ?>
<section class="card"><div class="card-h"><div><h3><?= t('Sysfera hub wallets') ?> <span class="badge <?= hub_on() ? 'ok' : 'mute' ?>"><?= hub_on() ? t('On') : t('Off') ?></span></h3><span class="muted sm"><?= t('Sellers linked to Sysfera are paid into their Sysfera wallets (VIP Wallet, Invest VIP Wallet, Support user). The key is created on the hub: Wallets → Administration. It is kept in the settings and never shown again.') ?></span></div>
  <form method="post" class="share-box" style="flex:none;flex-wrap:wrap"><?= csrf_field() ?><input type="hidden" name="do" value="hub"><input name="hub_url" value="<?= e(trim(setting('hub_url', ''))) ?>" placeholder="https://core.sysfera.ru" style="width:240px"><input name="hub_secret" type="password" autocomplete="off" placeholder="<?= e(hub_on() ? t('Key is set; type a new one to replace') : t('Hub key')) ?>" style="width:240px"><?php if (hub_on()): ?><label class="muted sm"><input type="checkbox" name="hub_clear" value="1"> <?= t('Remove the key') ?></label><?php endif; ?><button class="btn dark sm"><?= t('Save') ?></button></form></div>
  <p class="muted sm"><?= t('Waiting: {a} · sent: {b} · failed: {c}', ['a' => (int)($hq['pend'] ?? 0), 'b' => (int)($hq['sent'] ?? 0), 'c' => (int)($hq['fail'] ?? 0)]) ?></p>
  <?php if ($hfail): ?><table class="tbl"><tbody><?php foreach ($hfail as $h): ?><tr><td><?= e($h['ref']) ?></td><td><?= e($h['sid']) ?></td><td><?= e($h['wallet']) ?></td><td class="num"><?= money($h['cents'] / 100) ?></td><td class="muted"><?= e((string)$h['last_error']) ?></td></tr><?php endforeach; ?></tbody></table>
  <form method="post" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="do" value="hub-retry"><button class="btn sm"><?= t('Send failed legs again') ?></button></form><?php endif; ?></section>
<?php if ($pay): ?><section class="card"><h3><?= t('Pending withdrawals') ?></h3><table class="tbl"><tbody><?php foreach ($pay as $w): ?><tr><td><b><?= e($w['name'] ?: $w['email']) ?></b><div class="muted sm"><?= e($w['note']) ?> · <?= ago($w['created_at']) ?></div></td><td class="num"><b><?= money(-$w['amount']) ?></b></td><td class="right">
  <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="do" value="payout"><input type="hidden" name="id" value="<?= $w['id'] ?>"><button name="res" value="done" class="btn sm dark"><?= t('Mark paid') ?></button> <button name="res" value="rejected" class="btn sm danger"><?= t('Reject') ?></button></form></td></tr><?php endforeach; ?></tbody></table></section><?php endif; ?>
<div class="tabs"><?php foreach (array_merge(['all' => t('All')], array_combine($roles, array_map('role_label', $roles)), ['staff' => t('Staff')]) as $k => $l): ?><a class="<?= $f === $k ? 'on' : '' ?>" href="<?= e($link(['role' => $k])) ?>"><?= e($l) ?> <span class="muted sm"><?= $k === 'all' ? $totalUsers : (int)($counts[$k] ?? 0) ?></span></a><?php endforeach; ?></div>
<form method="get" class="share-box" style="margin:14px 0"><?php if ($f !== 'all'): ?><input type="hidden" name="role" value="<?= e($f) ?>"><?php endif; ?><input type="hidden" name="sort" value="<?= e($sort) ?>"><input type="hidden" name="dir" value="<?= e(strtolower($dir)) ?>"><input name="q" value="<?= e($srch) ?>" placeholder="<?= e(t('Search name, email or shop')) ?>"><button class="btn dark" style="flex:none"><?= t('Search') ?></button></form>
<section class="card scroll"><table class="tbl"><thead><tr><?= $th(t('Seller №'), 'id', 'num') ?><?= $th(t('User'), 'name') ?><?= $th(t('Role'), 'role') ?><?= $th(t('Shop'), 'shop') ?><?= $th(t('Products'), 'products', 'num') ?><?= $th(t('Last seen'), 'seen') ?><th></th></tr></thead><tbody>
<?php foreach ($users as $x): ?><tr><td class="num"><?= $x['shop_name'] ? '<b>#' . (int)$x['id'] . '</b>' : '<span class="muted">#' . (int)$x['id'] . '</span>' ?></td><td><b><?= e($x['name'] ?: '—') ?></b><?= $x['owner_id'] ? ' <span class="badge info">' . e(t('Staff')) . '</span>' : '' ?><div class="muted sm"><?= e($x['email']) ?></div></td>
  <td><form method="post" class="share-box"><?= csrf_field() ?><input type="hidden" name="do" value="role"><input type="hidden" name="id" value="<?= $x['id'] ?>"><select name="role" onchange="this.form.submit()" <?= (int)$x['id'] === (int)$u['id'] || $x['owner_id'] ? 'disabled' : '' ?> style="padding:6px 8px;font-size:13px"><?php foreach (['customer', 'vendor', 'supplier', 'agent', 'admin'] as $r): ?><option value="<?= $r ?>" <?= $x['role'] === $r ? 'selected' : '' ?>><?= role_label($r) ?></option><?php endforeach; ?></select></form></td>
  <td><?= $x['shop_name'] ? '<a class="link" href="/shop/' . e($x['slug'] ?: $x['id']) . '" target="_blank" rel="noopener">' . e($x['shop_name']) . '</a> ' . badge($x['vstatus']) : '—' ?></td><td class="num"><?= $x['pc'] ?></td><td class="muted"><?= $x['last_seen'] ? ago($x['last_seen']) : '—' ?></td>
  <td class="right"><?php if ($x['shop_name'] && (int)$x['id'] !== (int)$u['id']): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="do" value="vendor-status"><input type="hidden" name="id" value="<?= $x['id'] ?>"><button name="status" value="<?= $x['vstatus'] === 'active' ? 'suspended' : 'active' ?>" class="btn sm"><?= $x['vstatus'] === 'active' ? t('Suspend') : t('Activate') ?></button></form><?php endif; ?>
    <?php if ((int)$x['id'] !== (int)$u['id'] && $x['role'] !== 'admin' && $x['role'] !== 'agent'): ?><form method="post" style="display:inline" data-confirm="Delete <?= e($x['name'] ?: $x['email']) ?>? The account, the shop and all products are removed; the wallet balance moves to your wallet. This cannot be undone."><?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="<?= $x['id'] ?>"><button class="btn sm danger"><?= t('Delete') ?></button></form><?php endif; ?></td></tr><?php endforeach; ?>
<?php if (!$users): ?><tr><td colspan="7" class="center muted" style="padding:30px"><?= t('No users match.') ?></td></tr><?php endif; ?>
</tbody></table></section>
<?php }, ['cabinet' => true]);
