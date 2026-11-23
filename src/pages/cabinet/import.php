<?php
/* Import products from an xlsx / csv export of another shop (OZON, Wildberries, Yandex Market ...).
 * Flow: upload -> Fields Converter (map columns, optional saved template) -> preview/validation -> import in small batches. */
$u = require_role('supplier', 'admin'); require_perm($u, 'products');
$vid = (int)$u['vid'];
require_once ROOT . '/src/import/SheetReader.php';
require_once ROOT . '/src/import/ImportKit.php';
require_once ROOT . '/src/import/BbImport.php';
$cat = BbImport::catalog();
BbImport::sweep();

/** Dropdown of the Fields Converter: key => label. */
$choices = ['as_is' => t('As is')];
foreach (['title', 'sku', 'images', 'price', 'promo', 'stock', 'category', 'short', 'desc'] as $fk) $choices[$fk] = t($cat['fields'][$fk]['label']);
$choices += ['custom' => t('Custom'), 'skip' => t('Skip column')];

$token = (string)($_POST['t'] ?? $_GET['t'] ?? '');
$job = $token !== '' ? BbImport::load($vid, $token) : null;
if ($token !== '' && !$job) { flash(t('This import session has expired. Please upload the file again.'), 'warn'); $token = ''; }
$do = is_post() ? (string)($_POST['do'] ?? '') : '';

/** Rows of the sheet cut to a sane cell size so the working file stays small. */
function imp_table(array $t): array {
    foreach ($t['rows'] as $i => $r) foreach ($r as $c => $x) if (ImportKit::len($x) > 6000) $t['rows'][$i][$c] = ImportKit::cut($x, 6000);
    return $t;
}
function imp_sheets(array $sheets): array { return array_map(fn($s) => ['name' => $s['name'], 'rows' => count($s['rows']), 'hidden' => !empty($s['hidden'])], $sheets); }

/* ---------- upload ---------- */
if ($do === 'upload') {
    csrf_check();
    $f = $_FILES['file'] ?? null;
    $ext = strtolower(pathinfo((string)($f['name'] ?? ''), PATHINFO_EXTENSION));
    if (!$f || ($f['error'] ?? 4) === UPLOAD_ERR_NO_FILE) flash(t('Choose a file first.'), 'bad');
    elseif (($f['error'] ?? 0) !== UPLOAD_ERR_OK || $f['size'] > SheetReader::MAX_BYTES) flash(t('The file is too large (max {mb} MB) or the upload failed.', ['mb' => SheetReader::MAX_BYTES >> 20]), 'bad');
    elseif (!in_array($ext, ['xlsx', 'xlsm', 'csv', 'txt', 'tsv'], true)) flash(t('Upload an .xlsx or .csv file.'), 'bad');
    else {
        try {
            $sheets = SheetReader::read($f['tmp_name'], $f['name']);
            $t = ImportKit::detect($sheets, $cat);
            if (!$t) throw new RuntimeException(t('We could not find a table with column headers in this file.'));
            if (count($t['rows']) > ImportKit::MAX_ROWS) throw new RuntimeException(t('The file has {n} product rows; the limit is {max} per import. Split the file and import the parts one by one.', ['n' => count($t['rows']), 'max' => ImportKit::MAX_ROWS]));
            if (!$t['rows']) throw new RuntimeException(t('The table has headers but no product rows.'));
            $token = bin2hex(random_bytes(12));
            move_uploaded_file($f['tmp_name'], BbImport::path($vid, $token, 'src'));
            BbImport::save($vid, $token, ['name' => mb_substr(basename((string)$f['name']), 0, 160), 'sheets' => imp_sheets($sheets), 'table' => imp_table($t), 'choice' => null, 'opts' => ['status' => 'active'], 'created' => time()]);
            redirect('/cabinet/import?t=' . $token);
        } catch (RuntimeException $e) { flash($e->getMessage(), 'bad'); }
    }
    redirect('/cabinet/import');
}

if ($job && $do === 'cancel') {
    csrf_check();
    foreach (['src', 'json'] as $x) { $p = BbImport::path($vid, $token, $x); if ($p) @unlink($p); }
    flash(t('Import cancelled.'));
    redirect('/cabinet/products');
}

