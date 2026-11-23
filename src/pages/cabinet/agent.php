<?php
$u = owner_only(require_role('agent'));
$uid = (int)$u['id'];
q('INSERT IGNORE INTO agents (user_id) VALUES (?)', [$uid]);
$ag = row('SELECT * FROM agents WHERE user_id = ?', [$uid]);

if (is_post() && in_array($_POST['do'] ?? '', ['user-status', 'user-release'], true)) {   // the agent manages the users of its site (never their orders or products)
    csrf_check();
    $tid = (int)($_POST['id'] ?? 0);
    $mine = $ag['status'] === 'active' ? row('SELECT u.id, u.name, u.email FROM users u WHERE u.id = ? AND u.agent_id = ?', [$tid, $ag['id']]) : null;
    if (!$mine) flash(t('This user does not belong to your site.'), 'bad');
    elseif ($_POST['do'] === 'user-status' && in_array($_POST['status'] ?? '', ['active', 'suspended'], true)) {
        q('UPDATE vendors SET status = ? WHERE user_id = ?', [$_POST['status'], $tid]);
        $who = $mine['name'] ?: $mine['email'];
        flash($_POST['status'] === 'suspended' ? t('Shop suspended: {name}', ['name' => $who]) : t('Shop activated: {name}', ['name' => $who]));
    } else {
        q('UPDATE users SET agent_id = NULL, ext_id = NULL WHERE id = ?', [$tid]);
        notify($tid, tu($tid, 'Your account is no longer attached to a partner site. You can attach it to another one in Settings → Partner site.'), '/cabinet/settings');
        flash(t('User released from your site: {name}', ['name' => $mine['name'] ?: $mine['email']]));
    }
    redirect('/cabinet/agent');
}
if (is_post() && ($_POST['do'] ?? '') === 'secret' && $ag['status'] === 'active') {
    csrf_check();
    q('UPDATE agents SET api_secret = ? WHERE id = ?', [bin2hex(random_bytes(24)), $ag['id']]);
    flash(t('New API secret generated. Update it on your partner site — the old one no longer works.'));
    redirect('/cabinet/agent');
}
if (is_post()) {
    csrf_check();
    $key = trim((string)($_POST['agent_key'] ?? ''));
    $dom = mb_strtolower(trim((string)($_POST['domain'] ?? '')));
    if ($dom !== '' && !preg_match('~^https?://~', $dom)) $dom = 'https://' . $dom;
    $host = (string)parse_url($dom, PHP_URL_HOST);
    if (!preg_match('/^[A-Za-z0-9_-]{16,80}$/', $key)) flash(t('The AGENT_KEY looks wrong. Copy it exactly from your Sysfera site: Basebase → Connection → AGENT_KEY (16–80 letters, digits, - or _).'), 'bad');
    elseif ($host === '' || !str_contains($host, '.')) flash(t('Enter the address of your partner site, for example https://shop.example.com'), 'bad');
    elseif (val('SELECT 1 FROM agents WHERE agent_key = ? AND id <> ?', [$key, $ag['id']])) flash(t('This AGENT_KEY is already connected to another account.'), 'bad');
    else {
        // Agents are approved automatically; only an administrator can suspend one, and a suspended agent stays suspended.
        $same = $ag['agent_key'] === $key && $ag['status'] === 'active';
        $new = $ag['status'] === 'suspended' ? 'suspended' : 'active';
        q('UPDATE agents SET agent_key = ?, domain = ?, status = ? WHERE id = ?', [$key, rtrim($dom, '/'), $new, $ag['id']]);
        if ($new === 'active' && !$ag['api_secret']) q('UPDATE agents SET api_secret = ? WHERE id = ?', [bin2hex(random_bytes(24)), $ag['id']]);
        if ($new === 'suspended') flash(t('Saved, but your account is suspended by Basebase. Contact support.'), 'bad');
        elseif (!$same) {
            notify(admin_user_id(), tu(admin_user_id(), 'New agent connected automatically: {name} ({host}) — you can suspend it in Agents.', ['name' => $u['name'] ?: $u['email'], 'host' => $host]), '/admin/agents');
            flash(t('Connected. Your partner site is active — copy the API secret below into your Sysfera site: Basebase → Connection.'));
        } else flash(t('Saved.'));
    }
    redirect('/cabinet/agent');
}

