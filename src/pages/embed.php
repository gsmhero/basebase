<?php
/*
 * Embeddable shop widget: /embed/product/{id}  /embed/products?ids=1,2,3  /embed/set/{id}  /embed/group/{vendor_id}?grp=Name  /embed/shop/{vendor_id}   (+ ?shop={reseller id})
 * Placed in an <iframe> on any site. Guests buy right inside it — no session or cookies needed (stateless signed token).
 */
header_remove('X-Frame-Options');
header('Content-Security-Policy: frame-ancestors *');
header('Cache-Control: no-store');
if (lang_valid($_GET['lang'] ?? $_POST['lang'] ?? null)) set_lang($_GET['lang'] ?? $_POST['lang']);   // the widget follows ?lang=ru|en, else the visitor's language, else Russian

$kind = $seg[1] ?? ''; $eid = (int)($seg[2] ?? 0);
$host = (!empty($_SERVER['HTTPS']) ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'www.basebase.ru');
$shop = (int)($_GET['shop'] ?? $_POST['shop'] ?? 0);
$grp = (string)($_GET['grp'] ?? $_POST['grp'] ?? '');

function emb_key(): string { return hash('sha256', 'embed|' . env('DB_PASS') . '|' . env('DB_NAME')); }
function emb_token(): string { $t = time(); return $t . '.' . hash_hmac('sha256', (string)$t, emb_key()); }
function emb_ok(string $tok): bool {
    $x = explode('.', $tok);
    return count($x) === 2 && ctype_digit($x[0]) && time() - (int)$x[0] < 21600 && hash_equals(hash_hmac('sha256', $x[0], emb_key()), $x[1]);
}

/* ---------- what is being embedded ---------- */
$items = []; $title = ''; $link = $host . '/'; $fixed = false; $vendorId = 0;
if ($kind === 'product') {
    $p = row('SELECT * FROM products WHERE id = ? AND status = "active"', [$eid]);
    if ($p) { $items[] = ['p' => $p, 'qty' => 1]; $title = $p['title']; $link = "$host/product/{$p['id']}"; $vendorId = (int)$p['vendor_id']; }
} elseif ($kind === 'products') {   // several products side by side, one checkout: /embed/products?ids=40,41,42
    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? '')))))), 0, 12);
    foreach ($ids as $pid) { $p = row('SELECT * FROM products WHERE id = ? AND status = "active"', [$pid]); if ($p) $items[] = ['p' => $p, 'qty' => count($ids) > 1 ? 0 : 1]; }
    $title = ''; $link = "$host/products";
} elseif ($kind === 'set') {
    $set = row('SELECT s.*, v.shop_name FROM product_sets s JOIN vendors v ON v.id = s.vendor_id WHERE s.id = ? AND v.hidden = 0', [$eid]);
    if ($set) {
        foreach (rows('SELECT p.*, si.qty AS set_qty FROM set_items si JOIN products p ON p.id = si.product_id WHERE si.set_id = ? AND p.status = "active"', [$eid]) as $p) $items[] = ['p' => $p, 'qty' => (int)$p['set_qty']];
        $title = $set['title']; $link = "$host/set/{$set['id']}"; $fixed = true; $shop = (int)$set['vendor_id'];
    }
} elseif ($kind === 'shop') {
    $vs = row('SELECT * FROM vendors WHERE id = ? AND hidden = 0', [$eid]);
    if ($vs) {
        foreach (rows('SELECT p.* FROM products p WHERE p.status = "active" AND (p.id IN (SELECT product_id FROM collection_items WHERE vendor_id = ?) OR p.vendor_id = ?) ORDER BY p.id DESC LIMIT 24', [$eid, $eid]) as $p) $items[] = ['p' => $p, 'qty' => 0];
        $title = $vs['shop_name']; $link = "$host/shop/{$vs['slug']}"; $shop = $eid;
    }
} elseif ($kind === 'group') {
    $vs = row('SELECT * FROM vendors WHERE id = ? AND hidden = 0', [$eid]);
    if ($vs && $grp !== '') {
        foreach (rows('SELECT p.* FROM collection_items ci JOIN products p ON p.id = ci.product_id WHERE ci.vendor_id = ? AND ci.grp = ? AND p.status = "active" ORDER BY ci.created_at DESC LIMIT 24', [$eid, $grp]) as $p) $items[] = ['p' => $p, 'qty' => 0];
        $title = $grp; $link = "$host/shop/{$vs['slug']}?group=" . urlencode($grp); $shop = $eid;
    }
}
if ($shop && !val('SELECT 1 FROM vendors WHERE id = ?', [$shop])) $shop = 0;
if ($shop && $kind === 'product') $link .= '?shop=' . $shop;