/* ---------- re-read with another sheet / header row ---------- */
if ($job && $do === 'reparse') {
    csrf_check();
    $src = BbImport::path($vid, $token, 'src');
    try {
        $sheets = SheetReader::read($src, (string)$job['name']);
        $hr = max(1, (int)($_POST['header_row'] ?? 1)) - 1;
        $t = ImportKit::detect($sheets, $cat, max(0, (int)($_POST['sheet'] ?? 0)), $hr);
        if (!$t || !$t['rows']) throw new RuntimeException(t('There are no product rows below that header row.'));
        if (count($t['rows']) > ImportKit::MAX_ROWS) throw new RuntimeException(t('Too many rows (limit {max}).', ['max' => ImportKit::MAX_ROWS]));
        $job['table'] = imp_table($t); $job['choice'] = null; unset($job['run']);
        BbImport::save($vid, $token, $job);
    } catch (RuntimeException $e) { flash($e->getMessage(), 'bad'); }
    redirect('/cabinet/import?t=' . $token);
}

/* ---------- templates of this seller ---------- */
$templates = [];
foreach (rows('SELECT id, name, signature, mapping FROM import_templates WHERE vendor_id = ? ORDER BY updated_at DESC', [$vid]) as $r) {
    $m = json_decode((string)$r['mapping'], true);
    if (is_array($m)) $templates[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'signature' => $r['signature'], 'mapping' => $m];
}

/** Choice per column from the posted converter form. */
$posted = function () use ($job, $cat) {
    $h = $job['table']['headers'];
    return ImportKit::cleanChoice($h, (array)($_POST['field'] ?? []), (array)($_POST['name'] ?? []), $cat);
};

/* ---------- preview / validation ---------- */
function imp_plan_all(array $job, array $choice, int $vid, array $cat): array {
    $rows = ImportKit::extract($job['table'], $choice, $cat);
    $dupe = BbImport::duplicates($rows);
    $plans = [];
    foreach ($rows as $r) {
        if (isset($dupe[$r['line']])) { $plans[] = ['row' => $r, 'plan' => ['action' => 'error', 'errors' => [t('Duplicate SKU: the same SKU is already in row {n} of this file.', ['n' => $dupe[$r['line']]])], 'warnings' => [], 'd' => []], 'ex' => null]; continue; }
        $ex = BbImport::find($vid, $r);
        $plans[] = ['row' => $r, 'plan' => BbImport::plan($r, $ex, $job['opts'], [BbImport::class, 'categoryId']), 'ex' => $ex];
    }
    return $plans;
}

if ($job && $do === 'preview') {
    csrf_check();
    $choice = $posted();
    $job['choice'] = $choice;
    $job['ticked'] = array_map('intval', array_keys(array_filter((array)($_POST['tpl'] ?? []))));
    $job['tpl_name'] = mb_substr(trim((string)($_POST['tpl_name'] ?? '')), 0, 190);
    $job['opts'] = ['status' => ($_POST['status'] ?? '') === 'draft' ? 'draft' : 'active'];
    $job['preview'] = true; unset($job['run']);
    BbImport::save($vid, $token, $job);
    redirect('/cabinet/import?t=' . $token . '&step=preview');
}

