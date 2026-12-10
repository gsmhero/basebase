<?php
// Site pages: the How-to guides (/howto), the About us page (/about) and extra FAQ items (/faq). Administrator only.
//   /admin/content                list of guides and the name of the How to page
//   /admin/content/new|{id}       add / edit a guide
//   /admin/content/faq            list of FAQ items
//   /admin/content/faq/new|{id}   add / edit a FAQ item
//   /admin/content/about          edit About us
//   /admin/content/disclaimer|privacy|cookies   edit a legal page
$u = require_role('admin');
$sub = $seg[2] ?? '';
$tabs = function (string $on): string {
    $html = '';
    $all = ['howto' => ['', content_name('howto')], 'about' => ['/about', content_name('about')], 'faq' => ['/faq', t('FAQ')]];
    foreach (CONTENT_LEGAL as $s) $all[$s] = ['/' . $s, content_name($s)];
    foreach ($all as $key => [$path, $label])
        $html .= '<a class="' . ($key === $on ? 'on' : '') . '" href="/admin/content' . $path . '">' . e($label) . '</a>';
    return '<div class="tabs">' . $html . '</div>';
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
$langFields = function (array $v, string $titleLabel, string $textLabel, int $rows, int $max = 255) use ($toolbar) {
    foreach (LANGS as $l => $name): ?>
    <h3 style="margin:<?= $l === 'ru' ? '0' : '22px' ?> 0 12px"><?= e($name) ?></h3>
    <?= field($titleLabel, "title_$l", $v["title_$l"] ?? '', 'text', 'maxlength="' . $max . '" lang="' . $l . '"') ?>
    <div class="fld" data-rich><span><?= e($textLabel) ?></span><?= $toolbar() ?><textarea name="body_<?= $l ?>" rows="<?= $rows ?>" lang="<?= $l ?>" aria-label="<?= e($textLabel . ' — ' . $name) ?>"><?= e($v["body_$l"] ?? '') ?></textarea></div>
    <?php endforeach;
};

/* ---------- About us and the legal pages ---------- */
if ($sub === 'about' || in_array($sub, CONTENT_LEGAL, true)) {
    $legal = $sub !== 'about';
    if (is_post()) {
        csrf_check();
        content_save_page($sub, $_POST);
        flash(t('Page saved.'));
        redirect('/admin/content/' . $sub);
    }
    $v = content_page($sub) ?? [];
    // the editor takes HTML; a legal page starts from the text visitors see now
    foreach (array_keys(LANGS) as $l) $v["body_$l"] = content_html($legal ? content_body($sub, $l) : (string)($v["body_$l"] ?? ''));
    layout(t('Site pages'), function () use ($v, $sub, $legal, $tabs, $langFields) { ?>
    <div class="card-h"><div><h2 style="margin:0"><?= t('Site pages') ?></h2><span class="muted"><?= $legal ? t('Select text to change its size or style. A language left empty shows the standard text.') : t('Select text to change its size or style. If one language is left empty, visitors see the other one.') ?></span></div><a class="btn" href="/<?= $sub ?>" target="_blank" rel="noopener"><?= ico('eye', 16) ?> <?= t('View page') ?></a></div>
    <?= $tabs($sub) ?>
    <form method="post" class="card"><?= csrf_field() ?>
      <?php $langFields($v, t('Page name'), t('Text'), 14, 60); ?>
      <p class="muted sm"><?= t('The name is shown in the footer, in the breadcrumbs and as the page heading. Leave it empty to use the standard name.') ?></p>
      <button class="btn gold lg"><?= t('Save') ?></button>
    </form>
    <?php }, ['cabinet' => true]);
    exit;
}

/* ---------- guides or FAQ items ---------- */
$faq = $sub === 'faq';
$section = $faq ? 'faq' : 'howto';
$base = $faq ? '/admin/content/faq' : '/admin/content';
$view = $faq ? '/faq' : '/howto';
$which = $faq ? (string)($seg[3] ?? '') : $sub;   // '' list, 'new' or an id

if ($which === '') {
    if (is_post()) {
        csrf_check();
        if (($_POST['do'] ?? '') === 'delete') { content_delete_item($section, (int)($_POST['id'] ?? 0)); flash($faq ? t('Question deleted.') : t('Guide deleted.')); }
        elseif (!$faq && ($_POST['do'] ?? '') === 'name') { content_save_howto_name($_POST); flash(t('Page saved.')); }
        redirect($base);
    }
    $list = content_items($section, true);
    $names = $faq ? [] : (content_page('howto') ?? []);
    layout(t('Site pages'), function () use ($list, $names, $tabs, $faq, $section, $base, $view) { ?>
    <div class="card-h"><div><h2 style="margin:0"><?= t('Site pages') ?></h2><span class="muted"><?= e($faq ? tn('{n} question', '{n} questions', count($list)) : tn('{n} guide', '{n} guides', count($list))) ?></span></div><div style="display:flex;gap:8px;flex-wrap:wrap"><a class="btn" href="<?= $view ?>" target="_blank" rel="noopener"><?= ico('eye', 16) ?> <?= t('View page') ?></a><a class="btn gold" href="<?= $base ?>/new"><?= ico('plus', 16) ?> <?= $faq ? t('New question') : t('New guide') ?></a></div></div>
    <?= $tabs($section) ?>
    <?php if ($faq): ?><p class="muted"><?= t('Your questions appear on the FAQ page after the standard ones.') ?></p><?php endif; ?>
    <?php if ($list): ?><section class="card scroll"><table class="tbl"><thead><tr><th class="num"><?= t('Order') ?></th><th><?= $faq ? t('Question') : t('Title') ?></th><th><?= t('Status') ?></th><th></th></tr></thead><tbody>
      <?php foreach ($list as $g): $url = $base . '/' . (int)$g['id']; ?><tr><td class="num"><?= (int)$g['position'] ?></td><td><a class="link" href="<?= $url ?>"><b><?= e(mb_strimwidth(content_text($g, 'title'), 0, 70, '…')) ?></b></a></td><td><?= $g['status'] === 'published' ? '<span class="badge ok">' . e(status_label('published')) . '</span>' : badge('draft') ?></td>
        <td class="right" style="white-space:nowrap"><a class="icon-btn" style="display:inline-grid;vertical-align:middle" href="<?= $url ?>" title="<?= e(t('Edit')) ?>"><?= ico('edit', 18) ?></a>
          <form method="post" data-confirm="<?= e($faq ? t('Delete this question?') : t('Delete this guide?')) ?>" style="display:inline-block;vertical-align:middle"><?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>"><button class="icon-btn" title="<?= e(t('Delete')) ?>"><?= ico('trash', 18) ?></button></form></td></tr><?php endforeach; ?></tbody></table></section>
    <?php elseif ($faq): ?><div class="card empty"><h2><?= t('No questions of your own yet') ?></h2><a class="btn gold" href="<?= $base ?>/new"><?= t('New question') ?></a></div>
    <?php else: ?><div class="card empty"><h2><?= t('No guides yet') ?></h2><p><?= t('Write the first “How to” guide. Visitors find it on the How to page.') ?></p><a class="btn gold" href="<?= $base ?>/new"><?= t('New guide') ?></a></div><?php endif; ?>
    <?php if (!$faq): ?><form method="post" class="card" style="margin-top:22px"><?= csrf_field() ?><input type="hidden" name="do" value="name">
      <h3><?= t('Page name') ?></h3>
      <?php foreach (LANGS as $l => $lang): ?><?= field($lang, "title_$l", $names["title_$l"] ?? '', 'text', 'maxlength="60" lang="' . $l . '"') ?><?php endforeach; ?>
      <p class="muted sm"><?= t('The name is shown in the footer, in the breadcrumbs and as the page heading. Leave it empty to use the standard name.') ?></p>
      <button class="btn gold"><?= t('Save') ?></button>
    </form><?php endif; ?>
    <?php }, ['cabinet' => true]);
    exit;
}

/* ---------- add / edit ---------- */
$item = $which === 'new' ? null : content_item($section, (int)$which);
if ($which !== 'new' && !$item) { flash($faq ? t('Question not found.') : t('Guide not found.'), 'warn'); redirect($base); }
if (is_post()) {
    csrf_check();
    [, $error] = content_save_item($section, (int)($item['id'] ?? 0), $_POST);
    if ($error === null) { flash($faq ? t('Question saved.') : t('Guide saved.')); redirect($base); }
    flash($error, 'bad');   // the form below keeps what was typed
}
$v = (is_post() ? content_input($_POST) + $_POST : $item) ?? ['position' => count(content_items($section, true)) + 1];
foreach (array_keys(LANGS) as $l) $v["body_$l"] = content_html((string)($v["body_$l"] ?? ''));
$heading = $faq ? ($item ? t('Edit question') : t('New question')) : ($item ? t('Edit guide') : t('New guide'));

layout($heading, function () use ($heading, $v, $langFields, $faq, $base) { ?>
<div class="card-h"><div><div class="crumbs" style="margin:0"><a href="<?= $base ?>"><?= t('Site pages') ?></a> /</div><h2 style="margin:0"><?= e($heading) ?></h2></div></div>
<form method="post" class="dash-grid"><?= csrf_field() ?>
  <section class="card span-8"><?php $langFields($v, $faq ? t('Question') : t('Title'), $faq ? t('Answer') : t('Text'), 10); ?></section>
  <section class="span-4" style="display:grid;gap:22px;align-content:start">
    <div class="card"><h3><?= t('Publishing') ?></h3>
      <label class="fld"><span><?= t('Status') ?></span><select name="status"><option value="published"><?= t('Published') ?></option><option value="draft" <?= ($v['status'] ?? '') === 'draft' ? 'selected' : '' ?>><?= t('Draft — only you') ?></option></select></label>
      <?= field(t('Order'), 'position', (int)($v['position'] ?? 0), 'number', 'min="0" max="9999"') ?>
      <button class="btn gold block lg"><?= t('Save') ?></button>
      <p class="muted sm" style="margin-bottom:0"><?= t('Select text to change its size or style. If one language is left empty, visitors see the other one.') ?></p></div>
  </section>
</form>
<?php }, ['cabinet' => true]);
