<?php
$u = require_role('supplier', 'admin'); require_perm($u, 'products');
$vid = (int)$u['vid'];
$sub = $seg[2] ?? '';
$isAdmin = $u['role'] === 'admin';

/* ---------- list ---------- */
if ($sub === '') {
    if (is_post() && ($_POST['do'] ?? '') === 'delete') {
        csrf_check();
        $pid = (int)$_POST['id'];
        if (row('SELECT id FROM products WHERE id = ? AND is_digital = 1 AND (vendor_id = ? OR ?)', [$pid, $vid, $isAdmin ? 1 : 0])) {
            if (val('SELECT 1 FROM order_items WHERE product_id = ? LIMIT 1', [$pid])) { q("UPDATE products SET status='archived' WHERE id = ?", [$pid]); flash(t('Product has orders, so it was archived instead of deleted.'), 'warn'); }
            else {
                q('DELETE FROM license_activations WHERE license_id IN (SELECT id FROM license_keys WHERE product_id = ?)', [$pid]);
                q('DELETE FROM license_keys WHERE product_id = ?', [$pid]);
                q('DELETE FROM product_signing WHERE product_id = ?', [$pid]);
                q('DELETE FROM products WHERE id = ?', [$pid]); flash(t('Product deleted.'));
            }
        }
        redirect('/cabinet/digital');
    }
    $items = rows("SELECT p.*, (SELECT COUNT(*) FROM license_keys k WHERE k.product_id = p.id AND k.is_test = 0 AND k.issued_at IS NOT NULL) sold FROM products p WHERE p.is_digital = 1 AND p.status <> 'archived' AND (p.vendor_id = ? OR ?) ORDER BY p.id DESC", [$vid, $isAdmin ? 1 : 0]);
    layout(t('Digital Products'), function () use ($items) { ?>
    <div class="card-h"><div><h2 style="margin:0"><?= t('Digital Products') ?></h2><span class="muted"><?= tn('{n} product listed', '{n} products listed', count($items)) ?></span></div><a class="btn gold" style="flex:none" href="/cabinet/digital/new"><?= ico('plus', 16) ?> <?= t('Add new digital product') ?></a></div>
    <?php if ($items): ?><div class="mini-grid">
      <?php foreach ($items as $p): ?><article class="pcard"><a class="pcard-img" href="/product/<?= $p['id'] ?>"><?= pimg($p) ?></a>
        <div class="pcard-body"><a class="pcard-title" href="/product/<?= $p['id'] ?>"><?= e($p['title']) ?></a>
          <div class="row" style="gap:6px;flex:none;flex-wrap:nowrap"><?= badge($p['status']) ?><span class="muted sm"><?= tn('{n} key sold', '{n} keys sold', (int)$p['sold']) ?></span></div>
          <div class="pcard-foot"><div><div class="price"><?= money(eff_price($p)) ?> <span class="muted sm"><?= e(price_period($p)) ?></span></div><div class="muted sm"><?= $p['key_mode'] === 'pool' ? e(t('Keys left: {n}', ['n' => num($p['stock'])])) : e(t('Keys are generated at sale')) ?></div></div></div>
          <div class="row" style="gap:8px;margin-top:10px;flex-wrap:nowrap"><a class="btn sm block" href="/cabinet/digital/<?= $p['id'] ?>"><?= ico('edit', 14) ?> <?= t('Edit') ?></a>
            <form method="post" data-confirm="<?= e(t('Delete this product?')) ?>" style="flex:none"><?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="<?= $p['id'] ?>"><button class="btn sm danger"><?= ico('trash', 14) ?></button></form></div>
        </div></article><?php endforeach; ?></div>
    <?php else: ?><div class="card empty"><h2><?= t('No digital products yet') ?></h2><p><?= t('Sell your software: add a link to it and basebase gives each buyer a license key.') ?></p><a class="btn gold" href="/cabinet/digital/new"><?= t('Add new digital product') ?></a></div><?php endif; ?>
    <?php }, ['cabinet' => true]);
    exit;
}

