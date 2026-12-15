<?php
$key = (string)($seg[1] ?? '');
$v = row('SELECT v.*, u.name, u.role FROM vendors v JOIN users u ON u.id = v.user_id WHERE v.slug = ? OR v.id = ?', [$key, (int)$key]);
if (!$v) { http_response_code(404); layout(t('Shop not found'), fn() => print('<section class="wrap empty"><h2>' . t('Shop not found') . '</h2><a class="btn dark" href="/blogs">' . t('All shops') . '</a></section>')); exit; }
$u = me();
$mine = $u && (int)$u['vid'] === (int)$v['id'];
if (!empty($v['hidden']) && !$mine && ($u['role'] ?? '') !== 'admin') { http_response_code(404); layout(t('Shop not found'), fn() => print('<section class="wrap empty"><h2>' . t('Shop not found') . '</h2><a class="btn dark" href="/blogs">' . t('All shops') . '</a></section>')); exit; }
if (!empty($v['hidden'])) $GLOBALS['seo'] = ['noindex' => true];
$group = trim((string)($_GET['group'] ?? ''));
$pg = max(1, (int)($_GET['page'] ?? 1)); $per = 24;
$cat = (int)($_GET['cat'] ?? 0);
$qs = trim((string)($_GET['q'] ?? ''));
$min = trim((string)($_GET['min'] ?? '')); $max = trim((string)($_GET['max'] ?? ''));

// everything the shop sells: collected products and its own ones
$mineSql = '(p.id IN (SELECT product_id FROM collection_items WHERE vendor_id = ?) OR p.vendor_id = ?)';
$allCount = (int)val("SELECT COUNT(*) FROM products p WHERE p.status='active' AND $mineSql", [$v['id'], $v['id']]);
$where = ["p.status='active'"]; $args = [];
if ($group !== '') { $where[] = 'p.id IN (SELECT product_id FROM collection_items WHERE vendor_id = ? AND grp = ?)'; array_push($args, $v['id'], $group); }
else { $where[] = $mineSql; array_push($args, $v['id'], $v['id']); }
if ($cat) { $where[] = '(p.category_id = ? OR p.category_id IN (SELECT id FROM categories WHERE parent_id = ?))'; array_push($args, $cat, $cat); }
if ($qs !== '') { $where[] = '(p.title LIKE ? OR p.short_desc LIKE ? OR p.sku LIKE ?)'; array_push($args, "%$qs%", "%$qs%", "%$qs%"); }
if ($min !== '') { $where[] = 'p.price >= ?'; $args[] = (float)$min; }
if ($max !== '') { $where[] = 'p.price <= ?'; $args[] = (float)$max; }
$w = implode(' AND ', $where);
$total = (int)val("SELECT COUNT(*) FROM products p WHERE $w", $args);
$items = rows("SELECT p.*, c.name cat_name FROM products p LEFT JOIN categories c ON c.id=p.category_id WHERE $w ORDER BY p.id DESC LIMIT $per OFFSET " . (($pg - 1) * $per), $args);
$tree = categories_tree();
$groups = rows("SELECT grp, COUNT(*) n FROM collection_items WHERE vendor_id = ? AND grp <> '' GROUP BY grp ORDER BY grp", [$v['id']]);
$sets = rows('SELECT s.*, (SELECT COUNT(*) FROM set_items WHERE set_id = s.id) n, ' . SET_SUM_SQL . ' AS sum FROM product_sets s WHERE vendor_id = ? ORDER BY id DESC', [$v['id']]);
$posts = rows("SELECT po.*, (SELECT COUNT(*) FROM post_items WHERE post_id = po.id) n FROM posts po WHERE po.vendor_id = ? AND po.status = 'published' ORDER BY po.id DESC LIMIT 6", [$v['id']]);
$postCount = (int)val("SELECT COUNT(*) FROM posts WHERE vendor_id = ? AND status = 'published'", [$v['id']]);
$soc = json_decode($v['socials'] ?? '{}', true) ?: [];
$followers = 0; foreach ($soc as $s) $followers += (int)($s['followers'] ?? 0);
$tab = (string)($_GET['tab'] ?? '');
if (!in_array($tab, ['posts', 'products', 'sets'], true)) $tab = array_intersect_key($_GET, array_flip(['q', 'min', 'max', 'cat', 'group', 'page'])) || !$postCount ? 'products' : 'posts';
$keep = array_filter(['tab' => 'products', 'q' => $qs, 'min' => $min, 'max' => $max, 'cat' => $cat ?: '', 'group' => $group], fn($x) => $x !== '');

