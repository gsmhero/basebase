<?php
$u = require_perm(require_login(), 'orders');
$vid = (int)$u['vid'];
$isAdmin = $u['role'] === 'admin';
$statuses = array_map('status_label', array_combine(array_keys(ITEM_STATUSES), array_keys(ITEM_STATUSES)));

/* ---------- order detail ---------- */
if (!empty($seg[2])) {
    $oid = (int)$seg[2];
    $o = row('SELECT o.*, u.email AS cust_email FROM orders o JOIN users u ON u.id = o.customer_id WHERE o.id = ?', [$oid]);
    $items = $o ? rows('SELECT oi.*, p.image, p.id AS pid FROM order_items oi LEFT JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ?', [$oid]) : [];
    $isCust = $o && (int)$o['customer_id'] === (int)$u['id'];
    $mineItems = array_filter($items, fn($i) => $isAdmin || $isCust || ($vid && ((int)$i['vendor_id'] === $vid || (int)$i['reseller_id'] === $vid)));
    if (!$o || !$mineItems) { flash(t('Order not found.'), 'warn'); redirect('/cabinet/orders'); }

    if (is_post()) {
        csrf_check();
        $do = $_POST['do'] ?? '';
        if ($do === 'status') {
            $it = row('SELECT * FROM order_items WHERE id = ? AND order_id = ?', [(int)$_POST['item'], $oid]);
            $new = $_POST['status'] ?? '';
            $isKeyItem = $it && val('SELECT is_digital FROM products WHERE id = ?', [$it['product_id']]);   // its status follows the payment: administrator only
            if ($it && isset($statuses[$new]) && ($isAdmin || (!$isKeyItem && (int)$it['vendor_id'] === $vid))) {
                apply_item_status($it, $new);
                flash(t('Status updated.'));
            }
        } elseif ($do === 'pay') {
            if (!$isCust || $o['payment_status'] !== 'unpaid') flash(t('This order cannot be paid.'), 'warn');
            elseif (preg_replace('/\D+/', '', (string)($_POST['card'] ?? '')) !== '4242424242424242') flash(t('Test payment declined. Use the test card 4242 4242 4242 4242.'), 'bad');
            else {
                q("UPDATE orders SET payment_status = 'paid', payment_method = 'test' WHERE id = ? AND payment_status = 'unpaid'", [$oid]);
                foreach (array_unique(array_column($items, 'vendor_id')) as $sv) { $su = (int)val('SELECT user_id FROM vendors WHERE id = ?', [$sv]); if ($su) notify($su, tu($su, 'Order {no} has been paid', ['no' => 'BB-' . (1000 + $oid)]), '/cabinet/orders/' . $oid); }
                if (digital_release($oid)) mail_keys($oid);
                flash(t('Payment received (test payment, no real money).'));
            }
        } elseif ($do === 'payment' && ($isAdmin || array_filter($items, fn($i) => (int)$i['vendor_id'] === $vid)) && in_array($_POST['pay'] ?? '', ['unpaid', 'paid', 'refunded'], true)) {
            if (digital_order($oid)) {
                if (!$isAdmin) { flash(t('Only the administrator confirms payments for digital products.'), 'warn'); redirect('/cabinet/orders/' . $oid); }
                // the administrator's confirmation is a real payment, whatever the customer tried before
                if ($_POST['pay'] === 'paid') q("UPDATE orders SET payment_method = 'manual' WHERE id = ?", [$oid]);
            }
            q('UPDATE orders SET payment_status = ? WHERE id = ?', [$_POST['pay'], $oid]); flash(t('Payment status updated.'));
            if (digital_release($oid)) mail_keys($oid);
        }
        redirect('/cabinet/orders/' . $oid);
    }

    $isDigital = digital_order($oid);
    $digitalItems = array_column(rows('SELECT oi.id, oi.renew_key_id FROM order_items oi JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ? AND p.is_digital = 1', [$oid]), null, 'id');
    $keys = digital_order_keys($oid);
    $canEdit = fn($i) => $isAdmin || (!isset($digitalItems[$i['id']]) && (int)$i['vendor_id'] === $vid);
    $canPay = $isAdmin || (!$isDigital && array_filter($items, fn($i) => (int)$i['vendor_id'] === $vid));
    layout(t('Order {no}', ['no' => 'BB-' . (1000 + $oid)]), function () use ($o, $mineItems, $statuses, $canEdit, $canPay, $isCust, $vid, $isAdmin, $oid, $isDigital, $digitalItems, $keys) {
        $sum = 0; foreach ($mineItems as $i) $sum += $i['price'] * $i['qty']; ?>
    <div class="card-h"><div><div class="crumbs" style="margin:0"><a href="/cabinet/orders"><?= t('Orders') ?></a> /</div><h2 style="margin:0"><?= e(t('Order {no}', ['no' => 'BB-' . (1000 + $oid)])) ?></h2></div><div><?= badge($o['payment_status']) ?> <span class="muted sm"><?= fdatetime($o['created_at']) ?></span></div></div>
    <div class="dash-grid">
      <section class="card span-8"><h3><?= t('Items') ?></h3>
        <?php foreach ($mineItems as $i): ?><div class="line" style="grid-template-columns:64px 1fr auto"><a class="th" style="width:64px;height:64px" href="/product/<?= (int)$i['product_id'] ?>"><?= pimg(['id' => $i['product_id'], 'title' => $i['title'], 'image' => $i['image']]) ?></a>
          <div><b><?= e($i['title']) ?></b><?= $i['variant'] ? ' <span class="muted">· ' . e($i['variant']) . '</span>' : '' ?><div class="muted sm"><?= money($i['price']) ?> × <?= $i['qty'] ?><?php if ($isAdmin || (int)$i['vendor_id'] === $vid): ?> · <?= e(t('you receive {sum}', ['sum' => money($i['price'] * $i['qty'] - $i['commission'] - $i['reseller_fee'])])) ?><?= $isAdmin ? ' · ' . e(t('platform {sum}', ['sum' => money($i['commission'] - $i['agent_fee'])])) . ($i['agent_fee'] > 0 ? ' · ' . e(t('agent {sum}', ['sum' => money($i['agent_fee'])])) : '') . ($i['reseller_fee'] > 0 ? ' · ' . e(t('blogger {sum}', ['sum' => money($i['reseller_fee'])])) : '') : '' ?><?php elseif ((int)$i['reseller_id'] === $vid): ?> · <?= t('your commission') ?> <b style="color:var(--ok)"><?= money($i['reseller_fee']) ?></b><?php endif; ?></div></div>
          <div class="right"><b><?= money($i['price'] * $i['qty']) ?></b><div style="margin-top:6px">
            <?php if ($canEdit($i)): ?><form method="post" class="share-box"><?= csrf_field() ?><input type="hidden" name="do" value="status"><input type="hidden" name="item" value="<?= $i['id'] ?>"><select name="status" onchange="this.form.submit()" style="padding:6px 8px;font-size:13px"><?php foreach ($statuses as $k => $l): ?><option value="<?= $k ?>" <?= $i['item_status'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></form>
            <?php else: echo badge($i['item_status']); endif; ?></div></div></div>
          <?php /* keys: for the buyer, the administrator and the seller of the item, not for a blogger */
          if (isset($digitalItems[$i['id']]) && ($isCust || $isAdmin || (int)$i['vendor_id'] === $vid)): $k = $keys[$i['id']] ?? null; ?>
            <div class="notice" style="margin:0 0 12px"><?php if ($k): ?><b><?= $k['test'] ? t('Test license key') : t('License key') ?></b>
              <?php foreach ($k['keys'] as $code): ?><div class="row" style="gap:8px;align-items:center;margin-top:6px"><code style="flex:none"><?= e($code) ?></code><button type="button" class="btn sm" style="flex:none" data-copy="<?= e($code) ?>"><?= t('Copy') ?></button></div>
                <?php if ($k['until'][$code]): ?><div class="sm" style="margin-top:4px"><?= e(t('Valid until {date}', ['date' => license_date($k['until'][$code])])) ?> · <a class="link" href="<?= e(license_renew_url($k['product'], $code)) ?>"><?= t('Renew') ?></a></div><?php endif; ?><?php endforeach; ?>
              <?php if ($k['url'] !== ''): ?><a class="btn gold sm" style="margin-top:10px" href="<?= e($k['url']) ?>" target="_blank" rel="noopener noreferrer"><?= ico('upload', 14) ?> <?= t('Download') ?></a><?php endif; ?>
            <?php else: ?><?= $o['payment_status'] === 'refunded' ? t('The license key was cancelled.') : ($digitalItems[$i['id']]['renew_key_id'] ? t('The license is extended after the payment is confirmed.') : t('The license key appears here after the payment is confirmed.')) ?><?php endif; ?></div>
          <?php endif; ?><?php endforeach; ?>
        <div class="row" style="justify-content:flex-end;font:700 20px var(--fd);padding-top:14px"><?= money($sum) ?></div>
      </section>
      <section class="card span-4"><h3><?= t('Customer') ?></h3>
        <p style="margin:0 0 4px"><b><?= e($o['name']) ?></b></p><p class="muted" style="margin:0"><?= e($o['phone']) ?></p><p class="muted"><?= e($o['cust_email']) ?></p>
        <h3 style="margin-top:20px"><?= t('Delivery') ?></h3><p style="margin:0"><?= e(t($o['delivery_method'])) ?></p><p class="muted"><?= e($o['address']) ?></p>
        <?php if ($o['notes']): ?><h3 style="margin-top:20px"><?= t('Notes') ?></h3><p class="muted"><?= e($o['notes']) ?></p><?php endif; ?>
        <h3 style="margin-top:20px"><?= t('Payment') ?></h3><p class="muted" style="margin:0 0 8px"><?= $o['payment_method'] === 'test' ? t('Test payment (simulated)') : ($o['payment_method'] === 'manual' ? t('Confirmed by the administrator') : ($isDigital ? t('Pay the seller; key after confirmation') : t('On delivery'))) ?></p>
        <?php if ($isAdmin && $isDigital && ($o['payment_status'] !== 'paid' || $o['payment_method'] === 'test')): ?><form method="post" data-confirm="<?= e(t('Has the money really arrived? Real license keys will be sent to the customer.')) ?>" style="margin-bottom:12px"><?= csrf_field() ?><input type="hidden" name="do" value="payment"><input type="hidden" name="pay" value="paid"><button class="btn gold block"><?= t('Confirm payment and send keys') ?></button></form><?php endif; ?>
        <?php if ($isCust && $o['payment_status'] === 'unpaid'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="do" value="pay"><input name="card" value="4242 4242 4242 4242" inputmode="numeric" placeholder="<?= e(t('Test card number')) ?>"><p class="muted sm" style="margin:6px 0 10px"><?= t('Test payment — card 4242 4242 4242 4242 succeeds.') ?></p><button class="btn gold block"><?= e(t('Pay {sum} now', ['sum' => money($sum)])) ?></button></form><?php endif; ?>
        <?php if ($canPay): ?><form method="post" class="share-box" style="margin-top:12px"><?= csrf_field() ?><input type="hidden" name="do" value="payment"><select name="pay" onchange="this.form.submit()"><?php foreach (['unpaid', 'paid', 'refunded'] as $s): ?><option value="<?= $s ?>" <?= $o['payment_status'] === $s ? 'selected' : '' ?>><?= e(status_label($s)) ?></option><?php endforeach; ?></select></form><?php else: echo badge($o['payment_status']); endif; ?>
        <?php if (!$isCust): ?><a class="btn block" style="margin-top:20px" href="/cabinet/messenger/<?= (int)$o['customer_id'] ?>"><?= ico('msg', 16) ?> <?= t('Message customer') ?></a><?php endif; ?>
      </section>
    </div>
    <?php }, ['cabinet' => true]);
    exit;
}

/* ---------- list ---------- */
$from = $_GET['from'] ?? ''; $to = $_GET['to'] ?? ''; $cat = (int)($_GET['cat'] ?? 0); $st = $_GET['status'] ?? 'all';
$mine = $vid ? "(oi.vendor_id = $vid OR oi.reseller_id = $vid OR o.customer_id = {$u['id']})" : "o.customer_id = {$u['id']}";
if ($isAdmin) $mine = '1';
$w = [$mine]; $a = [];
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) { $w[] = 'o.created_at >= ?'; $a[] = $from; }
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) { $w[] = 'o.created_at < DATE_ADD(?, INTERVAL 1 DAY)'; $a[] = $to; }
if ($cat) { $w[] = 'oi.product_id IN (SELECT id FROM products WHERE category_id = ? OR category_id IN (SELECT id FROM categories WHERE parent_id = ?))'; array_push($a, $cat, $cat); }
if ($st === 'active') $w[] = "oi.item_status IN ('pending','prepare','shipped','on_delivery')";
elseif (isset($statuses[$st])) { $w[] = 'oi.item_status = ?'; $a[] = $st; }
$orders = rows('SELECT o.id, o.created_at, o.name, o.payment_status, o.delivery_method, o.notes, SUM(oi.qty) qty, SUM(oi.price*oi.qty) total, MIN(oi.item_status) st
   FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE ' . implode(' AND ', $w) . ' GROUP BY o.id, o.created_at, o.name, o.payment_status, o.delivery_method, o.notes ORDER BY o.id DESC LIMIT 100', $a);
$tree = categories_tree(true);
layout(can_supply($u) ? t('Orders manager') : t('My orders'), function () use ($orders, $statuses, $from, $to, $cat, $st, $tree, $u) { ?>
<div class="card-h"><h2 style="margin:0"><?= can_supply($u) ? t('Orders manager') : t('My orders') ?></h2></div>
<form class="card row" method="get" style="align-items:flex-end">
  <label class="fld" style="margin:0"><span><?= t('From') ?></span><input type="date" name="from" value="<?= e($from) ?>"></label>
  <label class="fld" style="margin:0"><span><?= t('To') ?></span><input type="date" name="to" value="<?= e($to) ?>"></label>
  <label class="fld" style="margin:0"><span><?= t('Category') ?></span><select name="cat"><option value=""><?= t('All') ?></option><?php foreach ($tree as $c): ?><option value="<?= $c['id'] ?>" <?= $cat === (int)$c['id'] ? 'selected' : '' ?>><?= e(cat_label($c)) ?></option><?php endforeach; ?></select></label>
  <label class="fld" style="margin:0"><span><?= t('Status') ?></span><select name="status"><option value="all"><?= t('All') ?></option><option value="active" <?= $st === 'active' ? 'selected' : '' ?>><?= t('Active') ?></option><?php foreach ($statuses as $k => $l): ?><option value="<?= $k ?>" <?= $st === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
  <button class="btn dark" style="flex:none"><?= t('Filter') ?></button>
</form>
<section class="card scroll"><table class="tbl"><thead><tr><th><?= t('Order ID') ?></th><th><?= t('Order date') ?></th><th><?= t('Customer') ?></th><th class="num"><?= t('Items') ?></th><th class="num"><?= t('Total amount') ?></th><th><?= t('Order status') ?></th><th><?= t('Payment') ?></th><th><?= t('Delivery') ?></th><th><?= t('Customer notes') ?></th></tr></thead><tbody>
  <?php foreach ($orders as $o): ?><tr><td><a class="link" href="/cabinet/orders/<?= $o['id'] ?>"><b>BB-<?= 1000 + $o['id'] ?></b></a></td><td><?= fdate($o['created_at']) ?></td><td><?= e($o['name']) ?></td><td class="num"><?= $o['qty'] ?></td><td class="num"><?= money($o['total']) ?></td><td><?= badge($o['st']) ?></td><td><?= badge($o['payment_status']) ?></td><td><?= e(t($o['delivery_method'])) ?></td><td class="muted"><?= e($o['notes'] ?: t('— none —')) ?></td></tr><?php endforeach; ?>
  <?php if (!$orders): ?><tr><td colspan="9" class="center muted" style="padding:36px"><?= t('No orders match.') ?></td></tr><?php endif; ?></tbody></table></section>
<?php }, ['cabinet' => true]);
