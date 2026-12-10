<?php
$guides = content_items('howto');
$name = content_name('howto');
$isAdmin = (me()['role'] ?? '') === 'admin';
layout($name, function () use ($guides, $isAdmin, $name) { ?>
<div class="wrap" style="max-width:820px">
  <div class="page-h"><div class="crumbs"><a href="/"><?= t('Home') ?></a> / <?= e($name) ?></div><h1><?= e($name) ?></h1></div>
  <?php if ($isAdmin): ?><p><a class="btn sm" href="/admin/content"><?= ico('edit', 16) ?> <?= t('Edit') ?></a></p><?php endif; ?>
  <?php if ($guides): ?><div class="faq" style="margin-top:24px"><?php foreach ($guides as $i => $g): ?><details id="g<?= (int)$g['id'] ?>" <?= $i === 0 ? 'open' : '' ?>><summary><?= e(content_text($g, 'title')) ?></summary><div class="rich"><?= content_html(content_text($g, 'body')) ?></div></details><?php endforeach; ?></div>
  <?php else: ?><p class="muted"><?= t('Guides are coming soon.') ?></p><?php endif; ?>
</div>
<?php });