/* ---------- add / edit ---------- */
$p = $sub === 'new' ? null : row('SELECT * FROM products WHERE id = ? AND is_digital = 1', [(int)$sub]);
if ($sub !== 'new' && (!$p || ((int)$p['vendor_id'] !== $vid && !$isAdmin))) { flash(t('Product not found.'), 'warn'); redirect('/cabinet/digital'); }

if (is_post()) {
    csrf_check();
    $do = $_POST['do'] ?? 'save';
    if ($p && $do !== 'save') {   // key tools
        $pid = (int)$p['id'];
        if ($do === 'import') flash(tn('{n} key added.', '{n} keys added.', license_import($pid, (string)($_POST['keys'] ?? ''))));
        elseif ($do === 'clear') { q("DELETE FROM license_keys WHERE product_id = ? AND source = 'pool' AND order_item_id IS NULL", [$pid]); flash(t('Unsold keys deleted.')); }
        elseif ($do === 'test') flash(t('Test key created: {key}', ['key' => license_new($pid, true, null, license_term($p))]));
        elseif ($do === 'expired') {
            $code = license_new($pid, true, null, license_term($p));
            q('UPDATE license_keys SET expires_at = ? WHERE product_id = ? AND code = ? AND expires_at IS NOT NULL', [date('Y-m-d H:i:s', time() - 86400), $pid, $code]);
            flash(t('Test key created: {key}', ['key' => $code]));
        }
        elseif ($do === 'reset') {
            $kid = (int)($_POST['key'] ?? 0);
            if (val('SELECT 1 FROM license_keys WHERE id = ? AND product_id = ?', [$kid, $pid])) { q('DELETE FROM license_activations WHERE license_id = ?', [$kid]); flash(t('The key can be activated on new computers again.')); }
        }
        digital_sync_stock($pid);
        redirect('/cabinet/digital/' . $pid);
    }
    $title = trim((string)($_POST['title'] ?? ''));
    $price = (float)str_replace(',', '.', (string)($_POST['price'] ?? 0));
    $status = in_array($_POST['status'] ?? '', ['active', 'draft'], true) ? $_POST['status'] : 'draft';
    $url = trim((string)($_POST['download_url'] ?? ''));
    $urlOk = $url !== '' && strlen($url) <= 1000 && filter_var($url, FILTER_VALIDATE_URL) && strtolower((string)parse_url($url, PHP_URL_SCHEME)) === 'https';
    if ($title === '' || $price <= 0) flash(t('Title and a price greater than zero are required.'), 'bad');
    elseif (($url !== '' && !$urlOk) || ($status === 'active' && !$urlOk)) flash(t('Add a download link that starts with https:// (a draft can be saved without it).'), 'bad');
    else {
        $promo = (float)str_replace(',', '.', (string)($_POST['promo_price'] ?? 0));
        $promo = ($promo > 0 && $promo < $price) ? $promo : null;
        $attrs = []; foreach ((array)($_POST['a_name'] ?? []) as $i => $n) { $n = trim($n); $vv = trim((string)($_POST['a_value'][$i] ?? '')); if ($n !== '' && $vv !== '') $attrs[] = ['section' => trim((string)($_POST['a_section'][$i] ?? '')), 'name' => $n, 'value' => $vv]; }
        $image = $p['image'] ?? null;
        if (!empty($_FILES['image']['name']) && ($up = save_upload($_FILES['image']))) $image = $up;
        $gallery = json_decode($p['gallery'] ?? '[]', true) ?: [];
        foreach ((array)($_POST['remove_g'] ?? []) as $rg) $gallery = array_values(array_diff($gallery, [$rg]));
        $gallery = array_slice([...$gallery, ...save_uploads('gallery')], 0, 8);
        $data = [$title, mb_substr(trim((string)($_POST['short_desc'] ?? '')), 0, 500), trim((string)($_POST['description'] ?? '')), $price, $promo,
            (int)($_POST['category_id'] ?? 0) ?: null, trim((string)($_POST['sku'] ?? '')) ?: null, $status, $image,
            json_encode($gallery), json_encode($attrs, JSON_UNESCAPED_UNICODE), $url !== '' ? $url : null,
            ($_POST['key_mode'] ?? '') === 'pool' ? 'pool' : 'auto', max(1, min(100, (int)($_POST['max_devices'] ?? 2))),
            isset(LICENSE_TERMS[$_POST['license_term'] ?? '']) ? $_POST['license_term'] : 'once'];
        if ($p) { q('UPDATE products SET title=?, short_desc=?, description=?, price=?, promo_price=?, category_id=?, sku=?, status=?, image=?, gallery=?, attrs=?, download_url=?, key_mode=?, max_devices=?, license_term=? WHERE id=?', [...$data, $p['id']]); $pid = (int)$p['id']; }
        else { q('INSERT INTO products (title, short_desc, description, price, promo_price, category_id, sku, status, image, gallery, attrs, download_url, key_mode, max_devices, license_term, vendor_id, is_digital, stock) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,0)', [...$data, $vid]); $pid = (int)db()->lastInsertId(); }
        vendor_enforce_hidden($vid, $pid);
        product_signing($pid);
        digital_sync_stock($pid);
        flash($p ? t('Product saved.') : t('Product added.'));
        redirect('/cabinet/digital/' . $pid);
    }
}