$err = ''; $done = null; $guestNew = false;
// ?bare=1&accent=4f46e5 : the block takes on the look of the page it stands in (no frame, no footer, the page's accent colour)
$bare = !empty($_GET['bare']);
$accent = preg_match('/^[0-9a-f]{6}$/i', (string)($_GET['accent'] ?? '')) ? strtolower($_GET['accent']) : '';
$accentInk = $accent !== '' && (0.299 * hexdec(substr($accent, 0, 2)) + 0.587 * hexdec(substr($accent, 2, 2)) + 0.114 * hexdec(substr($accent, 4, 2))) > 170 ? '#16181d' : '#fff';
$allDigital = $items && !array_filter($items, fn($it) => empty($it['p']['is_digital']));

/** True when everything being bought is digital: nothing to ship, so no phone or address is asked. */
function embed_digital(array $items, array $lines): bool {
    $d = [];
    foreach ($items as $it) $d[(int)$it['p']['id']] = !empty($it['p']['is_digital']);
    foreach ($lines as $l) if (empty($d[$l['pid']])) return false;
    return (bool)$lines;
}

/* ---------- order ---------- */
if ($items && is_post()) {
    $f = array_map(fn($k) => mb_substr(trim((string)($_POST[$k] ?? '')), 0, 190), ['cname', 'email', 'phone', 'address', 'delivery', 'notes']);
    [$cname, $email, $phone, $address, $delivery, $notes] = $f; $email = mb_strtolower($email);
    $pay = ($_POST['pay'] ?? 'cod') === 'test' ? 'test' : 'cod';
    $lines = [];
    foreach ($items as $it) {
        $p = $it['p']; $pid = (int)$p['id'];
        $qty = $fixed ? (int)$it['qty'] : max(0, min(999, (int)($_POST['qty'][$pid] ?? 0)));
        if ($qty < 1) continue;
        $variant = '';
        $vars = json_decode($p['variants'] ?? '[]', true) ?: [];
        if ($vars) {
            $variant = (string)($_POST['var'][$pid] ?? '');
            if (!in_array($variant, array_column($vars, 'name'), true)) $variant = (string)$vars[0]['name'];
        }
        $lines[] = ['pid' => $pid, 'qty' => $qty, 'variant' => $variant, 'unit' => eff_price($p, $variant), 'shop_id' => $shop, 'title' => $p['title']];
    }
    if (($_POST['website'] ?? '') !== '' || !emb_ok((string)($_POST['tok'] ?? ''))) $err = t('The form has expired. Please reload the widget and try again.');
    elseif (!$lines) $err = t('Choose at least one item.');
    elseif ($cname === '' || (!($digital = embed_digital($items, $lines)) && ($phone === '' || $address === '')) || !filter_var($email, FILTER_VALIDATE_EMAIL)) $err = t('Fill in name, a valid email, phone and delivery address.');
    elseif ($pay === 'test' && preg_replace('/\D+/', '', (string)($_POST['card'] ?? '')) !== '4242424242424242') $err = t('Test payment declined. Use the test card 4242 4242 4242 4242.');
    elseif ($email === mb_strtolower(env('ADMIN_EMAIL', 'admin@basebase.ru'))) $err = t('Please use another email address.');
    else {
        try {
            $ex = row('SELECT id, is_guest FROM users WHERE email = ?', [$email]);
            if ($ex) $cid = (int)$ex['id'];
            else {
                q("INSERT INTO users (email, name, phone, password_hash, role, is_guest, last_seen) VALUES (?,?,?,?,'customer',1,NOW())", [$email, $cname, $phone, password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)]);
                $cid = (int)db()->lastInsertId(); $guestNew = true;
            }
            $oid = place_order($cid, $lines, ['name' => $cname, 'phone' => $phone, 'address' => $address, 'delivery' => $delivery, 'notes' => $notes], $pay);
            $mailed = mail_order($oid);
            $done = ['digital' => $digital, 'oid' => $oid, 'mailed' => $mailed, 'pay' => $pay, 'total' => array_sum(array_map(fn($l) => $l['unit'] * $l['qty'], $lines))];
        } catch (RuntimeException $e) { $err = $e->getMessage(); }
    }
}
$tok = emb_token();
$posted = fn($k, $d = '') => e($_POST[$k] ?? $d);
?><!doctype html>
<html lang="<?= e(current_lang()) ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title><?= e($title ?: 'basebase') ?> — basebase.ru</title>
<style>
:root{color-scheme:light}
*{box-sizing:border-box}
html{overflow-x:hidden}
body{margin:0;background:transparent;color:#15171e;font:400 14px/1.45 system-ui,-apple-system,'Segoe UI',Roboto,sans-serif}
.w{background:#fff;border:1px solid #e8e5dc;border-radius:14px;overflow:hidden;max-width:720px}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:12px;padding:12px}
.grid:has(>.it:only-child){grid-template-columns:minmax(190px,280px);justify-content:center}   /* one product: in the middle of the block */
.it{display:flex;flex-direction:column;border:1px solid #e8e5dc;border-radius:12px;overflow:hidden;background:#fff}
.th{display:grid;place-items:center;aspect-ratio:1/1;background:#f0ede5;font:700 44px system-ui;color:#fff;overflow:hidden}
.th img{width:100%;height:100%;object-fit:cover}
.bd{padding:10px 12px 12px;display:flex;flex-direction:column;gap:4px;flex:1}
.bd b{font-size:14px;line-height:1.3}
.it b{display:block}.m{color:#6c707c;font-size:12.5px}
.pr{font-weight:700;white-space:nowrap}
select,input:not([type=radio]){font:inherit;border:1px solid #e0dcd0;border-radius:8px;padding:7px 9px;background:#fff;color:#15171e;width:100%}
.q{width:64px!important;text-align:center}
.ctl{display:flex;gap:6px;margin-top:auto;padding-top:6px;flex-wrap:wrap;align-items:center}.ctl select{width:auto;max-width:160px}
.bar{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:12px 14px;flex-wrap:wrap}
.btn{border:0;border-radius:99px;background:#b8893a;color:#fff;font:700 14px system-ui;padding:11px 22px;cursor:pointer}
.btn:hover{background:#8a6420}.btn[disabled]{opacity:.45;cursor:default}
.tot{font:700 18px system-ui}
#co{padding:4px 14px 14px;border-top:1px solid #f0ede5}
.g2{display:grid;grid-template-columns:1fr 1fr;gap:10px}@media(max-width:520px){.g2{grid-template-columns:1fr}.grid{grid-template-columns:repeat(2,1fr);gap:8px;padding:8px}}
label.f{display:block;margin:10px 0 0}label.f span{display:block;font-size:12px;color:#6c707c;margin-bottom:3px}
.rd{display:flex;align-items:center;gap:8px;margin:6px 0}
.err{background:#fbe1e1;color:#8c2323;padding:10px 14px;font-weight:600}
.ok{padding:26px 18px;text-align:center}.ok h2{margin:0 0 6px;font-size:20px}
.ft{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:9px 14px;background:#faf8f3;border-top:1px solid #f0ede5;font-size:12.5px;color:#6c707c}
.ft a{color:#15171e;font-weight:700;display:inline-flex;align-items:center;gap:7px}
.ft svg{height:18px;width:auto;display:block}
.hp{position:absolute;left:-9999px}
<?php if ($bare): ?>
body{font-size:15px;color:#16181d}
.w{border:0;background:transparent;border-radius:0;max-width:none}
.it{border-color:#e3e6eb;border-radius:10px}.grid{padding:0 0 12px}.bar{padding:12px 0}#co{padding:4px 0 14px;border-top-color:#e3e6eb}
.ft{display:none}.ok{padding:18px 0}
.btn{border-radius:8px;<?= $accent !== '' ? 'background:#' . $accent . ';color:' . $accentInk . ';' : '' ?>}.btn:hover{<?= $accent !== '' ? 'background:#' . $accent . ';' : '' ?>filter:brightness(.92)}
<?php endif; ?>
</style></head><body>
<div class="w" id="w">
<?php if (!$items): ?>
  <div class="ok"><h2><?= t('Not available') ?></h2><p class="m"><?= t('This product is no longer available.') ?></p></div>
<?php elseif ($done): ?>
  <div class="ok"><h2><?= e(t('Thank you! Order {no} placed', ['no' => 'BB-' . (1000 + $done['oid'])])) ?></h2>
    <p><?= $done['pay'] === 'test' ? e(t('Paid')) : e(t('To pay on delivery:')) ?> <b><?= money($done['total']) ?></b><?= $done['pay'] === 'test' ? ' ' . e(t('(test payment, no real money)')) : '' ?>. <?= e($done['digital'] ? ($done['pay'] === 'test' ? t('The test key is in your email.') : t('Your license key will be sent after the payment is confirmed.')) : t('The seller will contact you shortly.')) ?></p>
    <p class="m"><?= $done['mailed'] ? ($guestNew ? th('We sent the order details to <b>{email}</b> with a link to set your password and track the order.', ['email' => $email]) : th('We sent the order details to <b>{email}</b>.', ['email' => $email])) : e(t('We could not send the confirmation email, but your order is saved.')) ?></p>
    <a class="btn" style="display:inline-block;text-decoration:none" href="<?= e($link) ?>" target="_blank" rel="noopener"><?= t('More on basebase.ru') ?></a></div>
<?php else: ?>
  <?php if ($err): ?><div class="err"><?= e($err) ?></div><?php endif; ?>
  <form method="post" id="f" autocomplete="on">
    <input type="hidden" name="tok" value="<?= e($tok) ?>"><input type="hidden" name="shop" value="<?= $shop ?>"><input type="hidden" name="grp" value="<?= e($grp) ?>">
    <input class="hp" type="text" name="website" tabindex="-1" autocomplete="off" aria-hidden="true">
    <div class="grid">
    <?php foreach ($items as $it): $p = $it['p']; $pid = (int)$p['id']; $vars = json_decode($p['variants'] ?? '[]', true) ?: []; $qv = $_POST['qty'][$pid] ?? $it['qty']; ?>
    <div class="it" data-price="<?= eff_price($p) ?>">
      <a class="th" href="<?= e($host . '/product/' . $pid . ($shop ? '?shop=' . $shop : '')) ?>" target="_blank" rel="noopener" style="<?= $p['image'] ? '' : 'background:hsl(' . (($pid * 47) % 360) . ' 45% 55%)' ?>"><?= $p['image'] ? '<img src="' . e($host . $p['image']) . '" alt="' . e($p['title']) . '">' : e(mb_strtoupper(mb_substr(trim($p['title']), 0, 1))) ?></a>
      <div class="bd"><b><?= e($p['title']) ?></b>
        <div class="pr"><?= money(eff_price($p) * ($fixed ? $it['qty'] : 1)) ?></div><?php if (price_period($p) !== ''): ?><span class="m"><?= e(price_period($p)) ?></span><?php endif; ?>
        <div class="ctl">
          <?php if ($vars): ?><select name="var[<?= $pid ?>]" class="v"><?php foreach ($vars as $v): if ((int)$v['stock'] < 1) continue; ?><option value="<?= e($v['name']) ?>" data-price="<?= e(eff_price($p, $v['name'])) ?>" <?= ($_POST['var'][$pid] ?? '') === $v['name'] ? 'selected' : '' ?>><?= e($v['name']) ?></option><?php endforeach; ?></select><?php endif; ?>
          <?php if ($fixed): ?><span class="m">× <?= (int)$it['qty'] ?></span><?php else: ?><input class="q" type="number" name="qty[<?= $pid ?>]" min="0" max="999" value="<?= (int)$qv ?>" aria-label="<?= e(t('Quantity')) ?>"><?php endif; ?>
        </div></div>
    </div>
    <?php endforeach; ?>
    </div>
    <div class="bar"><span class="tot" id="tot"></span><button type="button" class="btn" id="buy"><?= t('Buy now') ?></button></div>
    <div id="co" <?= $err ? '' : 'hidden' ?>>
      <div class="g2"><label class="f"><span><?= t('Full name') ?></span><input name="cname" required value="<?= $posted('cname') ?>" autocomplete="name"></label>
        <label class="f"><span><?= t('Email') ?></span><input type="email" name="email" required value="<?= $posted('email') ?>" autocomplete="email"></label>
<?php if (!$allDigital): ?>
        <label class="f"><span><?= t('Phone') ?></span><input type="tel" name="phone" required value="<?= $posted('phone') ?>" autocomplete="tel"></label>
        <label class="f"><span><?= t('Delivery') ?></span><select name="delivery"><?php foreach ([N_('CDEK'), N_('OZON Shipping'), N_('Russian Post'), N_('Pickup')] as $d): ?><option value="<?= e($d) ?>" <?= ($_POST['delivery'] ?? '') === $d ? 'selected' : '' ?>><?= e(t($d)) ?></option><?php endforeach; ?></select></label><?php endif; ?></div>
<?php if (!$allDigital): ?>
      <label class="f"><span><?= t('Delivery address') ?></span><input name="address" required value="<?= $posted('address') ?>" autocomplete="street-address"></label><?php endif; ?>
      <label class="f"><span><?= t('Notes for the seller (optional)') ?></span><input name="notes" value="<?= $posted('notes') ?>"></label>
      <div style="margin-top:10px"><span class="m"><?= t('Payment') ?></span>
        <label class="rd"><input type="radio" name="pay" value="cod" <?= ($_POST['pay'] ?? 'cod') !== 'test' ? 'checked' : '' ?>> <?= $allDigital ? t('Pay the seller; key after confirmation') : t('On delivery') ?></label>
        <label class="rd"><input type="radio" name="pay" value="test" <?= ($_POST['pay'] ?? '') === 'test' ? 'checked' : '' ?>> <?= t('Test payment') ?> <span class="m"><?= t('(no real money)') ?></span></label>
        <div id="card" <?= ($_POST['pay'] ?? '') === 'test' ? '' : 'hidden' ?>><input name="card" value="<?= $posted('card', '4242 4242 4242 4242') ?>" inputmode="numeric" placeholder="<?= e(t('Test card number')) ?>"><div class="m" style="margin-top:4px"><?= t('Test card 4242 4242 4242 4242 succeeds.') ?></div></div></div>
      <div style="margin-top:14px"><button class="btn" style="width:100%" id="go"><?= t('Place order') ?></button></div>
    </div>
  </form>
<?php endif; ?>
  <div class="ft"><a href="<?= e($link) ?>" target="_blank" rel="noopener" title="<?= e(t('Open on basebase.ru')) ?>"><?= logo('') ?> basebase.ru</a><span><?= t('Buy right here · secure checkout') ?></span></div>
</div>
<script>
(function(){
  var f=document.getElementById('f');
  function fmt(n){return n.toLocaleString('ru-RU',{maximumFractionDigits:2})+' ₽'}
  function calc(){
    if(!f)return;var s=0,n=0;
    f.querySelectorAll('.it').forEach(function(r){
      var q=r.querySelector('.q'),v=r.querySelector('select.v'),p=parseFloat(r.dataset.price);
      if(v&&v.selectedOptions[0])p=parseFloat(v.selectedOptions[0].dataset.price)||p;
      var c=q?parseInt(q.value||0,10):parseInt((r.querySelector('.m')||{}).textContent.replace(/\D/g,'')||1,10);
      if(c>0){s+=p*c;n+=c}
      if(!q){var pr=r.querySelector('.pr');if(pr)pr.textContent=fmt(p*c)}
    });
    document.getElementById('tot').textContent=n?fmt(s):<?= json_encode(t('Choose quantity'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
    document.getElementById('buy').disabled=!n;
  }
  if(f){
    f.addEventListener('input',calc);f.addEventListener('change',calc);calc();
    document.getElementById('buy').onclick=function(){var c=document.getElementById('co');c.hidden=!c.hidden;if(!c.hidden)c.querySelector('input').focus();send()};
    f.querySelectorAll('input[name=pay]').forEach(function(r){r.addEventListener('change',function(){document.getElementById('card').hidden=f.querySelector('input[name=pay]:checked').value!=='test';send()})});
  }
  function send(){
    var h=document.getElementById('w').offsetHeight;
    document.documentElement.style.overflowY=window.innerHeight>=h-2?'hidden':'';   // the page has made the frame as tall as the block: no scrollbar; while it is shorter, the block scrolls
    try{parent.postMessage({bb:'h',h:h+4},'*')}catch(e){}
  }
  window.addEventListener('load',send);window.addEventListener('resize',send);
  window.addEventListener('message',function(e){if(e.data&&e.data.bb==='ping')send()});   // the page asks again if it was not listening yet
  [300,1000,2500].forEach(function(t){setTimeout(send,t)});
  if(window.ResizeObserver)new ResizeObserver(send).observe(document.getElementById('w'));
})();
</script>
</body></html>
