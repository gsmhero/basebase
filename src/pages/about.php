<?php
$page = content_about();
$title = content_text($page, 'title') ?: t('About us');
// until the administrator writes the page, show the same short description as in the FAQ
$body = content_text($page, 'body') ?: t('A multivendor marketplace with dropshipping. Suppliers list products, resellers and bloggers collect them into their own shops, and customers order. The supplier ships; the reseller earns a commission.');
$isAdmin = (me()['role'] ?? '') === 'admin';
layout($title, function () use ($title, $body, $isAdmin) { ?>
<div class="wrap" style="max-width:820px">
  <div class="page-h"><div class="crumbs"><a href="/"><?= t('Home') ?></a> / <?= t('About us') ?></div><h1><?= e($title) ?></h1></div>
  <?php if ($isAdmin): ?><p><a class="btn sm" href="/admin/content/about"><?= ico('edit', 16) ?> <?= t('Edit') ?></a></p><?php endif; ?>
  <div class="rich" style="margin-top:20px"><?= content_html($body) ?></div>
</div>
<?php }, ['desc' => mb_strimwidth(content_plain($body), 0, 160, '…')]);
