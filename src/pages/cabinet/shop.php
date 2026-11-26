<?php
$u = require_role('vendor', 'supplier', 'admin');
$v = row('SELECT * FROM vendors WHERE id = ?', [(int)$u['vid']]);
if (!$v) redirect('/cabinet');
$host = (!empty($_SERVER['HTTPS']) ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'www.basebase.ru');
$code = embed_code($host . '/embed/shop/' . (int)$v['id']);

layout(t('My shop page'), function () use ($v, $code) { ?>
<div class="card-h"><h2 style="margin:0"><?= t('My shop page') ?></h2></div>
<section class="card">
  <a class="btn dark" href="/shop/<?= e($v['slug']) ?>"><?= t('View my shop page') ?></a>
  <label class="fld" style="margin-top:32px;max-width:640px"><span><?= t('Shop page embed code for posting to other sites') ?></span><textarea rows="5" readonly onclick="this.select()" style="font-family:monospace;font-size:12.5px"><?= e($code) ?></textarea></label>
  <button type="button" class="btn dark" data-copy="<?= e($code) ?>"><?= ico('code', 16) ?> <?= t('Copy shop page code') ?></button>
  <p class="muted sm" style="margin-top:12px"><?= t('Paste into any blog or site: buyers purchase without leaving it') ?></p>
</section>
<?php }, ['cabinet' => true]);