/* ---------- run (in small batches, continues by itself) ---------- */
if ($job && $do === 'run' && !empty($job['choice'])) {
    csrf_check();
    @ignore_user_abort(true); @set_time_limit(120);
    $run = $job['run'] ?? null;
    if (!$run) {
        $run = ['cursor' => 0, 'created' => 0, 'updated' => 0, 'failed' => 0, 'skipped' => 0, 'img_fail' => 0, 'errors' => [], 'warnings' => [], 'done' => false];
        // save the mapping as a template for the next file with the same columns
        $ticked = array_flip($job['ticked'] ?? []);
        $tm = ImportKit::templateMapping($job['table']['headers'], $job['choice'], $ticked);
        if ($tm) {
            $sig = ImportKit::signature($job['table']['headers']);
            $nm = $job['tpl_name'] !== '' ? $job['tpl_name'] : preg_replace('/[_\s]*\d{2}\.\d{2}\.\d{4}$/u', '', pathinfo((string)$job['name'], PATHINFO_FILENAME));
            q('INSERT INTO import_templates (vendor_id, name, signature, mapping) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE name = VALUES(name), mapping = VALUES(mapping)', [$vid, mb_substr($nm, 0, 190) ?: t('Template'), $sig, json_encode($tm, JSON_UNESCAPED_UNICODE)]);
            flash(t('Mapping saved as a template. It will be applied automatically to files with the same columns.'));
        }
    }
    $rows = ImportKit::extract($job['table'], $job['choice'], $cat);
    $dupe = BbImport::duplicates($rows);
    $t0 = microtime(true);
    while ($run['cursor'] < count($rows) && microtime(true) - $t0 < BbImport::TIME_BUDGET) {
        $r = $rows[$run['cursor']++];
        if (isset($dupe[$r['line']])) { $run['failed']++; if (count($run['errors']) < 300) $run['errors'][] = [$r['line'], t('Duplicate SKU: the same SKU is already in row {n} of this file.', ['n' => $dupe[$r['line']]])]; continue; }
        try {
            $ex = BbImport::find($vid, $r);
            $plan = BbImport::plan($r, $ex, $job['opts'], [BbImport::class, 'categoryId']);
            if ($plan['action'] === 'error') { $run['failed']++; if (count($run['errors']) < 300) $run['errors'][] = [$r['line'], implode(' ', $plan['errors'])]; continue; }
            $res = BbImport::apply($vid, $plan, $ex, $job['opts']);
            $res['created'] ? $run['created']++ : $run['updated']++;
            foreach ($plan['warnings'] as $w) if (count($run['warnings']) < 300) $run['warnings'][] = [$r['line'], $w];
            if ($res['images_ok'] === false) { $run['img_fail']++; if (count($run['warnings']) < 300) $run['warnings'][] = [$r['line'], t('Some images could not be downloaded (the link may be private or expired). Re-import to try again.')]; }
        } catch (Throwable $e) {
            $run['failed']++; if (count($run['errors']) < 300) $run['errors'][] = [$r['line'], t('Could not be saved.')];
            @file_put_contents(ROOT . '/storage/error.log', date('c') . ' import row ' . $r['line'] . ': ' . $e . "\n", FILE_APPEND);
        }
    }
    $run['total'] = count($rows);
    $run['done'] = $run['cursor'] >= count($rows);
    $job['run'] = $run;
    BbImport::save($vid, $token, $job);
    if ($run['done']) { $p = BbImport::path($vid, $token, 'src'); if ($p) @unlink($p); }
    redirect('/cabinet/import?t=' . $token . '&step=run');
}

/* ================= views ================= */
$step = $job ? (string)($_GET['step'] ?? 'map') : 'upload';
if ($job && $step === 'run' && empty($job['run'])) $step = 'map';
if ($job && $step === 'preview' && empty($job['choice'])) $step = 'map';