$vals = $p ?? ['title' => '', 'short_desc' => '', 'description' => '', 'price' => '', 'promo_price' => '', 'category_id' => digital_category_id(), 'sku' => '', 'status' => 'draft', 'image' => '', 'gallery' => '[]', 'attrs' => '[]', 'download_url' => '', 'key_mode' => 'auto', 'max_devices' => 2, 'license_term' => 'once'];
$vals = array_merge($vals, array_intersect_key($_POST, $vals));
$attrs = json_decode($p['attrs'] ?? '[]', true) ?: []; $gallery = json_decode($p['gallery'] ?? '[]', true) ?: [];
$tree = categories_tree(false, (int)$vals['category_id']);
$keys = $p ? rows('SELECT k.*, (SELECT COUNT(*) FROM license_activations a WHERE a.license_id = k.id) used FROM license_keys k WHERE k.product_id = ? ORDER BY CASE WHEN k.issued_at IS NULL THEN 1 ELSE 0 END, k.issued_at DESC, k.id DESC LIMIT 200', [$p['id']]) : [];

layout($p ? t('Edit digital product') : t('Add new digital product'), function () use ($p, $vals, $tree, $attrs, $gallery, $keys) { ?>
<div class="card-h"><div><div class="crumbs" style="margin:0"><a href="/cabinet/digital"><?= t('Digital Products') ?></a> /</div><h2 style="margin:0"><?= $p ? t('Edit digital product') : t('Add new digital product') ?></h2></div></div>
<form method="post" enctype="multipart/form-data" class="dash-grid"><?= csrf_field() ?><input type="hidden" name="do" value="save">
  <section class="card span-8">
    <?= field(t('Product name'), 'title', $vals['title'], 'text', 'required maxlength="255"') ?>
    <?= field(t('Short description'), 'short_desc', $vals['short_desc'], 'text', 'maxlength="500"') ?>
    <label class="fld"><span><?= t('Description') ?></span><textarea name="description" rows="6"><?= e($vals['description']) ?></textarea></label>
    <div class="grid2">
      <label class="fld"><span><?= t('Category') ?></span><select name="category_id"><option value="">— <?= t('choose') ?> —</option>
        <?php foreach ($tree as $c): ?><optgroup label="<?= e(cat_label($c)) ?>"><option value="<?= $c['id'] ?>" <?= (int)$vals['category_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e(t('{name} (general)', ['name' => cat_label($c)])) ?></option><?php foreach ($c['children'] as $s): ?><option value="<?= $s['id'] ?>" <?= (int)$vals['category_id'] === (int)$s['id'] ? 'selected' : '' ?>><?= e(cat_label($s)) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></label>
      <?= field(t('SKU'), 'sku', $vals['sku']) ?>
    </div>
    <?= field(t('Download link to your software'), 'download_url', $vals['download_url'], 'url', 'maxlength="1000" placeholder="https://"') ?>
    <p class="muted sm" style="margin-top:-8px"><?= t('Files are not uploaded to basebase. Host your program yourself; only buyers see this link.') ?></p>

    <h3 style="margin-top:22px"><?= t('Specifications') ?></h3><p class="muted sm"><?= t('Section, field name and value — shown on the product page.') ?></p>
    <div data-repeat><div class="ed-rep"><?php foreach ($attrs as $a): ?><div class="rep-row"><input name="a_section[]" value="<?= e($a['section']) ?>" placeholder="<?= e(t('Section')) ?>"><input name="a_name[]" value="<?= e($a['name']) ?>" placeholder="<?= e(t('Field name')) ?>"><input name="a_value[]" value="<?= e($a['value']) ?>" placeholder="<?= e(t('Value')) ?>"><button type="button" class="icon-btn" data-del><?= ico('x', 16) ?></button></div><?php endforeach; ?></div>
      <template><div class="rep-row"><input name="a_section[]" placeholder="<?= e(t('Section')) ?>"><input name="a_name[]" placeholder="<?= e(t('Field name')) ?>"><input name="a_value[]" placeholder="<?= e(t('Value')) ?>"><button type="button" class="icon-btn" data-del><?= ico('x', 16) ?></button></div></template>
      <button type="button" class="btn sm" data-add style="margin-top:8px"><?= ico('plus', 14) ?> <?= t('Add field') ?></button></div>
  </section>

  <section class="span-4" style="display:grid;gap:22px;align-content:start">
    <div class="card"><h3><?= t('Price') ?></h3>
      <?= field(t('Public Price, ₽ (shown to customers)'), 'price', $vals['price'], 'number', 'step="0.01" min="0" required id="f-price"') ?>
      <?= field(t('Selling Price, ₽ (you receive)'), 'promo_price', $vals['promo_price'], 'number', 'step="0.01" min="0" id="f-promo"') ?>
      <div class="notice sm" id="split" data-pct="<?= e(platform_pct()) ?>" style="margin:-4px 0 14px"><?= th('Customers only see the Public Price. The difference between the Public Price and the Selling Price is the Profit: it goes to the blogger who sold the product, minus the platform commission ({pct}%), Goodwill and Support. Without a blogger you keep it.', ['pct' => rtrim(rtrim(number_format(platform_pct(), 2), '0'), '.')]) ?><div id="split-out" style="margin-top:6px;font-weight:600"></div></div>
      <label class="fld"><span><?= t('Status') ?></span><select name="status"><option value="active" <?= $vals['status'] === 'active' ? 'selected' : '' ?>><?= t('Active — visible in catalog') ?></option><option value="draft" <?= $vals['status'] === 'draft' ? 'selected' : '' ?>><?= t('Draft — hidden') ?></option></select></label>
    </div>
    <div class="card"><h3><?= t('License keys') ?></h3>
      <label class="fld"><span><?= t('Payment type') ?></span><select name="license_term">
        <?php foreach (['once' => t('One-time payment'), 'month' => t('Subscription: every month'), 'year' => t('Subscription: every year')] as $tk => $tl): ?><option value="<?= $tk ?>" <?= $vals['license_term'] === $tk ? 'selected' : '' ?>><?= e($tl) ?></option><?php endforeach; ?></select></label>
      <p class="muted sm" style="margin-top:-8px"><?= t('For a subscription the price is for one period. The buyer renews with the same key; nothing is charged automatically.') ?></p>
      <label class="fld"><span><?= t('Where keys come from') ?></span><select name="key_mode"><option value="auto" <?= $vals['key_mode'] !== 'pool' ? 'selected' : '' ?>><?= t('basebase creates a new key for each sale') ?></option><option value="pool" <?= $vals['key_mode'] === 'pool' ? 'selected' : '' ?>><?= t('I import my own keys') ?></option></select></label>
      <?= field(t('Computers per key (activation)'), 'max_devices', $vals['max_devices'], 'number', 'min="1" max="100"') ?>
    </div>
    <div class="card"><h3><?= t('Images') ?></h3>
      <label class="fld"><span><?= t('Main image') ?></span><input type="file" name="image" accept="image/*" data-preview="#pv-main"></label><div class="upl" id="pv-main"><?php if ($vals['image']): ?><img src="<?= e($vals['image']) ?>" alt=""><?php endif; ?></div>
      <label class="fld" style="margin-top:14px"><span><?= t('Gallery (up to 8)') ?></span><input type="file" name="gallery[]" accept="image/*" multiple data-preview="#pv-gal"></label><div class="upl" id="pv-gal"></div>
      <?php if ($gallery): ?><div class="upl"><?php foreach ($gallery as $g): ?><label style="text-align:center;font-size:11px"><img src="<?= e($g) ?>" alt=""><input type="checkbox" name="remove_g[]" value="<?= e($g) ?>"> <?= t('remove') ?></label><?php endforeach; ?></div><?php endif; ?>
      <p class="muted sm"><?= t('JPG, PNG, WebP or GIF, up to 5 MB each.') ?></p></div>
    <button class="btn gold lg block"><?= t('Save product') ?></button>
  </section>
</form>

<?php if ($p): $prompt = license_ai_prompt((int)$p['id']); ?>
<div class="dash-grid" style="margin-top:22px">
  <section class="card span-12">
    <div class="card-h"><h3><?= t('Instructions for your AI') ?></h3><button type="button" class="btn gold" data-copy="<?= e($prompt) ?>"><?= ico('code', 16) ?> <?= t('Copy instructions for your AI') ?></button></div>
    <p class="muted sm"><?= t('Paste them into your AI coder so your program can check the keys sold here.') ?></p>
    <textarea readonly rows="8" style="width:100%;font:12px/1.5 ui-monospace,Consolas,monospace"><?= e($prompt) ?></textarea>
  </section>
  <section class="card span-12">
    <div class="card-h"><h3><?= t('Keys') ?></h3><div class="row" style="flex:none;gap:8px"><form method="post" style="flex:none"><?= csrf_field() ?><input type="hidden" name="do" value="test"><button class="btn"><?= t('Create a test key') ?></button></form>
      <?php if (license_term($p) !== 'once'): ?><form method="post" style="flex:none"><?= csrf_field() ?><input type="hidden" name="do" value="expired"><button class="btn"><?= t('Create an expired test key') ?></button></form><?php endif; ?></div></div>
    <?php if ($p['key_mode'] === 'pool'): ?>
      <p class="muted sm"><?= e(t('Keys left: {n}', ['n' => num($p['stock'])])) ?></p>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="do" value="import">
        <label class="fld"><span><?= t('Add your keys, one per line') ?></span><textarea name="keys" rows="5" required></textarea></label>
        <button class="btn dark"><?= t('Import keys') ?></button></form>
      <form method="post" data-confirm="<?= e(t('Delete all unsold keys?')) ?>" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="do" value="clear"><button class="btn sm danger"><?= t('Delete unsold keys') ?></button></form>
    <?php endif; ?>
    <?php if ($keys): ?><div class="scroll" style="margin-top:14px"><table class="tbl"><thead><tr><th><?= t('Key') ?></th><th><?= t('State') ?></th><th><?= t('Valid until') ?></th><th><?= t('Computers') ?></th><th></th></tr></thead><tbody>
      <?php foreach ($keys as $k): ?><tr>
        <td><code><?= e($k['code']) ?></code></td>
        <td><?= e($k['revoked'] ? t('Cancelled') : ($k['is_test'] ? t('Test') : ($k['issued_at'] ? t('Sold') : t('Not sold yet')))) ?></td>
        <td><?= $k['expires_at'] ? e(license_date($k['expires_at'])) : '—' ?></td>
        <td><?= (int)$k['used'] ?> / <?= (int)$p['max_devices'] ?></td>
        <td class="right"><?php if ($k['used']): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="do" value="reset"><input type="hidden" name="key" value="<?= $k['id'] ?>"><button class="btn sm"><?= t('Reset computers') ?></button></form><?php endif; ?></td>
      </tr><?php endforeach; ?></tbody></table></div>
    <?php else: ?><p class="muted"><?= t('No keys yet.') ?></p><?php endif; ?>
  </section>
</div>
<?php endif; ?>
<?php }, ['cabinet' => true]);
