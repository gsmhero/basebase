<?php
// Site pages: the How-to guides (/howto) and the About us page (/about). Administrator only.
//   /admin/content            list of guides
//   /admin/content/new|{id}   add / edit a guide
//   /admin/content/about      edit About us
$u = require_role('admin');
$sub = $seg[2] ?? '';
$tabs = function (bool $about): string {
    return '<div class="tabs"><a class="' . ($about ? '' : 'on') . '" href="/admin/content">' . e(t('How to')) . '</a><a class="' . ($about ? 'on' : '') . '" href="/admin/content/about">' . e(t('About us')) . '</a></div>';
};
/** The formatting buttons above a text field; public/assets/app.js shows them and turns the field into an editor. */
$toolbar = function (): string {
    $opt = fn(string $v, string $label): string => '<option value="' . $v . '">' . e($label) . '</option>';
    $btn = fn(string $cmd, string $label, string $face): string => '<button type="button" data-cmd="' . $cmd . '" title="' . e($label) . '" aria-label="' . e($label) . '">' . $face . '</button>';
    return '<div class="rich-bar" hidden>'
        . '<select data-style aria-label="' . e(t('Style')) . '"><option value="">' . e(t('Style')) . '</option>' . $opt('p', t('Normal text')) . $opt('h2', t('Heading')) . $opt('h3', t('Subheading')) . '</select>'
        . '<select data-size aria-label="' . e(t('Size')) . '"><option value="">' . e(t('Size')) . '</option>' . $opt('2', t('Small')) . $opt('3', t('Normal')) . $opt('5', t('Large')) . $opt('6', t('Very large')) . '</select>'
        . $btn('bold', t('Bold'), '<b>B</b>') . $btn('italic', t('Italic'), '<i>I</i>') . $btn('underline', t('Underline'), '<u>U</u>') . $btn('strikeThrough', t('Strikethrough'), '<s>S</s>')
        . $btn('insertUnorderedList', t('Bulleted list'), '•&thinsp;≡') . $btn('insertOrderedList', t('Numbered list'), '1.&thinsp;≡') . $btn('removeFormat', t('Clear formatting'), '✕')
        . '</div>';
};
/** Title and text inputs for each language. */
$langFields = function (array $v, bool $required) use ($toolbar) {
    foreach (LANGS as $l => $name): ?>
    <h3 style="margin:<?= $l === 'ru' ? '0' : '22px' ?> 0 12px"><?= e($name) ?></h3>
    <?= field(t('Title'), "title_$l", $v["title_$l"] ?? '', 'text', 'maxlength="255" lang="' . $l . '"') ?>
    <div class="fld" data-rich><span><?= t('Text') ?></span><?= $toolbar() ?><textarea name="body_<?= $l ?>" rows="<?= $required ? 10 : 14 ?>" lang="<?= $l ?>" aria-label="<?= e(t('Text') . ' — ' . $name) ?>"><?= e($v["body_$l"] ?? '') ?></textarea></div>
    <?php endforeach;
};

/* ---------- About us ---------- */
if ($sub === 'about') {
    if (is_post()) {
        csrf_check();
        content_save_about($_POST);
        flash(t('Page saved.'));
        redirect('/admin/content/about');
    }
    $v = content_about() ?? [];
    foreach (array_keys(LANGS) as $l) $v["body_$l"] = content_html((string)($v["body_$l"] ?? ''));   // the editor takes HTML
    layout(t('Site pages'), function () use ($v, $tabs, $langFields) { ?>
    <div class="card-h"><div><h2 style="margin:0"><?= t('Site pages') ?></h2><span class="muted"><?= t('Select text to change its size or style. If one language is left empty, visitors see the other one.') ?></span></div><a class="btn" href="/about" target="_blank" rel="noopener"><?= ico('eye', 16) ?> <?= t('View page') ?></a></div>
    <?= $tabs(true) ?>
    <form method="post" class="card"><?= csrf_field() ?>
      <?php $langFields($v, false); ?>
      <p class="muted sm"><?= t('Leave the title empty to use “About us”.') ?></p>
      <button class="btn gold lg"><?= t('Save') ?></button>
    </form>
    <?php }, ['cabinet' => true]);
    exit;
}

