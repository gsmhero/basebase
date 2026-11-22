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
$choices = ['as_is' => 'As is', 'title' => $cat['fields']['title']['label'], 'sku' => $cat['fields']['sku']['label'], 'images' => $cat['fields']['images']['label'],
    'price' => $cat['fields']['price']['label'], 'promo' => $cat['fields']['promo']['label'], 'stock' => $cat['fields']['stock']['label'], 'category' => $cat['fields']['category']['label'],
    'short' => $cat['fields']['short']['label'], 'desc' => $cat['fields']['desc']['label'], 'custom' => 'Custom', 'skip' => 'Skip column'];

$token = (string)($_POST['t'] ?? $_GET['t'] ?? '');
$job = $token !== '' ? BbImport::load($vid, $token) : null;
if ($token !== '' && !$job) { flash('This import session has expired. Please upload the file again.', 'warn'); $token = ''; }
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
    if (!$f || ($f['error'] ?? 4) === UPLOAD_ERR_NO_FILE) flash('Choose a file first.', 'bad');
    elseif (($f['error'] ?? 0) !== UPLOAD_ERR_OK || $f['size'] > SheetReader::MAX_BYTES) flash('The file is too large (max ' . (SheetReader::MAX_BYTES >> 20) . ' MB) or the upload failed.', 'bad');
    elseif (!in_array($ext, ['xlsx', 'xlsm', 'csv', 'txt', 'tsv'], true)) flash('Upload an .xlsx or .csv file.', 'bad');
    else {
        try {
            $sheets = SheetReader::read($f['tmp_name'], $f['name']);
            $t = ImportKit::detect($sheets, $cat);
            if (!$t) throw new RuntimeException('We could not find a table with column headers in this file.');
            if (count($t['rows']) > ImportKit::MAX_ROWS) throw new RuntimeException('The file has ' . count($t['rows']) . ' product rows; the limit is ' . ImportKit::MAX_ROWS . ' per import. Split the file and import the parts one by one.');
            if (!$t['rows']) throw new RuntimeException('The table has headers but no product rows.');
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
    flash('Import cancelled.');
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
        if (!$t || !$t['rows']) throw new RuntimeException('There are no product rows below that header row.');
        if (count($t['rows']) > ImportKit::MAX_ROWS) throw new RuntimeException('Too many rows (limit ' . ImportKit::MAX_ROWS . ').');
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
        if (isset($dupe[$r['line']])) { $plans[] = ['row' => $r, 'plan' => ['action' => 'error', 'errors' => ['Duplicate SKU: the same SKU is already in row ' . $dupe[$r['line']] . ' of this file.'], 'warnings' => [], 'd' => []], 'ex' => null]; continue; }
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
            q('INSERT INTO import_templates (vendor_id, name, signature, mapping) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE name = VALUES(name), mapping = VALUES(mapping)', [$vid, mb_substr($nm, 0, 190) ?: 'Template', $sig, json_encode($tm, JSON_UNESCAPED_UNICODE)]);
            flash('Mapping saved as a template. It will be applied automatically to files with the same columns.');
        }
    }
    $rows = ImportKit::extract($job['table'], $job['choice'], $cat);
    $dupe = BbImport::duplicates($rows);
    $t0 = microtime(true);
    while ($run['cursor'] < count($rows) && microtime(true) - $t0 < BbImport::TIME_BUDGET) {
        $r = $rows[$run['cursor']++];
        if (isset($dupe[$r['line']])) { $run['failed']++; if (count($run['errors']) < 300) $run['errors'][] = [$r['line'], 'Duplicate SKU: the same SKU is already in row ' . $dupe[$r['line']] . ' of this file.']; continue; }
        try {
            $ex = BbImport::find($vid, $r);
            $plan = BbImport::plan($r, $ex, $job['opts'], [BbImport::class, 'categoryId']);
            if ($plan['action'] === 'error') { $run['failed']++; if (count($run['errors']) < 300) $run['errors'][] = [$r['line'], implode(' ', $plan['errors'])]; continue; }
            $res = BbImport::apply($vid, $plan, $ex, $job['opts']);
            $res['created'] ? $run['created']++ : $run['updated']++;
            foreach ($plan['warnings'] as $w) if (count($run['warnings']) < 300) $run['warnings'][] = [$r['line'], $w];
            if ($res['images_ok'] === false) { $run['img_fail']++; if (count($run['warnings']) < 300) $run['warnings'][] = [$r['line'], 'Some images could not be downloaded (the link may be private or expired). Re-import to try again.']; }
        } catch (Throwable $e) {
            $run['failed']++; if (count($run['errors']) < 300) $run['errors'][] = [$r['line'], 'Could not be saved.'];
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

layout('Import products', function () use ($job, $token, $step, $choices, $cat, $templates, $vid) {
    $fileName = $job['name'] ?? '';
?>
<div class="card-h"><div><div class="crumbs" style="margin:0"><a href="/cabinet/products">My products</a> /</div><h2 style="margin:0">Import products</h2></div></div>

<?php if ($step === 'upload' || $step === 'map'): ?>
<form method="post" enctype="multipart/form-data" class="imp-up" id="imp-up"><?= csrf_field() ?><input type="hidden" name="do" value="upload">
  <div class="imp-row">
    <label class="btn dark lg imp-pick"><?= ico('upload', 18) ?> Upload file<input type="file" name="file" accept=".xlsx,.xlsm,.csv,.txt,.tsv" data-pick="#imp-name" hidden></label>
    <div class="muted sm imp-hint">Upload xlsx, csv file<br>exported from Your Online store (OZON, WB, Yandex)</div>
  </div>
  <div class="imp-row">
    <div class="imp-name" id="imp-name"><?= $fileName !== '' ? e($fileName) : '<span class="muted">No file chosen</span>' ?></div>
    <button class="btn dark lg"><?= $job ? 'Upload another file' : 'Start Import' ?></button>
  </div>
  <p class="muted sm" style="margin:6px 0 0">.xlsx or .csv (UTF-8 or Windows-1251, comma / semicolon / tab), up to <?= SheetReader::MAX_BYTES >> 20 ?> MB and <?= ImportKit::MAX_ROWS ?> products. Products are matched by SKU (Article), so importing the same file again updates them instead of duplicating.</p>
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
  <h3>Fields Converter</h3>
  <p class="muted sm" style="margin:4px 0 14px"><?= count($t['rows']) ?> product rows found on sheet “<?= e($t['sheet']) ?>”, headers in row <?= $t['header_row'] + 1 ?>.
    <?php if ($tpl): ?><span class="badge ok">Template “<?= e($tpl['name']) ?>” applied</span><?php else: ?>Fields were matched automatically — please check them.<?php endif; ?></p>
  <?php $visible = array_filter($job['sheets'], fn($s) => !$s['hidden'] && $s['rows'] > 0); ?>
  <form method="post" class="imp-reparse"><?= csrf_field() ?><input type="hidden" name="do" value="reparse"><input type="hidden" name="t" value="<?= e($token) ?>">
    <?php if (count($visible) > 1): ?><label>Sheet <select name="sheet"><?php foreach ($job['sheets'] as $i => $s): if ($s['hidden'] || $s['rows'] < 1) continue; ?><option value="<?= $i ?>" <?= $i === $t['sheetIndex'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></label>
    <?php else: ?><input type="hidden" name="sheet" value="<?= (int)$t['sheetIndex'] ?>"><?php endif; ?>
    <label>Header row <input type="number" name="header_row" min="1" max="50" value="<?= $t['header_row'] + 1 ?>"></label>
    <button class="btn sm">Re-read</button>
  </form>

  <form method="post" id="imp-map"><?= csrf_field() ?><input type="hidden" name="do" value="preview"><input type="hidden" name="t" value="<?= e($token) ?>">
    <div class="imp-scroll"><table class="tbl imp-tbl">
      <thead><tr><th>Uploaded Field name</th><th>Example</th><th>Matching field</th><th style="text-align:center">Add to Template</th><th>Custom Name</th></tr></thead>
      <tbody>
      <?php foreach ($headers as $c => $h): $ch = $choice[$c] ?? ['field' => 'as_is', 'name' => '']; ?>
        <tr><td><b><?= e(ImportKit::label($h) ?: 'Column ' . ($c + 1)) ?></b></td>
          <td class="muted sm imp-ex"><?= e(ImportKit::cut((string)($sample[$c] ?? ''), 60)) ?></td>
          <td><select name="field[<?= $c ?>]"><?php foreach ($choices as $k => $lbl): ?><option value="<?= $k ?>" <?= $ch['field'] === $k ? 'selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?></select></td>
          <td style="text-align:center"><input type="checkbox" name="tpl[<?= $c ?>]" value="1" <?= !empty($ticked[$c]) ? 'checked' : '' ?>></td>
          <td><input type="text" name="name[<?= $c ?>]" value="<?= e($ch['name']) ?>" maxlength="120" placeholder="<?= $ch['field'] === 'custom' ? 'Name' : '' ?>"></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <p class="muted sm" style="margin:12px 0 0"><b>As is</b> keeps the column as a product characteristic with the same name · <b>Custom</b> keeps it under the name you type · <b>Skip column</b> ignores it. Tick <b>Add to Template</b> to remember a column's choice for next time.</p>
    <div class="grid2" style="margin-top:14px">
      <label class="fld"><span>New products are</span><select name="status"><option value="active" <?= ($job['opts']['status'] ?? 'active') === 'active' ? 'selected' : '' ?>>Active — visible in the catalog</option><option value="draft" <?= ($job['opts']['status'] ?? '') === 'draft' ? 'selected' : '' ?>>Draft — hidden until you publish</option></select></label>
      <label class="fld"><span>Template name (used if any column is ticked)</span><input type="text" name="tpl_name" value="<?= e($tplName) ?>" maxlength="190"></label>
    </div>
    <div class="imp-actions">
      <button class="btn lg" type="submit" form="imp-cancel">Cancel</button>
      <button class="btn dark lg">Finish Import</button>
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
    $labels = ['title' => 'Name', 'sku' => 'SKU', 'price' => 'Price', 'stock' => 'Stock'];
?>
<div class="card imp-card">
  <h3>Check before importing</h3>
  <div class="imp-stats">
    <div><b><?= $n['create'] ?></b><span>new products</span></div>
    <div><b><?= $n['update'] ?></b><span>will be updated (same SKU)</span></div>
    <div class="<?= $n['error'] ? 'bad' : '' ?>"><b><?= $n['error'] ?></b><span>rows with errors (skipped)</span></div>
    <div><b><?= $n['warn'] ?></b><span>rows with notes</span></div>
  </div>
  <?php if ($ok): ?><div class="imp-scroll"><table class="tbl"><thead><tr><th>Row</th><th>Action</th><th>SKU</th><th>Name</th><th class="num">Price</th><th class="num">Stock</th><th class="num">Images</th></tr></thead><tbody>
    <?php $shown = 0; foreach ($plans as $p): if ($p['plan']['action'] === 'error') continue; if (++$shown > 12) break; $d = $p['plan']['d']; $ex = $p['ex']; ?>
      <tr><td><?= $p['row']['line'] ?></td><td><?= $p['plan']['action'] === 'create' ? '<span class="badge ok">New</span>' : '<span class="badge info">Update</span>' ?></td>
        <td><?= e($d['sku'] ?? ($ex['sku'] ?? '—')) ?></td><td><?= e(ImportKit::cut($d['title'] ?? ($ex['title'] ?? ''), 70)) ?></td>
        <td class="num"><?= isset($d['price']) ? money($d['price']) : ($ex ? '<span class="muted">' . money($ex['price']) . '</span>' : '—') ?></td>
        <td class="num"><?= isset($d['stock']) ? num($d['stock']) : ($ex ? '<span class="muted">' . num($ex['stock']) . '</span>' : '0') ?></td>
        <td class="num"><?= count($d['images'] ?? []) ?></td></tr>
    <?php endforeach; ?></tbody></table></div>
    <?php if ($ok > 12): ?><p class="muted sm">Showing the first 12 of <?= $ok ?>.</p><?php endif; ?>
  <?php endif; ?>
  <?php $bad = array_values(array_filter($plans, fn($p) => $p['plan']['action'] === 'error')); if ($bad): ?>
    <h4 style="margin:18px 0 8px">Errors — these rows will be skipped</h4>
    <ul class="imp-errs"><?php foreach (array_slice($bad, 0, 40) as $p): ?><li><b>Row <?= $p['row']['line'] ?>:</b> <?= e(implode(' ', $p['plan']['errors'])) ?></li><?php endforeach; ?></ul>
    <?php if (count($bad) > 40): ?><p class="muted sm">…and <?= count($bad) - 40 ?> more.</p><?php endif; ?>
  <?php endif; ?>
  <?php $warn = []; foreach ($plans as $p) foreach ($p['plan']['warnings'] as $w) $warn[] = [$p['row']['line'], $w]; if ($warn): ?>
    <h4 style="margin:18px 0 8px">Notes</h4>
    <ul class="imp-errs warn"><?php foreach (array_slice($warn, 0, 15) as [$ln, $w]): ?><li><b>Row <?= $ln ?>:</b> <?= e($w) ?></li><?php endforeach; ?></ul>
    <?php if (count($warn) > 15): ?><p class="muted sm">…and <?= count($warn) - 15 ?> more.</p><?php endif; ?>
  <?php endif; ?>
  <p class="muted sm" style="margin-top:14px">Images given as links are downloaded to Basebase, so large files take a few minutes — keep this page open.</p>
  <div class="imp-actions">
    <a class="btn lg" href="/cabinet/import?t=<?= e($token) ?>">Back to fields</a>
    <?php if ($ok): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="do" value="run"><input type="hidden" name="t" value="<?= e($token) ?>"><button class="btn dark lg">Import <?= $ok ?> product<?= $ok === 1 ? '' : 's' ?></button></form><?php endif; ?>
  </div>
</div>
<?php endif; ?>

<?php if ($step === 'run' && $job): $run = $job['run']; $pct = $run['total'] ? (int)floor($run['cursor'] * 100 / $run['total']) : 100; ?>
<div class="card imp-card">
  <h3><?= $run['done'] ? 'Import finished' : 'Importing…' ?></h3>
  <div class="imp-bar"><i style="width:<?= $pct ?>%"></i></div>
  <p class="muted"><?= $run['cursor'] ?> of <?= $run['total'] ?> rows processed</p>
  <div class="imp-stats">
    <div><b><?= $run['created'] ?></b><span>created</span></div><div><b><?= $run['updated'] ?></b><span>updated</span></div>
    <div class="<?= $run['failed'] ? 'bad' : '' ?>"><b><?= $run['failed'] ?></b><span>skipped (errors)</span></div><div><b><?= $run['img_fail'] ?></b><span>with image problems</span></div>
  </div>
  <?php if ($run['errors']): ?><h4 style="margin:18px 0 8px">Errors</h4><ul class="imp-errs"><?php foreach (array_slice($run['errors'], 0, 100) as [$ln, $m]): ?><li><b>Row <?= $ln ?>:</b> <?= e($m) ?></li><?php endforeach; ?></ul><?php endif; ?>
  <?php if ($run['done'] && $run['warnings']): ?><h4 style="margin:18px 0 8px">Notes</h4><ul class="imp-errs warn"><?php foreach (array_slice($run['warnings'], 0, 60) as [$ln, $m]): ?><li><b>Row <?= $ln ?>:</b> <?= e($m) ?></li><?php endforeach; ?></ul><?php endif; ?>
  <?php if ($run['done']): ?>
    <div class="imp-actions"><a class="btn lg" href="/cabinet/import">Import another file</a><a class="btn gold lg" href="/cabinet/products">Go to My products</a></div>
  <?php else: ?>
    <form method="post" data-autorun><?= csrf_field() ?><input type="hidden" name="do" value="run"><input type="hidden" name="t" value="<?= e($token) ?>"><noscript><button class="btn dark">Continue</button></noscript></form>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php }, ['cabinet' => true]);