layout(t('Import products'), function () use ($job, $token, $step, $choices, $cat, $templates, $vid) {
    $fileName = $job['name'] ?? '';
?>
<div class="card-h"><div><div class="crumbs" style="margin:0"><a href="/cabinet/products"><?= t('My products') ?></a> /</div><h2 style="margin:0"><?= t('Import products') ?></h2></div></div>

<?php if ($step === 'upload' || $step === 'map'): ?>
<form method="post" enctype="multipart/form-data" class="imp-up" id="imp-up"><?= csrf_field() ?><input type="hidden" name="do" value="upload">
  <div class="imp-row">
    <label class="btn dark lg imp-pick"><?= ico('upload', 18) ?> <?= t('Upload file') ?><input type="file" name="file" accept=".xlsx,.xlsm,.csv,.txt,.tsv" data-pick="#imp-name" hidden></label>
    <div class="muted sm imp-hint"><?= t('Upload xlsx, csv file<br>exported from Your Online store (OZON, WB, Yandex)') ?></div>
  </div>
  <div class="imp-row">
    <div class="imp-name" id="imp-name"><?= $fileName !== '' ? e($fileName) : '<span class="muted">' . e(t('No file chosen')) . '</span>' ?></div>
    <button class="btn dark lg"><?= $job ? t('Upload another file') : t('Start Import') ?></button>
  </div>
  <p class="muted sm" style="margin:6px 0 0"><?= e(t('.xlsx or .csv (UTF-8 or Windows-1251, comma / semicolon / tab), up to {mb} MB and {rows} products. Products are matched by SKU (Article), so importing the same file again updates them instead of duplicating.', ['mb' => SheetReader::MAX_BYTES >> 20, 'rows' => ImportKit::MAX_ROWS])) ?></p>
</form>
<?php endif; ?>

<?php if ($step === 'map' && $job):
    $t = $job['table']; $headers = $t['headers'];
    $guess = ImportKit::guess($headers, $cat);
    $tpl = ImportKit::pickTemplate($headers, $templates);
    $ticked = [];
    if ($tpl) { $guess = ImportKit::applyTemplate($guess, $headers, $tpl); foreach ($headers as $c => $h) if (isset($tpl['mapping'][ImportKit::norm($h)])) $ticked[$c] = true; }
    $choice = $job['choice'] ?: $guess;
    if ($job['choice']) $ticked = array_fill_keys($job['ticked'] ?? [], true);
    $sample = array_slice($t['rows'], 0, 1, true); $sample = $sample ? reset($sample) : [];
    $tplName = $job['tpl_name'] ?? ($tpl['name'] ?? preg_replace('/[_\s]*\d{2}\.\d{2}\.\d{4}$/u', '', pathinfo($fileName, PATHINFO_FILENAME)));
?>
<div class="card imp-card">
  <h3><?= t('Fields Converter') ?></h3>
  <p class="muted sm" style="margin:4px 0 14px"><?= count($t['rows']) ?> product rows found on sheet “<?= e($t['sheet']) ?>”, headers in row <?= $t['header_row'] + 1 ?>.
    <?php if ($tpl): ?><span class="badge ok"><?= e(t('Template “{name}” applied', ['name' => $tpl['name']])) ?></span><?php else: ?><?= t('Fields were matched automatically — please check them.') ?><?php endif; ?></p>
  <?php $visible = array_filter($job['sheets'], fn($s) => !$s['hidden'] && $s['rows'] > 0); ?>
  <form method="post" class="imp-reparse"><?= csrf_field() ?><input type="hidden" name="do" value="reparse"><input type="hidden" name="t" value="<?= e($token) ?>">
    <?php if (count($visible) > 1): ?><label><?= t('Sheet') ?> <select name="sheet"><?php foreach ($job['sheets'] as $i => $s): if ($s['hidden'] || $s['rows'] < 1) continue; ?><option value="<?= $i ?>" <?= $i === $t['sheetIndex'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></label>
    <?php else: ?><input type="hidden" name="sheet" value="<?= (int)$t['sheetIndex'] ?>"><?php endif; ?>
    <label><?= t('Header row') ?> <input type="number" name="header_row" min="1" max="50" value="<?= $t['header_row'] + 1 ?>"></label>
    <button class="btn sm"><?= t('Re-read') ?></button>
  </form>

  <form method="post" id="imp-map"><?= csrf_field() ?><input type="hidden" name="do" value="preview"><input type="hidden" name="t" value="<?= e($token) ?>">
    <div class="imp-scroll"><table class="tbl imp-tbl">
      <thead><tr><th><?= t('Uploaded Field name') ?></th><th><?= t('Example') ?></th><th><?= t('Matching field') ?></th><th style="text-align:center"><?= t('Add to Template') ?></th><th><?= t('Custom Name') ?></th></tr></thead>
      <tbody>
      <?php foreach ($headers as $c => $h): $ch = $choice[$c] ?? ['field' => 'as_is', 'name' => '']; ?>
        <tr><td><b><?= e(ImportKit::label($h) ?: t('Column {n}', ['n' => $c + 1])) ?></b></td>
          <td class="muted sm imp-ex"><?= e(ImportKit::cut((string)($sample[$c] ?? ''), 60)) ?></td>
          <td><select name="field[<?= $c ?>]"><?php foreach ($choices as $k => $lbl): ?><option value="<?= $k ?>" <?= $ch['field'] === $k ? 'selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?></select></td>
          <td style="text-align:center"><input type="checkbox" name="tpl[<?= $c ?>]" value="1" <?= !empty($ticked[$c]) ? 'checked' : '' ?>></td>
          <td><input type="text" name="name[<?= $c ?>]" value="<?= e($ch['name']) ?>" maxlength="120" placeholder="<?= $ch['field'] === 'custom' ? e(t('Name')) : '' ?>"></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <p class="muted sm" style="margin:12px 0 0"><b><?= t('As is') ?></b> <?= t('keeps the column as a product characteristic with the same name · <b>Custom</b> keeps it under the name you type · <b>Skip column</b> ignores it. Tick <b>Add to Template</b> to remember a column\'s choice for next time.') ?></p>
    <div class="grid2" style="margin-top:14px">
      <label class="fld"><span><?= t('New products are') ?></span><select name="status"><option value="active" <?= ($job['opts']['status'] ?? 'active') === 'active' ? 'selected' : '' ?>><?= t('Active — visible in the catalog') ?></option><option value="draft" <?= ($job['opts']['status'] ?? '') === 'draft' ? 'selected' : '' ?>><?= t('Draft — hidden until you publish') ?></option></select></label>
      <label class="fld"><span><?= t('Template name (used if any column is ticked)') ?></span><input type="text" name="tpl_name" value="<?= e($tplName) ?>" maxlength="190"></label>
    </div>
    <div class="imp-actions">
      <button class="btn lg" type="submit" form="imp-cancel"><?= t('Cancel') ?></button>
      <button class="btn dark lg"><?= t('Finish Import') ?></button>
    </div>
  </form>
  <form method="post" id="imp-cancel"><?= csrf_field() ?><input type="hidden" name="do" value="cancel"><input type="hidden" name="t" value="<?= e($token) ?>"></form>
</div>
<?php endif; ?>

<?php if ($step === 'preview' && $job):
    $plans = imp_plan_all($job, $job['choice'], $vid, $cat);
    $n = ['create' => 0, 'update' => 0, 'error' => 0, 'warn' => 0];
    foreach ($plans as $p) { $n[$p['plan']['action']]++; if ($p['plan']['warnings']) $n['warn']++; }
    $ok = $n['create'] + $n['update'];
    $labels = ['title' => t('Name'), 'sku' => t('SKU'), 'price' => t('Price'), 'stock' => t('Stock')];
?>
<div class="card imp-card">
  <h3><?= t('Check before importing') ?></h3>
  <div class="imp-stats">
    <div><b><?= $n['create'] ?></b><span><?= t('new products') ?></span></div>
    <div><b><?= $n['update'] ?></b><span><?= t('will be updated (same SKU)') ?></span></div>
    <div class="<?= $n['error'] ? 'bad' : '' ?>"><b><?= $n['error'] ?></b><span><?= t('rows with errors (skipped)') ?></span></div>
    <div><b><?= $n['warn'] ?></b><span><?= t('rows with notes') ?></span></div>
  </div>
  <?php if ($ok): ?><div class="imp-scroll"><table class="tbl"><thead><tr><th><?= t('Row') ?></th><th><?= t('Action') ?></th><th><?= t('SKU') ?></th><th><?= t('Name') ?></th><th class="num"><?= t('Price') ?></th><th class="num"><?= t('Stock') ?></th><th class="num"><?= t('Images') ?></th></tr></thead><tbody>
    <?php $shown = 0; foreach ($plans as $p): if ($p['plan']['action'] === 'error') continue; if (++$shown > 12) break; $d = $p['plan']['d']; $ex = $p['ex']; ?>
      <tr><td><?= $p['row']['line'] ?></td><td><?= $p['plan']['action'] === 'create' ? '<span class="badge ok">' . e(t('New')) . '</span>' : '<span class="badge info">' . e(t('Update')) . '</span>' ?></td>
        <td><?= e($d['sku'] ?? ($ex['sku'] ?? '—')) ?></td><td><?= e(ImportKit::cut($d['title'] ?? ($ex['title'] ?? ''), 70)) ?></td>
        <td class="num"><?= isset($d['price']) ? money($d['price']) : ($ex ? '<span class="muted">' . money($ex['price']) . '</span>' : '—') ?></td>
        <td class="num"><?= isset($d['stock']) ? num($d['stock']) : ($ex ? '<span class="muted">' . num($ex['stock']) . '</span>' : '0') ?></td>
        <td class="num"><?= count($d['images'] ?? []) ?></td></tr>
    <?php endforeach; ?></tbody></table></div>
    <?php if ($ok > 12): ?><p class="muted sm"><?= e(t('Showing the first 12 of {n}.', ['n' => $ok])) ?></p><?php endif; ?>
  <?php endif; ?>
  <?php $bad = array_values(array_filter($plans, fn($p) => $p['plan']['action'] === 'error')); if ($bad): ?>
    <h4 style="margin:18px 0 8px"><?= t('Errors — these rows will be skipped') ?></h4>
    <ul class="imp-errs"><?php foreach (array_slice($bad, 0, 40) as $p): ?><li><b><?= e(t('Row {n}:', ['n' => $p['row']['line']])) ?></b> <?= e(implode(' ', $p['plan']['errors'])) ?></li><?php endforeach; ?></ul>
    <?php if (count($bad) > 40): ?><p class="muted sm"><?= e(t('…and {n} more.', ['n' => count($bad) - 40])) ?></p><?php endif; ?>
  <?php endif; ?>
  <?php $warn = []; foreach ($plans as $p) foreach ($p['plan']['warnings'] as $w) $warn[] = [$p['row']['line'], $w]; if ($warn): ?>
    <h4 style="margin:18px 0 8px"><?= t('Notes') ?></h4>
    <ul class="imp-errs warn"><?php foreach (array_slice($warn, 0, 15) as [$ln, $w]): ?><li><b><?= e(t('Row {n}:', ['n' => $ln])) ?></b> <?= e($w) ?></li><?php endforeach; ?></ul>
    <?php if (count($warn) > 15): ?><p class="muted sm"><?= e(t('…and {n} more.', ['n' => count($warn) - 15])) ?></p><?php endif; ?>
  <?php endif; ?>
  <p class="muted sm" style="margin-top:14px"><?= t('Images given as links are downloaded to Basebase, so large files take a few minutes — keep this page open.') ?></p>
  <div class="imp-actions">
    <a class="btn lg" href="/cabinet/import?t=<?= e($token) ?>"><?= t('Back to fields') ?></a>
    <?php if ($ok): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="do" value="run"><input type="hidden" name="t" value="<?= e($token) ?>"><button class="btn dark lg"><?= e(tn('Import {n} product', 'Import {n} products', $ok)) ?></button></form><?php endif; ?>
  </div>
</div>
<?php endif; ?>

<?php if ($step === 'run' && $job): $run = $job['run']; $pct = $run['total'] ? (int)floor($run['cursor'] * 100 / $run['total']) : 100; ?>
<div class="card imp-card">
  <h3><?= $run['done'] ? t('Import finished') : t('Importing…') ?></h3>
  <div class="imp-bar"><i style="width:<?= $pct ?>%"></i></div>
  <p class="muted"><?= e(t('{done} of {total} rows processed', ['done' => $run['cursor'], 'total' => $run['total']])) ?></p>
  <div class="imp-stats">
    <div><b><?= $run['created'] ?></b><span><?= t('created') ?></span></div><div><b><?= $run['updated'] ?></b><span><?= t('updated') ?></span></div>
    <div class="<?= $run['failed'] ? 'bad' : '' ?>"><b><?= $run['failed'] ?></b><span><?= t('skipped (errors)') ?></span></div><div><b><?= $run['img_fail'] ?></b><span><?= t('with image problems') ?></span></div>
  </div>
  <?php if ($run['errors']): ?><h4 style="margin:18px 0 8px"><?= t('Errors') ?></h4><ul class="imp-errs"><?php foreach (array_slice($run['errors'], 0, 100) as [$ln, $m]): ?><li><b><?= e(t('Row {n}:', ['n' => $ln])) ?></b> <?= e($m) ?></li><?php endforeach; ?></ul><?php endif; ?>
  <?php if ($run['done'] && $run['warnings']): ?><h4 style="margin:18px 0 8px"><?= t('Notes') ?></h4><ul class="imp-errs warn"><?php foreach (array_slice($run['warnings'], 0, 60) as [$ln, $m]): ?><li><b><?= e(t('Row {n}:', ['n' => $ln])) ?></b> <?= e($m) ?></li><?php endforeach; ?></ul><?php endif; ?>
  <?php if ($run['done']): ?>
    <div class="imp-actions"><a class="btn lg" href="/cabinet/import"><?= t('Import another file') ?></a><a class="btn gold lg" href="/cabinet/products"><?= t('Go to My products') ?></a></div>
  <?php else: ?>
    <form method="post" data-autorun><?= csrf_field() ?><input type="hidden" name="do" value="run"><input type="hidden" name="t" value="<?= e($token) ?>"><noscript><button class="btn dark"><?= t('Continue') ?></button></noscript></form>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php }, ['cabinet' => true]);