/* ---------- list of guides ---------- */
if ($sub === '') {
    if (is_post()) {
        csrf_check();
        if (($_POST['do'] ?? '') === 'delete') { content_delete_howto((int)($_POST['id'] ?? 0)); flash(t('Guide deleted.')); }
        redirect('/admin/content');
    }
    $list = content_howtos(true);
    layout(t('Site pages'), function () use ($list, $tabs) { ?>
    <div class="card-h"><div><h2 style="margin:0"><?= t('Site pages') ?></h2><span class="muted"><?= e(tn('{n} guide', '{n} guides', count($list))) ?></span></div><div style="display:flex;gap:8px;flex-wrap:wrap"><a class="btn" href="/howto" target="_blank" rel="noopener"><?= ico('eye', 16) ?> <?= t('View page') ?></a><a class="btn gold" href="/admin/content/new"><?= ico('plus', 16) ?> <?= t('New guide') ?></a></div></div>
    <?= $tabs(false) ?>
    <?php if ($list): ?><section class="card scroll"><table class="tbl"><thead><tr><th class="num"><?= t('Order') ?></th><th><?= t('Title') ?></th><th><?= t('Status') ?></th><th></th></tr></thead><tbody>
      <?php foreach ($list as $g): ?><tr><td class="num"><?= (int)$g['position'] ?></td><td><a class="link" href="/admin/content/<?= (int)$g['id'] ?>"><b><?= e(mb_strimwidth(content_text($g, 'title'), 0, 70, '…')) ?></b></a></td><td><?= $g['status'] === 'published' ? '<span class="badge ok">' . e(status_label('published')) . '</span>' : badge('draft') ?></td>
        <td class="right" style="white-space:nowrap"><a class="icon-btn" style="display:inline-grid;vertical-align:middle" href="/admin/content/<?= (int)$g['id'] ?>" title="<?= e(t('Edit')) ?>"><?= ico('edit', 18) ?></a>
          <form method="post" data-confirm="<?= e(t('Delete this guide?')) ?>" style="display:inline-block;vertical-align:middle"><?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>"><button class="icon-btn" title="<?= e(t('Delete')) ?>"><?= ico('trash', 18) ?></button></form></td></tr><?php endforeach; ?></tbody></table></section>
    <?php else: ?><div class="card empty"><h2><?= t('No guides yet') ?></h2><p><?= t('Write the first “How to” guide. Visitors find it on the How to page.') ?></p><a class="btn gold" href="/admin/content/new"><?= t('New guide') ?></a></div><?php endif; ?>
    <?php }, ['cabinet' => true]);
    exit;
}

/* ---------- add / edit a guide ---------- */
$guide = $sub === 'new' ? null : content_howto((int)$sub);
if ($sub !== 'new' && !$guide) { flash(t('Guide not found.'), 'warn'); redirect('/admin/content'); }
if (is_post()) {
    csrf_check();
    [, $error] = content_save_howto((int)($guide['id'] ?? 0), $_POST);
    if ($error === null) { flash(t('Guide saved.')); redirect('/admin/content'); }
    flash($error, 'bad');   // the form below keeps what was typed
}
$v = (is_post() ? content_input($_POST) + $_POST : $guide) ?? ['position' => count(content_howtos(true)) + 1];
foreach (array_keys(LANGS) as $l) $v["body_$l"] = content_html((string)($v["body_$l"] ?? ''));

layout($guide ? t('Edit guide') : t('New guide'), function () use ($guide, $v, $langFields) { ?>
<div class="card-h"><div><div class="crumbs" style="margin:0"><a href="/admin/content"><?= t('Site pages') ?></a> /</div><h2 style="margin:0"><?= $guide ? t('Edit guide') : t('New guide') ?></h2></div></div>
<form method="post" class="dash-grid"><?= csrf_field() ?>
  <section class="card span-8"><?php $langFields($v, true); ?></section>
  <section class="span-4" style="display:grid;gap:22px;align-content:start">
    <div class="card"><h3><?= t('Publishing') ?></h3>
      <label class="fld"><span><?= t('Status') ?></span><select name="status"><option value="published"><?= t('Published') ?></option><option value="draft" <?= ($v['status'] ?? '') === 'draft' ? 'selected' : '' ?>><?= t('Draft — only you') ?></option></select></label>
      <?= field(t('Order'), 'position', (int)($v['position'] ?? 0), 'number', 'min="0" max="9999"') ?>
      <button class="btn gold block lg"><?= t('Save') ?></button>
      <p class="muted sm" style="margin-bottom:0"><?= t('Select text to change its size or style. If one language is left empty, visitors see the other one.') ?></p></div>
  </section>
</form>
<?php }, ['cabinet' => true]);