layout($v['shop_name'], function () use ($v, $posts, $postCount, $items, $total, $allCount, $groups, $sets, $soc, $followers, $mine, $group, $pg, $per, $tab, $tree, $cat, $qs, $min, $max, $keep) {
    $base = '/shop/' . $v['slug'];
    $link = fn(array $change) => $base . '?' . http_build_query(array_filter($change + $keep, fn($x) => $x !== '' && $x !== null)); ?>
<div class="wrap">
  <section class="shop-hero">
    <?= av_html($v['shop_name'], $v['avatar'] ?? '', 'av lg') ?>
    <div style="position:relative;z-index:1">
      <h1><?= e($v['shop_name']) ?></h1>
      <div class="chips"><?php if ($v['blogging_type']): ?><span class="chip"><?= e($v['blogging_type']) ?></span><?php endif; ?>
        <?php if ($followers): ?><span class="chip"><?= tn('{n} follower', '{n} followers', (int)$followers) ?></span><?php endif; ?>
        <a class="chip" href="<?= e($base) ?>?tab=products#tabs"><?= tn('{n} product', '{n} products', (int)$allCount) ?></a>
        <?php if ($postCount): ?><a class="chip" href="<?= e($base) ?>?tab=posts#tabs"><?= e(t('Blog')) ?> · <?= tn('{n} post', '{n} posts', (int)$postCount) ?></a><?php endif; ?>
        <?php foreach ($soc as $name => $s): if (!empty($s['url'])): ?><a class="chip" href="<?= e($s['url']) ?>" rel="nofollow noopener" target="_blank"><?= e($name) ?></a><?php endif; endforeach; ?></div>
      <?php if ($v['bio']): ?><p><?= e($v['bio']) ?></p><?php endif; ?>
    </div>
    <?php if ($mine): ?><div style="margin-left:auto;position:relative;z-index:1"><a class="btn" href="/cabinet/profile"><?= ico('edit', 16) ?> <?= t('Edit profile') ?></a></div><?php endif; ?>
  </section>

  <div class="shop-tabs" id="tabs">
    <?php foreach (['posts' => t('Posts'), 'products' => t('Products'), 'sets' => t('Sets')] as $k => $l): ?><a class="<?= $tab === $k ? 'on' : '' ?>" href="<?= e($base) ?>?tab=<?= $k ?>#tabs"><?= $l ?></a><?php endforeach; ?>
    <?php if ($tab === 'posts' && $postCount): ?><a class="btn sm" href="/blogs?author=<?= e($v['slug']) ?>"><?= e(t('All posts ({n})', ['n' => $postCount])) ?></a><?php endif; ?>
  </div>

<?php if ($tab === 'posts'): ?>
  <?php if ($posts): ?><div class="posts"><?php foreach ($posts as $po): ?>
    <a class="post-card" href="/blog/<?= $po['id'] ?>"><div class="post-cover"><?= $po['cover'] ? '<img src="' . e($po['cover']) . '" alt="" loading="lazy">' : pimg(['id' => $po['id'] + 3, 'title' => $po['title']]) ?></div>
      <div class="post-body"><h3><?= e($po['title']) ?></h3><p><?= e(post_excerpt((string)$po['body'], 110)) ?></p>
        <div class="post-meta"><span><?= fdate($po['created_at']) ?></span><span style="margin-left:auto"><?= ico('box', 14) ?> <?= $po['n'] ?></span></div></div></a>
  <?php endforeach; ?></div>
  <?php else: ?><div class="card empty"><h2><?= t('No posts yet') ?></h2></div><?php endif; ?>

<?php elseif ($tab === 'sets'): ?>
  <?php if ($sets): ?><div class="mini-grid"><?php foreach ($sets as $s): ?><a class="card" href="/set/<?= $s['id'] ?>"><span class="badge info"><?= tn('{n} item', '{n} items', (int)$s['n']) ?></span><h3 style="margin:10px 0 4px"><?= e($s['title']) ?></h3><div class="price"><?= money($s['sum']) ?></div></a><?php endforeach; ?></div>
  <?php else: ?><div class="card empty"><h2><?= t('No sets yet') ?></h2></div><?php endif; ?>

<?php else: ?>
  <div class="catalog shop-catalog">
    <aside class="filters">
      <form class="card" method="get" action="<?= e($base) ?>">
        <input type="hidden" name="tab" value="products">
        <?php if ($cat): ?><input type="hidden" name="cat" value="<?= $cat ?>"><?php endif; ?>
        <?php if ($group !== ''): ?><input type="hidden" name="group" value="<?= e($group) ?>"><?php endif; ?>
        <h4><?= t('Search') ?></h4><input name="q" value="<?= e($qs) ?>" placeholder="<?= e(t('Name or SKU')) ?>" style="margin-bottom:14px">
        <h4><?= t('Price, ₽') ?></h4><div class="row" style="margin-bottom:14px"><input name="min" type="number" min="0" placeholder="<?= e(t('from')) ?>" value="<?= e($min) ?>"><input name="max" type="number" min="0" placeholder="<?= e(t('to')) ?>" value="<?= e($max) ?>"></div>
        <button class="btn dark block"><?= t('Apply') ?></button>
      </form>
      <div class="card ftree"><h4><?= t('Categories') ?></h4>
        <a href="<?= e($link(['cat' => ''])) ?>#tabs" class="<?= !$cat ? 'on' : '' ?>"><?= t('All') ?></a>
        <?php foreach ($tree as $c): $open = $cat === (int)$c['id'] || in_array($cat, array_column($c['children'], 'id')); ?>
          <a href="<?= e($link(['cat' => $c['id']])) ?>#tabs" class="<?= $cat === (int)$c['id'] ? 'on' : '' ?>"><?= e(cat_label($c)) ?></a>
          <?php if ($open) foreach ($c['children'] as $s): ?><a class="sub <?= $cat === (int)$s['id'] ? 'on' : '' ?>" href="<?= e($link(['cat' => $s['id']])) ?>#tabs"><?= e(cat_label($s)) ?></a><?php endforeach; ?>
        <?php endforeach; ?>
      </div>
    </aside>
    <section>
      <?php if ($groups): ?><div class="pill-nav" style="margin-bottom:16px"><a class="btn sm <?= $group === '' ? 'dark' : '' ?>" href="<?= e($link(['group' => ''])) ?>#tabs"><?= t('All') ?></a><?php foreach ($groups as $g): ?><a class="btn sm <?= $group === $g['grp'] ? 'dark' : '' ?>" href="<?= e($link(['group' => $g['grp']])) ?>#tabs"><?= e($g['grp']) ?> · <?= $g['n'] ?></a><?php endforeach; ?></div><?php endif; ?>
      <?php if ($items): ?><div class="pgrid"><?php foreach ($items as $p) echo product_card($p, (int)$v['id']); ?></div><?= pager($total, $per, $pg, $keep) ?>
      <?php elseif ($allCount): ?><div class="card empty"><h2><?= t('Nothing found') ?></h2><p><?= t('Try a different category or search term.') ?></p><a class="btn" href="<?= e($base) ?>?tab=products#tabs"><?= t('Reset filters') ?></a></div>
      <?php else: ?><div class="card empty"><h2><?= t('No products yet') ?></h2><p><?= t('This shop is just getting started.') ?></p></div><?php endif; ?>
    </section>
  </div>
<?php endif; ?>
</div>
<?php });
