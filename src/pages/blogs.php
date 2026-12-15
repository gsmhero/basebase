<?php
$view = ($_GET['view'] ?? '') === 'authors' ? 'authors' : 'posts';
$author = (($_GET['author'] ?? '') !== '') ? row('SELECT id, shop_name, slug FROM vendors WHERE slug = ?', [(string)$_GET['author']]) : null;
$pg = max(1, (int)($_GET['page'] ?? 1)); $per = 12;
$posts = $authors = []; $total = 0;
if ($view === 'posts') {
    $aw = $author ? ' AND vendor_id = ' . (int)$author['id'] : '';
    $total = (int)val("SELECT COUNT(*) FROM posts WHERE status = 'published' AND vendor_id NOT IN (SELECT id FROM vendors WHERE hidden = 1)$aw");
    $posts = rows("SELECT po.*, v.shop_name, v.avatar, v.slug, (SELECT COUNT(*) FROM post_items WHERE post_id = po.id) n FROM posts po JOIN vendors v ON v.id = po.vendor_id WHERE po.status = 'published' AND v.hidden = 0" . ($author ? ' AND po.vendor_id = ' . (int)$author['id'] : '') . " ORDER BY po.id DESC LIMIT $per OFFSET " . (($pg - 1) * $per));
} else {
    $authors = rows("SELECT v.*, u.name, u.role, (SELECT COUNT(*) FROM collection_items ci WHERE ci.vendor_id = v.id) n, (SELECT COUNT(*) FROM products p WHERE p.vendor_id = v.id AND p.status='active') own, (SELECT COUNT(*) FROM posts po WHERE po.vendor_id = v.id AND po.status='published') pc FROM vendors v JOIN users u ON u.id = v.user_id WHERE v.status = 'active' AND v.hidden = 0 AND u.role <> 'customer' ORDER BY pc DESC, n DESC, own DESC, v.id DESC LIMIT 60");
}
$u = me();
layout($author ? t('Blog · {name}', ['name' => $author['shop_name']]) : t('Blogs'), function () use ($author, $view, $posts, $authors, $total, $pg, $per, $u) { ?>
<div class="wrap">
  <div class="page-h"><div class="crumbs"><a href="/"><?= t('Home') ?></a> / <a href="/blogs"><?= t('Blogs') ?></a><?= $author ? ' / ' . e($author['shop_name']) : '' ?></div>
    <div class="row" style="align-items:flex-end;justify-content:space-between"><h1 style="flex:none"><?= $author ? e($author['shop_name']) : t('Blogs') ?></h1>
      <?php if ($u && $u['role'] !== 'customer'): ?><a class="btn gold" style="flex:none" href="/cabinet/blog/new"><?= ico('plus', 16) ?> <?= t('Write a post') ?></a><?php endif; ?></div>
    <p class="muted"><?= t('Stories and picks from creators — with products, sets and groups you can buy right in the post.') ?></p></div>
  <div class="tabs" style="margin-top:18px"><a class="<?= $view === 'posts' ? 'on' : '' ?>" href="/blogs"><?= t('Posts') ?></a><a class="<?= $view === 'authors' ? 'on' : '' ?>" href="/blogs?view=authors"><?= t('Authors &amp; shops') ?></a></div>

  <?php if ($view === 'posts'): ?>
    <?php if ($posts): ?><div class="posts"><?php foreach ($posts as $po): ?>
      <a class="post-card" href="<?= e(seo_path('blog', (int)$po['id'], (string)$po['title'])) ?>"><div class="post-cover"><?= $po['cover'] ? '<img src="' . e($po['cover']) . '" alt="" loading="lazy">' : pimg(['id' => $po['id'] + 3, 'title' => $po['title']]) ?></div>
        <div class="post-body"><h3><?= e($po['title']) ?></h3><p><?= e(post_excerpt((string)$po['body'], 120)) ?></p>
          <div class="post-meta"><?= av_html($po['shop_name'], $po['avatar'] ?? '') ?><span><?= e($po['shop_name']) ?> · <?= fdate($po['created_at']) ?></span><span style="margin-left:auto"><?= ico('box', 14) ?> <?= $po['n'] ?></span></div></div></a>
    <?php endforeach; ?></div><?= pager($total, $per, $pg) ?>
    <?php else: ?><div class="card empty"><h2><?= t('No posts yet') ?></h2><p><?= t('Be the first to write one.') ?></p><?php if ($u && $u['role'] !== 'customer'): ?><a class="btn gold" href="/cabinet/blog/new"><?= t('Write a post') ?></a><?php else: ?><a class="btn dark" href="/register"><?= t('Create an account') ?></a><?php endif; ?></div><?php endif; ?>
  <?php else: ?>
    <?php if ($authors): ?><div class="bloggers"><?php foreach ($authors as $s):
      $soc = json_decode($s['socials'] ?? '{}', true) ?: []; $f = 0; foreach ($soc as $x) $f += (int)($x['followers'] ?? 0); ?>
      <a class="blogger" href="/shop/<?= e($s['slug']) ?>">
        <div class="row" style="flex-wrap:nowrap;align-items:center;gap:12px"><?= av_html($s['shop_name'], $s['avatar'] ?? '') ?><div><b><?= e($s['shop_name']) ?></b><div class="muted sm"><?= e($s['blogging_type'] ?: ($s['role'] === 'supplier' ? t('Supplier') : t('Reseller'))) ?></div></div></div>
        <p class="muted sm" style="margin:0;min-height:2.8em"><?= e(mb_strimwidth((string)$s['bio'], 0, 110, '…')) ?></p>
        <div class="chips" style="margin:0"><span class="chip d"><?= tn('{n} product', '{n} products', (int)($s['n'] + $s['own'])) ?></span><?php if ($s['pc']): ?><span class="chip d"><?= tn('{n} post', '{n} posts', (int)$s['pc']) ?></span><?php endif; ?><?php if ($f): ?><span class="chip d"><?= tn('{n} follower', '{n} followers', (int)$f) ?></span><?php endif; ?></div>
      </a><?php endforeach; ?></div>
    <?php else: ?><div class="card empty"><h2><?= t('No shops yet') ?></h2></div><?php endif; ?>
  <?php endif; ?>
</div>
<?php });
