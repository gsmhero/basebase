<?php
$u = require_role('supplier', 'admin'); require_perm($u, 'products');
$vid = (int)$u['vid'];
$sub = $seg[2] ?? '';
$tree = categories_tree();

/* ---------- list ---------- */
if ($sub === '') {
    if (is_post() && ($_POST['do'] ?? '') === 'delete') {
        csrf_check();
        $pid = (int)$_POST['id'];
        $own = row('SELECT * FROM products WHERE id = ? AND (vendor_id = ? OR ?)', [$pid, $vid, $u['role'] === 'admin' ? 1 : 0]);
        if ($own) {
            if (val('SELECT 1 FROM order_items WHERE product_id = ? LIMIT 1', [$pid])) { q("UPDATE products SET status='archived' WHERE id = ?", [$pid]); flash(t('Product has orders, so it was archived instead of deleted.'), 'warn'); }
            else { q('DELETE FROM products WHERE id = ?', [$pid]); flash(t('Product deleted.')); }
        }
        redirect('/cabinet/products');
    }
    $items = rows("SELECT p.*, c.name cat_name, (SELECT COUNT(*) FROM collection_items ci WHERE ci.product_id = p.id) collectors FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.status <> 'archived' AND p.is_digital = 0 AND (p.vendor_id = ? OR ?) ORDER BY p.id DESC", [$vid, $u['role'] === 'admin' ? 1 : 0]);
    // choices for the filter bar: only what the listed products actually have
    $cats = []; $statuses = [];
    foreach ($items as $p) {
        if ($p['cat_name'] !== null && $p['cat_name'] !== '') $cats[(int)$p['category_id']] = category_label((int)$p['category_id'], $p['cat_name']);
        $statuses[$p['status']] = status_label($p['status']);
    }
    asort($cats);
    layout(t('My products'), function () use ($items, $cats, $statuses) { ?>    <div class="card-h"><div><h2 style="margin:0"><?= t('My products') ?></h2><span class="muted"><?= tn('{n} product listed', '{n} products listed', count($items)) ?></span></div><div class="row" style="gap:12px;flex:none;flex-wrap:nowrap"><a class="btn gold" href="/cabinet/import"><?= ico('upload', 16) ?> <?= t('Import') ?></a><a class="btn gold" href="/cabinet/products/new"><?= ico('plus', 16) ?> <?= t('Add product') ?></a></div></div>
    <?php if ($items): ?><div data-plist>
    <div class="plist-bar" hidden>
      <div class="plist-filters">
        <label><span><?= t('Search product') ?></span><input type="search" data-q autocomplete="off"></label>
        <label><span><?= t('Category') ?></span><select data-cat><option value=""><?= t('Select') ?></option><?php foreach ($cats as $id => $name): ?><option value="<?= $id ?>"><?= e($name) ?></option><?php endforeach; ?></select></label>
        <label><span><?= t('Status') ?></span><select data-status><option value=""><?= t('Select') ?></option><?php foreach ($statuses as $key => $name): ?><option value="<?= e($key) ?>"><?= e($name) ?></option><?php endforeach; ?></select></label>
      </div>
      <div class="plist-view">
        <button type="button" data-view="cards" title="<?= e(t('Card view')) ?>" aria-label="<?= e(t('Card view')) ?>" aria-pressed="true"><?= ico('grid', 22) ?></button>
        <button type="button" data-view="list" title="<?= e(t('List view')) ?>" aria-label="<?= e(t('List view')) ?>" aria-pressed="false"><?= ico('list', 22) ?></button>
      </div>
    </div>
    <p class="card empty" data-none hidden><?= t('Nothing found') ?></p>
    <div class="mini-grid" data-items>
      <?php foreach ($items as $p): ?><article class="pcard" data-text="<?= e($p['title'] . ' ' . $p['sku']) ?>" data-cat="<?= (int)$p['category_id'] ?>" data-status="<?= e($p['status']) ?>"><a class="pcard-img" href="/product/<?= $p['id'] ?>"><?= pimg($p) ?></a>
        <div class="pcard-body"><a class="pcard-title" href="/product/<?= $p['id'] ?>"><?= e($p['title']) ?></a>
          <div class="row" style="gap:6px;flex:none;flex-wrap:nowrap"><?= badge($p['status']) ?><span class="muted sm"><?= tn('{n} collector', '{n} collectors', (int)$p['collectors']) ?></span></div>
          <div class="pcard-foot"><div><div class="price"><?= money(eff_price($p)) ?></div><div class="muted sm"><?= e(t('Stock: {n}', ['n' => num($p['stock'])])) ?><?= (float)$p['promo_price'] > 0 ? ' · ' . e(t('You get {price}', ['price' => money($p['promo_price'])])) : '' ?></div></div></div>
          <div class="row" style="gap:8px;margin-top:10px;flex-wrap:nowrap"><a class="btn sm block" href="/cabinet/products/<?= $p['id'] ?>"><?= ico('edit', 14) ?> <?= t('Edit') ?></a>
            <form method="post" data-confirm="<?= e(t('Delete this product?')) ?>" style="flex:none"><?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="<?= $p['id'] ?>"><button class="btn sm danger"><?= ico('trash', 14) ?></button></form></div>
        </div></article><?php endforeach; ?></div></div>
    <?php else: ?><div class="card empty"><h2><?= t('No products yet') ?></h2><p><?= t('Add your first product — resellers will start collecting it.') ?></p><a class="btn gold" href="/cabinet/products/new"><?= t('Add product') ?></a></div><?php endif; ?>
    <?php }, ['cabinet' => true]);
    exit;
}