$total = platform_pct();
$fee = min((float)$ag['agency_fee'], $total);
$sellers = rows('SELECT u.id, u.name, u.email, u.created_at, v.shop_name, v.status AS shop_status FROM users u LEFT JOIN vendors v ON v.user_id = u.id WHERE u.agent_id = ? ORDER BY u.id DESC', [$ag['id']]);
$earned = (float)val("SELECT COALESCE(SUM(amount),0) FROM wallet_tx WHERE user_id = ? AND ref LIKE 'oi%:g'", [$uid]);
$st = ['new' => [t('Not connected'), 'mute'], 'pending' => [t('Waiting for confirmation'), 'warn'], 'active' => [t('Connected'), 'ok'], 'suspended' => [t('Suspended'), 'bad']][$ag['status']];
webhooks_flush(3);
layout(t('Partner site'), function () use ($ag, $total, $fee, $sellers, $earned, $st) { ?>
<div class="card-h"><div><h2 style="margin:0"><?= t('Partner site') ?></h2><span class="muted"><?= t('Connect your Sysfera platform and earn an Agency fee on your sellers\' sales.') ?></span></div><span class="badge <?= $st[1] ?>"><?= $st[0] ?></span></div>
<div class="dash-grid">
  <form class="card span-12" method="post"><?= csrf_field() ?><h3><?= t('1. Connect your platform') ?></h3>
    <p class="muted sm" style="margin-top:0"><?= t('Install Sysfera Platform on your own domain and add the <b>Warehouse Manager</b> and <b>Sysfera WMS → Basebase</b> components. Then, on your Sysfera site, open <b>Basebase → Connection</b> in the left menu: the <b>AGENT_KEY</b> is shown there in the first block (“0. AGENT_KEY”). Copy it and paste it here together with the address of your site.') ?></p>
    <div class="grid2"><?= field(t('Partner site address'), 'domain', $ag['domain'], 'text', 'placeholder="https://shop.your-domain.ru" required') ?><?= field(t('AGENT_KEY'), 'agent_key', $ag['agent_key'] ?? '', 'text', 'placeholder="Paste the key from Basebase → Connection" required autocomplete="off"') ?></div>
    <button class="btn dark"><?= t('Save connection') ?></button>
    <?php if ($ag['status'] === 'pending'): ?><p class="muted sm" style="margin:12px 0 0"><?= t('Waiting for Basebase to confirm the connection. You will get a notification.') ?></p><?php endif; ?></form>

  <section class="card span-12"><h3><?= t('2. Your Agency fee') ?></h3>
    <p style="margin:0 0 8px"><?= t('Your Agency fee is') ?> <b><?= rtrim(rtrim(number_format($fee, 2), '0'), '.') ?>%</b> <?= t('of the margin (price − promo price) on every sale of your sellers.') ?></p>
    <p class="muted sm" style="margin:0"><?= e(t('It is part of the platform commission ({total}%), shared with Basebase — sellers and bloggers never pay more. Basebase keeps {rest}%. Money arrives in your wallet when the order item is marked as Delivered.', ['total' => rtrim(rtrim(number_format($total, 2), '0'), '.'), 'rest' => rtrim(rtrim(number_format(max(0, $total - $fee), 2), '0'), '.')])) ?></p>
    <div class="kpis" style="margin-top:16px"><div class="kpi"><small><?= t('Your users') ?></small><b><?= count($sellers) ?></b></div><div class="kpi gold"><small><?= t('Agency fee earned') ?></small><b><?= money($earned) ?></b></div></div></section>

  <section class="card span-12"><h3><?= t('3. API access') ?></h3>
    <?php if ($ag['status'] === 'active' && $ag['api_secret']): ?>
      <p class="muted sm" style="margin-top:0"><?= t('Enter these three values on your Sysfera site: Basebase → Connection, block “Access to Basebase”. Keep the secret private: it signs every request between your site and Basebase.') ?></p>
      <div class="grid2"><label class="fld"><span><?= t('Agent ID') ?></span><input readonly value="<?= (int)$ag['id'] ?>"></label><label class="fld"><span><?= t('API address') ?></span><input readonly value="<?= e(site_url() . '/api/v1') ?>"></label></div>
      <div class="share-box"><input readonly type="password" value="<?= e($ag['api_secret']) ?>" id="apisec"><button type="button" class="btn sm" style="flex:none" data-copy="<?= e($ag['api_secret']) ?>"><?= t('Copy secret') ?></button>
        <form method="post" data-confirm="<?= e(t('Generate a new secret? The old one stops working immediately.')) ?>" style="flex:none"><?= csrf_field() ?><input type="hidden" name="do" value="secret"><button class="btn sm danger"><?= t('Regenerate') ?></button></form></div>
    <?php else: ?><p class="muted" style="margin:0"><?= t('Available after Basebase confirms your connection.') ?></p><?php endif; ?></section>

  <section class="card span-12"><h3><?= t('4. Users of your platform') ?></h3>
    <p class="muted sm" style="margin-top:0"><?= t('You manage the accounts. Their orders and products are private to them: you only see totals on your Dashboard.') ?></p>
    <?php if ($sellers): ?><div class="scroll"><table class="tbl"><thead><tr><th><?= t('User') ?></th><th><?= t('Shop') ?></th><th><?= t('Registered') ?></th><th><?= t('Status') ?></th><th></th></tr></thead><tbody>
      <?php foreach ($sellers as $s): $susp = ($s['shop_status'] ?? '') === 'suspended'; ?><tr><td><b><?= e($s['name'] ?: '—') ?></b><div class="muted sm"><?= e($s['email']) ?></div></td><td><?= e($s['shop_name'] ?: '—') ?></td><td><?= $s['created_at'] ? e(date('d.m.Y', strtotime($s['created_at']))) : '—' ?></td>
        <td><span class="badge <?= $susp ? 'bad' : 'ok' ?>"><?= $susp ? t('Suspended') : t('Active') ?></span></td>
        <td><form method="post" class="share-box" style="justify-content:flex-end"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
          <?php if ($s['shop_status'] !== null): ?><button class="btn sm <?= $susp ? 'dark' : 'danger' ?>" name="do" value="user-status" onclick="this.form.status.value='<?= $susp ? 'active' : 'suspended' ?>'"><?= $susp ? t('Activate') : t('Suspend') ?></button><input type="hidden" name="status" value=""><?php endif; ?>
          <button class="btn sm" name="do" value="user-release" onclick="return confirm(<?= e(json_encode(t('Release this user from your site? They can attach to another site themselves.'), JSON_UNESCAPED_UNICODE)) ?>)"><?= t('Release') ?></button></form></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php else: ?><p class="muted" style="margin:0"><?= t('No users yet. People who register on your platform and export products to Basebase will appear here.') ?></p><?php endif; ?></section>
</div>
<?php }, ['cabinet' => true]);
