<?php
// Categories: add, rename, reorder, move, hide and delete. Administrator only. Partner sites read this list.
require_role('admin');

if (is_post()) {
    csrf_check();
    $do = (string)($_POST['do'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    $error = match ($do) {
        'add' => category_save(0, $_POST),
        'save' => $id ? category_save($id, $_POST) : N_('Category not found.'),
        'delete' => category_delete($id, (int)($_POST['move_to'] ?? 0)),
        default => N_('Category not found.'),
    };
    if ($error !== null) flash(t($error), 'bad');
    else flash(t(match ($do) { 'add' => N_('Category added.'), 'delete' => N_('Category deleted.'), default => N_('Category saved.') }));
    redirect('/admin/categories');
}

$tree = categories_tree(true);
$count = array_column(rows('SELECT category_id, COUNT(*) n FROM products WHERE category_id IS NOT NULL GROUP BY category_id'), 'n', 'category_id');
$digital = digital_category_id();

layout(t('Categories'), function () use ($tree, $count, $digital) {
    $flat = [];
    foreach ($tree as $c) { $flat[] = $c; foreach ($c['children'] as $s) $flat[] = $s; }
    $parents = function (int $self, int $current) use ($tree): string {
        $o = '<option value="0">' . e(t('— top level —')) . '</option>';
        foreach ($tree as $c) if ((int)$c['id'] !== $self) $o .= '<option value="' . $c['id'] . '"' . ($current === (int)$c['id'] ? ' selected' : '') . '>' . e(cat_label($c)) . '</option>';
        return $o;
    };
    ?>
<div class="card-h"><div><h2 style="margin:0"><?= t('Categories') ?></h2><span class="muted"><?= t('Buyers see the Russian name when it is filled in, otherwise the English one. Partner sites read this list; old names keep working after a rename.') ?></span></div></div>

<form method="post" class="card" style="margin-bottom:22px"><?= csrf_field() ?><input type="hidden" name="do" value="add">
  <h3><?= t('Add a category') ?></h3>
  <div class="row">
    <?= field(t('Name (English)'), 'name', '', 'text', 'required maxlength="120" lang="en"') ?>
    <?= field(t('Name (Russian)'), 'name_ru', '', 'text', 'maxlength="120" lang="ru"') ?>
    <label class="fld"><span><?= t('Parent category') ?></span><select name="parent_id"><?= $parents(0, 0) ?></select></label>
  </div>
  <button class="btn gold"><?= ico('plus', 16) ?> <?= t('Add') ?></button>
</form>

<section class="card cat-list">
<?php foreach ($flat as $c): $id = (int)$c['id']; $sub = (bool)$c['parent_id']; $fixed = $id === $digital; $n = (int)($count[$id] ?? 0); $top = $fixed || !empty($c['children']); ?>
  <div class="cat-row<?= $sub ? ' sub' : '' ?>">
    <form method="post" class="cat-fields"><?= csrf_field() ?><input type="hidden" name="do" value="save"><input type="hidden" name="id" value="<?= $id ?>">
      <label class="fld"><span><?= t('Name (English)') ?></span><input name="name" value="<?= e($c['name']) ?>" maxlength="120" required lang="en"></label>
      <label class="fld"><span><?= t('Name (Russian)') ?></span><input name="name_ru" value="<?= e($c['name_ru']) ?>" maxlength="120" lang="ru"></label>
      <?php if (!$top): ?><label class="fld"><span><?= t('Parent category') ?></span><select name="parent_id"><?= $parents($id, (int)$c['parent_id']) ?></select></label><?php endif; ?>
      <label class="fld cat-pos"><span><?= t('Order') ?></span><input name="position" type="number" min="0" max="9999" value="<?= (int)$c['position'] ?>"></label>
      <?php if (!$fixed): ?><label class="cat-hide"><input type="checkbox" name="hidden" value="1" <?= $c['hidden'] ? 'checked' : '' ?>> <?= t('Hide') ?></label><?php endif; ?>
      <button class="btn sm dark"><?= t('Save') ?></button>
    </form>
    <div class="cat-meta"><span class="muted sm"><?= tn('{n} product', '{n} products', $n) ?></span>
    <?php if (!$fixed && empty($c['children'])): ?><form method="post" class="cat-del" data-confirm="<?= e(t('Delete this category?')) ?>"><?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="<?= $id ?>">
      <?php if ($n): ?><select name="move_to" required aria-label="<?= e(t('Move products to')) ?>"><option value=""><?= t('Move products to') ?></option><?php foreach ($flat as $o): if ((int)$o['id'] === $id) continue; ?><option value="<?= $o['id'] ?>"><?= $o['parent_id'] ? '— ' : '' ?><?= e(cat_label($o)) ?></option><?php endforeach; ?></select><?php endif; ?>
      <button class="btn sm danger"><?= ico('trash', 14) ?> <?= t('Delete') ?></button></form><?php endif; ?></div>
  </div>
<?php endforeach; ?>
</section>
<?php }, ['cabinet' => true]);
