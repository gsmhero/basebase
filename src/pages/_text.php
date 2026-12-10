<?php
// Disclaimer, Privacy policy and Cookies: $slug is set by the page file that includes this one.
$name = content_name($slug);
$body = content_body($slug);
$isAdmin = (me()['role'] ?? '') === 'admin';
layout($name, function () use ($slug, $name, $body, $isAdmin) { ?>
<div class="wrap" style="max-width:820px">
  <div class="page-h"><div class="crumbs"><a href="/"><?= t('Home') ?></a> / <?= e($name) ?></div><h1><?= e($name) ?></h1></div>
  <?php if ($isAdmin): ?><p><a class="btn sm" href="/admin/content/<?= $slug ?>"><?= ico('edit', 16) ?> <?= t('Edit') ?></a></p><?php endif; ?>
  <div class="rich" style="margin-top:20px"><?= content_html($body) ?></div>
</div>
<?php }, ['desc' => mb_strimwidth(content_plain($body), 0, 160, '…')]);