/* ---------- add / edit ---------- */
$p = $sub === 'new' ? null : row('SELECT * FROM products WHERE id = ?', [(int)$sub]);
if ($sub !== 'new' && (!$p || ((int)$p['vendor_id'] !== $vid && $u['role'] !== 'admin'))) { flash(t('Product not found.'), 'warn'); redirect('/cabinet/products'); }
if ($p && !empty($p['is_digital'])) redirect('/cabinet/digital/' . (int)$p['id']);

if (is_post()) {
    csrf_check();
    $title = trim((string)($_POST['title'] ?? ''));
    $price = (float)str_replace(',', '.', (string)($_POST['price'] ?? 0));
    if ($title === '' || $price <= 0) { flash(t('Title and a price greater than zero are required.'), 'bad'); }
    else {
        $promo = (float)str_replace(',', '.', (string)($_POST['promo_price'] ?? 0));
        $promo = ($promo > 0 && $promo < $price) ? $promo : null;
        [$gw, $sp, $spUser, $spTitle, $spDesc, $splitErr] = profit_split_input($_POST, (int)$u['id'], $p);
        $attrs = []; foreach ((array)($_POST['a_name'] ?? []) as $i => $n) { $n = trim($n); $vv = trim((string)($_POST['a_value'][$i] ?? '')); if ($n !== '' && $vv !== '') $attrs[] = ['section' => trim((string)($_POST['a_section'][$i] ?? '')), 'name' => $n, 'value' => $vv]; }
        $variants = []; foreach ((array)($_POST['v_name'] ?? []) as $i => $n) { $n = trim($n); if ($n !== '') $variants[] = ['name' => $n, 'price' => (float)str_replace(',', '.', (string)($_POST['v_price'][$i] ?? 0)), 'stock' => max(0, (int)($_POST['v_stock'][$i] ?? 0))]; }
        $stock = $variants ? array_sum(array_column($variants, 'stock')) : max(0, (int)($_POST['stock'] ?? 0));
        $image = $p['image'] ?? null;
        if (!empty($_FILES['image']['name']) && ($up = save_upload($_FILES['image']))) $image = $up;
        $gallery = json_decode($p['gallery'] ?? '[]', true) ?: [];
        foreach ((array)($_POST['remove_g'] ?? []) as $rg) $gallery = array_values(array_diff($gallery, [$rg]));
        $gallery = array_slice([...$gallery, ...save_uploads('gallery')], 0, 8);
        $data = [$title, mb_substr(trim((string)($_POST['short_desc'] ?? '')), 0, 500), trim((string)($_POST['description'] ?? '')), $price, $promo,
            $stock, (float)($p['reseller_pct'] ?? 15), (int)($_POST['category_id'] ?? 0) ?: null, trim((string)($_POST['sku'] ?? '')) ?: null,
            in_array($_POST['status'] ?? '', ['active', 'draft'], true) ? $_POST['status'] : 'active', $image,
            json_encode($gallery), json_encode($attrs, JSON_UNESCAPED_UNICODE), $variants ? json_encode($variants, JSON_UNESCAPED_UNICODE) : null];
        $data[6] = max(0, min(70, $data[6]));
        $split = [$gw, $sp, $spUser, $spTitle, $spDesc];
        if ($splitErr) flash($splitErr, 'bad');
        else {
        if ($p) { q('UPDATE products SET title=?, short_desc=?, description=?, price=?, promo_price=?, stock=?, reseller_pct=?, category_id=?, sku=?, status=?, image=?, gallery=?, attrs=?, variants=?, goodwill_pct=?, support_pct=?, support_user=?, support_title=?, support_desc=? WHERE id=?', [...$data, ...$split, $p['id']]); $pid = (int)$p['id']; }
        else { q('INSERT INTO products (title, short_desc, description, price, promo_price, stock, reseller_pct, category_id, sku, status, image, gallery, attrs, variants, goodwill_pct, support_pct, support_user, support_title, support_desc, vendor_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [...$data, ...$split, $vid]); $pid = (int)db()->lastInsertId(); }
        vendor_enforce_hidden($vid, $pid);
        flash($p ? t('Product saved.') : t('Product added.'));
        redirect('/product/' . $pid);
        }
    }
}

$vals = $p ?? ['title' => '', 'short_desc' => '', 'description' => '', 'price' => '', 'promo_price' => '', 'stock' => 0, 'reseller_pct' => 15, 'category_id' => 0, 'sku' => '', 'status' => 'active', 'image' => '', 'gallery' => '[]', 'attrs' => '[]', 'variants' => '[]', 'goodwill_pct' => 0, 'support_pct' => 0, 'support_user' => '', 'support_title' => '', 'support_desc' => ''];
$vals = array_merge($vals, array_intersect_key($_POST, $vals));
$tree = categories_tree(false, (int)$vals['category_id']);   // a hidden category stays selectable on the product that has it
$attrs = json_decode($p['attrs'] ?? '[]', true) ?: []; $variants = json_decode($p['variants'] ?? '[]', true) ?: []; $gallery = json_decode($p['gallery'] ?? '[]', true) ?: [];

layout($p ? t('Edit product') : t('Add product'), function () use ($u, $p, $vals, $tree, $attrs, $variants, $gallery) { ?>
<div class="card-h"><div><div class="crumbs" style="margin:0"><a href="/cabinet/products"><?= t('My products') ?></a> /</div><h2 style="margin:0"><?= $p ? t('Edit product') : t('Add product') ?></h2></div></div>
<form method="post" enctype="multipart/form-data" class="dash-grid"><?= csrf_field() ?>
  <section class="card span-8">
    <?= field(t('Product name'), 'title', $vals['title'], 'text', 'required maxlength="255"') ?>
    <?= field(t('Short description'), 'short_desc', $vals['short_desc'], 'text', 'maxlength="500"') ?>
    <label class="fld"><span><?= t('Description') ?></span><textarea name="description" rows="6"><?= e($vals['description']) ?></textarea></label>
    <div class="grid2">
      <label class="fld"><span><?= t('Category') ?></span><select name="category_id"><option value="">— <?= t('choose') ?> —</option>
        <?php foreach ($tree as $c): if ((int)$c['id'] === digital_category_id()) continue; ?><optgroup label="<?= e(cat_label($c)) ?>"><option value="<?= $c['id'] ?>" <?= (int)$vals['category_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e(t('{name} (general)', ['name' => cat_label($c)])) ?></option><?php foreach ($c['children'] as $s): ?><option value="<?= $s['id'] ?>" <?= (int)$vals['category_id'] === (int)$s['id'] ? 'selected' : '' ?>><?= e(cat_label($s)) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></label>
      <?= field(t('SKU'), 'sku', $vals['sku']) ?>
    </div>

    <h3 style="margin-top:8px"><?= t('Options (variable product)') ?></h3><p class="muted sm"><?= t('Leave empty for a simple product. With options, stock is counted per option.') ?></p>
    <div data-repeat><div class="ed-rep"><?php foreach ($variants as $v): ?><div class="rep-row"><input name="v_name[]" value="<?= e($v['name']) ?>" placeholder="<?= e(t('Option, e.g. Size M')) ?>"><input name="v_price[]" type="number" step="0.01" value="<?= e($v['price']) ?>" placeholder="<?= e(t('Own price (optional)')) ?>"><input name="v_stock[]" type="number" value="<?= e($v['stock']) ?>" placeholder="<?= e(t('Stock')) ?>"><button type="button" class="icon-btn" data-del><?= ico('x', 16) ?></button></div><?php endforeach; ?></div>
      <template><div class="rep-row"><input name="v_name[]" placeholder="<?= e(t('Option, e.g. Size M')) ?>"><input name="v_price[]" type="number" step="0.01" placeholder="<?= e(t('Own price (optional)')) ?>"><input name="v_stock[]" type="number" placeholder="<?= e(t('Stock')) ?>"><button type="button" class="icon-btn" data-del><?= ico('x', 16) ?></button></div></template>
      <button type="button" class="btn sm" data-add style="margin-top:8px"><?= ico('plus', 14) ?> <?= t('Add option') ?></button></div>

    <h3 style="margin-top:26px"><?= t('Specifications') ?></h3><p class="muted sm"><?= t('Section, field name and value — shown on the product page.') ?></p>
    <div data-repeat><div class="ed-rep"><?php foreach ($attrs as $a): ?><div class="rep-row"><input name="a_section[]" value="<?= e($a['section']) ?>" placeholder="<?= e(t('Section')) ?>"><input name="a_name[]" value="<?= e($a['name']) ?>" placeholder="<?= e(t('Field name')) ?>"><input name="a_value[]" value="<?= e($a['value']) ?>" placeholder="<?= e(t('Value')) ?>"><button type="button" class="icon-btn" data-del><?= ico('x', 16) ?></button></div><?php endforeach; ?></div>
      <template><div class="rep-row"><input name="a_section[]" placeholder="<?= e(t('Section')) ?>"><input name="a_name[]" placeholder="<?= e(t('Field name')) ?>"><input name="a_value[]" placeholder="<?= e(t('Value')) ?>"><button type="button" class="icon-btn" data-del><?= ico('x', 16) ?></button></div></template>
      <button type="button" class="btn sm" data-add style="margin-top:8px"><?= ico('plus', 14) ?> <?= t('Add field') ?></button></div>
  </section>

  <section class="span-4" style="display:grid;gap:22px;align-content:start">
    <div class="card"><h3><?= t('Pricing &amp; stock') ?></h3>
      <?= field(t('Public Price, ₽ (shown to customers)'), 'price', $vals['price'], 'number', 'step="0.01" min="0" required id="f-price"') ?>
      <?= field(t('Selling Price, ₽ (you receive)'), 'promo_price', $vals['promo_price'], 'number', 'step="0.01" min="0" id="f-promo"') ?>
      <div class="notice sm" id="split" data-pct="<?= e(platform_pct()) ?>" style="margin:-4px 0 14px"><?= th('Customers only see the Public Price. The difference between the Public Price and the Selling Price is the Profit: it goes to the blogger who sold the product, minus the platform commission ({pct}%), Goodwill and Support. Without a blogger you keep it.', ['pct' => rtrim(rtrim(number_format(platform_pct(), 2), '0'), '.')]) ?><div id="split-out" style="margin-top:6px;font-weight:600"></div></div>
      <?php profit_split_fields($vals, (int)$u['id']); ?>
      <?= field(t('Stock, pc (simple product)'), 'stock', $vals['stock'], 'number', 'min="0"') ?>
      <label class="fld"><span><?= t('Status') ?></span><select name="status"><option value="active" <?= $vals['status'] === 'active' ? 'selected' : '' ?>><?= t('Active — visible in catalog') ?></option><option value="draft" <?= $vals['status'] === 'draft' ? 'selected' : '' ?>><?= t('Draft — hidden') ?></option></select></label>
    </div>
    <div class="card"><h3><?= t('Images') ?></h3>
      <label class="fld"><span><?= t('Main image') ?></span><input type="file" name="image" accept="image/*" data-preview="#pv-main"></label><div class="upl" id="pv-main"><?php if ($vals['image']): ?><img src="<?= e($vals['image']) ?>" alt=""><?php endif; ?></div>
      <label class="fld" style="margin-top:14px"><span><?= t('Gallery (up to 8)') ?></span><input type="file" name="gallery[]" accept="image/*" multiple data-preview="#pv-gal"></label><div class="upl" id="pv-gal"></div>
      <?php if ($gallery): ?><div class="upl"><?php foreach ($gallery as $g): ?><label style="text-align:center;font-size:11px"><img src="<?= e($g) ?>" alt=""><input type="checkbox" name="remove_g[]" value="<?= e($g) ?>"> <?= t('remove') ?></label><?php endforeach; ?></div><?php endif; ?>
      <p class="muted sm"><?= t('JPG, PNG, WebP or GIF, up to 5 MB each.') ?></p></div>
    <button class="btn gold lg block"><?= $p ? t('Save product') : t('Publish product') ?></button>
  </section>
</form>
<?php }, ['cabinet' => true]);
