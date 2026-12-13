<?php
/*
 * Renewal of a subscription key: /renew/{product id}?key=…  The program, the order page and the emails link here.
 * No sign-in: whoever holds the key may pay for it. The order belongs to the original buyer.
 */
$pid = (int)($seg[1] ?? 0);
$code = trim((string)($_POST['key'] ?? $_GET['key'] ?? ''));
$product = row('SELECT * FROM products WHERE id = ? AND is_digital = 1', [$pid]);
if (!$product) {
    http_response_code(404);
    layout(t('Not found'), fn() => print('<section class="wrap empty"><h2>' . t('Product not found') . '</h2><a class="btn dark" href="/products">' . t('Back to catalog') . '</a></section>'));
    exit;
}
$k = $code !== '' ? license_renewal_key($pid, $code) : null;
$here = '/renew/' . $pid . ($code !== '' ? '?key=' . rawurlencode($code) : '');

if (is_post() && $k) {
    csrf_check();
    try {
        $oid = license_renew_order($k, ($_POST['pay'] ?? '') === 'test' ? 'test' : 'cod');
        if ($oid) { mail_order($oid); flash($k['is_test'] ? t('Test renewal done.') : t('Renewal order {no} placed. The license is extended after the payment is confirmed.', ['no' => 'BB-' . (1000 + $oid)])); }
        else flash(t('A renewal of this key is already waiting for payment confirmation.'), 'warn');
    } catch (RuntimeException $e) { flash($e->getMessage(), 'bad'); }
    redirect($here);
}

$pending = $k && license_renewal_pending((int)$k['id']);
layout(t('Renew license'), function () use ($product, $pid, $code, $k, $pending) { ?>
<div class="wrap" style="max-width:620px">
  <div class="page-h"><div class="crumbs"><a href="/product/<?= $pid ?>"><?= e($product['title']) ?></a> /</div><h1><?= t('Renew license') ?></h1></div>
  <div class="card" style="margin-top:18px">
    <?php if ($k): ?>
      <p style="margin-top:0"><b><?= e($product['title']) ?></b><br><code><?= e($k['code']) ?></code></p>
      <p><?= e(license_expired($k) ? t('The subscription ended on {date}.', ['date' => license_date($k['expires_at'])]) : t('Valid until {date}', ['date' => license_date($k['expires_at'])])) ?></p>
      <p class="price"><?= money(eff_price($product)) ?> <span class="muted sm"><?= e(price_period($product)) ?></span></p>
      <?php if ($pending): ?><div class="notice"><?= t('A renewal of this key is already waiting for payment confirmation.') ?></div>
      <?php else: ?>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="key" value="<?= e($code) ?>"><input type="hidden" name="pay" value="<?= $k['is_test'] ? 'test' : 'cod' ?>">
        <p class="muted sm"><?= $k['is_test'] ? t('This is a test key: it is renewed with a test payment, no real money.') : t('Pay the seller. The license is extended after the payment is confirmed.') ?></p>
        <button class="btn gold block lg"><?= t('Renew') ?></button></form>
      <?php endif; ?>
    <?php else: ?>
      <?php if ($code !== ''): ?><div class="flash bad" style="margin:0 0 14px"><?= t('This key cannot be renewed. Check it, or ask the seller.') ?></div><?php endif; ?>
      <form method="get" action="/renew/<?= $pid ?>">
        <?= field(t('Your license key'), 'key', $code, 'text', 'required maxlength="190"') ?>
        <button class="btn dark"><?= t('Continue') ?></button></form>
    <?php endif; ?>
  </div>
</div>
<?php });
