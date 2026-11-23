<?php
$u = require_role('admin');
$res = null;
if (is_post()) {
    csrf_check();
    $to = mb_strtolower(trim((string)($_POST['to'] ?? '')));
    $GLOBALS['smtp_last'] = '';
    $ok = filter_var($to, FILTER_VALIDATE_EMAIL) ? smtp_send($to, t('basebase.ru test email'), mail_html(t('SMTP works'), '<p>' . t('This is a test email from basebase.ru. If you can read it, order confirmations and password resets will be delivered.') . '</p>')) : false;
    $res = [$ok, $ok ? t('Accepted by the SMTP server for {to}. If it is not in the inbox, check Spam and the sender domain (SPF/DKIM).', ['to' => $to]) : ($GLOBALS['smtp_last'] ?: t('Invalid email address.'))];
}
$log = is_file(ROOT . '/storage/mail.log') ? array_slice(file(ROOT . '/storage/mail.log', FILE_IGNORE_NEW_LINES), -25) : [];
layout(t('Mail diagnostics'), function () use ($res, $log) { ?>
<div class="wrap" style="padding:24px 0;max-width:820px">
  <h1 style="font-size:28px"><?= t('Mail diagnostics') ?></h1>
  <section class="card"><h3><?= t('Configuration') ?></h3>
    <p class="sm" style="margin:0"><?= t('Host:') ?> <b><?= e(env('SMTP_HOST') ?: t('— not set —')) ?></b> · <?= t('Port:') ?> <b><?= e(env('SMTP_PORT') ?: t('— not set (465) —')) ?></b> · <?= t('User:') ?> <b><?= e(env('SMTP_USER') ?: t('— not set —')) ?></b> · <?= t('Password:') ?> <b><?= e(env('SMTP_PASS') !== '' ? t('set ({n} chars)', ['n' => strlen(env('SMTP_PASS'))]) : t('— not set —')) ?></b> · <?= t('From:') ?> <b><?= e(env('SMTP_FROM') ?: t('— not set —')) ?></b></p></section>
  <section class="card" style="margin-top:16px"><h3><?= t('Send a test email') ?></h3>
    <?php if ($res): ?><div class="flash <?= $res[0] ? 'ok' : 'bad' ?>" style="margin-bottom:12px"><?= e($res[1]) ?></div><?php endif; ?>
    <form method="post" class="share-box"><?= csrf_field() ?><input type="email" name="to" placeholder="<?= e(t('your@email')) ?>" required><button class="btn dark" style="flex:none"><?= t('Send test') ?></button></form></section>
  <section class="card" style="margin-top:16px"><h3><?= t('Recent mail errors') ?></h3>
    <?php if ($log): ?><pre class="sm" style="white-space:pre-wrap;margin:0"><?= e(implode("\n", $log)) ?></pre><?php else: ?><p class="muted sm" style="margin:0"><?= t('No errors logged.') ?></p><?php endif; ?></section>
</div>
<?php });
