<?php
$per = 24;
$pg = max(1, (int)($_GET['page'] ?? 1));
$cat = 0; $catRow = null;
if (($seg[1] ?? '') !== '') {   // /products/cosmetics
    $catRow = row('SELECT * FROM categories WHERE slug = ? AND hidden = 0', [(string)$seg[1]]);
    if (!$catRow || isset($seg[2])) { http_response_code(404); layout(t('Not found'), fn() => print('<section class="wrap empty"><h2>' . t('Page not found') . '</h2><a class="btn dark" href="/products">' . t('Back to catalog') . '</a></section>')); exit; }
    $cat = (int)$catRow['id'];
    seo_redirect('/products/' . $catRow['slug'], ['cat']);
} elseif (!empty($_GET['cat'])) {   // the old /products?cat=3
    $old = row('SELECT slug FROM categories WHERE id = ?', [(int)$_GET['cat']]);
    seo_redirect($old ? '/products/' . $old['slug'] : '/products', ['cat']);
}
$qs = trim((string)($_GET['q'] ?? ''));
$sort = $_GET['sort'] ?? 'new';
$min = $_GET['min'] ?? ''; $max = $_GET['max'] ?? '';

$where = ["p.status='active'"]; $args = [];
if ($cat) { $where[] = '(p.category_id = ? OR p.category_id IN (SELECT id FROM categories WHERE parent_id = ?))'; array_push($args, $cat, $cat); }
if ($qs !== '') { $where[] = '(p.title LIKE ? OR p.short_desc LIKE ? OR p.sku LIKE ?)'; array_push($args, "%$qs%", "%$qs%", "%$qs%"); }
if ($min !== '') { $where[] = 'p.price >= ?'; $args[] = (float)$min; }
if ($max !== '') { $where[] = 'p.price <= ?'; $args[] = (float)$max; }
$w = implode(' AND ', $where);
$order = ['new' => 'p.id DESC', 'cheap' => 'p.price ASC', 'expensive' => 'p.price DESC', 'popular' => 'p.views DESC'][$sort] ?? 'p.id DESC';

$total = (int)val("SELECT COUNT(*) FROM products p WHERE $w", $args);
$items = rows("SELECT p.*, c.name cat_name FROM products p LEFT JOIN categories c ON c.id=p.category_id WHERE $w ORDER BY $order LIMIT $per OFFSET " . (($pg - 1) * $per), $args);
$tree = categories_tree();
$keep = array_filter(['q' => $qs, 'sort' => $sort, 'min' => $min, 'max' => $max]);
if ($qs !== '' || $min !== '' || $max !== '' || $sort !== 'new') $GLOBALS['seo'] = ['noindex' => true];   // filtered views are not pages of their own
else $GLOBALS['seo'] = ['canonical' => $catRow ? '/products/' . $catRow['slug'] : '/products'];

layout($catRow ? cat_label($catRow) : t('Products'), function () use ($items, $total, $tree, $cat, $qs, $sort, $min, $max, $pg, $per, $keep) { ?>
<div class="wrap">
  <div class="page-h"><div class="crumbs"><a href="/"><?= t('Home') ?></a> / <?= t('Products') ?></div><h1><?= t('Products') ?></h1></div>
  <div class="catalog">
    <aside class="filters">
      <form class="card" method="get">
        <h4><?= t('Search') ?></h4><input name="q" value="<?= e($qs) ?>" placeholder="<?= e(t('Name or SKU')) ?>" style="margin-bottom:14px">
        <h4><?= t('Price, ₽') ?></h4><div class="row" style="margin-bottom:14px"><input name="min" type="number" min="0" placeholder="<?= e(t('from')) ?>" value="<?= e($min) ?>"><input name="max" type="number" min="0" placeholder="<?= e(t('to')) ?>" value="<?= e($max) ?>"></div>
        <input type="hidden" name="sort" value="<?= e($sort) ?>">
        <button class="btn dark block"><?= t('Apply') ?></button>
      </form>
      <div class="card ftree"><h4><?= t('Categories') ?></h4>
        <a href="/products" class="<?= !$cat ? 'on' : '' ?>"><?= t('All') ?></a>
        <?php foreach ($tree as $c): $open = $cat === (int)$c['id'] || in_array($cat, array_column($c['children'], 'id')); ?>
          <a href="<?= e(category_url($c)) ?>" class="<?= $cat === (int)$c['id'] ? 'on' : '' ?>"><?= e(cat_label($c)) ?></a>
          <?php if ($open) foreach ($c['children'] as $s): ?><a class="sub <?= $cat === (int)$s['id'] ? 'on' : '' ?>" href="<?= e(category_url($s)) ?>"><?= e(cat_label($s)) ?></a><?php endforeach; ?>
        <?php endforeach; ?>
      </div>
    </aside>
    <section>
      <div class="toolbar">
        <span class="muted"><?= tn('{n} product', '{n} products', (int)$total) ?></span>
        <form method="get"><?php foreach (['q' => $qs, 'min' => $min, 'max' => $max] as $k => $v) if ($v !== '') echo '<input type="hidden" name="' . $k . '" value="' . e($v) . '">'; ?>
          <select name="sort" onchange="this.form.submit()" aria-label="<?= e(t('Sort')) ?>"><?php foreach (['new' => t('Newest'), 'popular' => t('Most viewed'), 'cheap' => t('Price: low to high'), 'expensive' => t('Price: high to low')] as $k => $l): ?><option value="<?= $k ?>" <?= $sort === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
        </form>
      </div>
      <?php if ($items): ?><div class="pgrid"><?php foreach ($items as $p) echo product_card($p); ?></div>
        <?= pager($total, $per, $pg, $keep) ?>
      <?php else: ?><div class="card empty"><h2><?= t('Nothing found') ?></h2><p><?= t('Try a different category or search term.') ?></p><a class="btn" href="/products"><?= t('Reset filters') ?></a></div><?php endif; ?>
    </section>
  </div>
</div>
<?php });
