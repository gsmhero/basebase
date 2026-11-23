<?php
if (me()) redirect('/cabinet');
$err = '';
$as = $_POST['role'] ?? ($_GET['as'] ?? 'vendor');
if (!in_array($as, ['vendor', 'supplier', 'agent', 'customer'], true)) $as = 'vendor';
if (is_post()) {
    csrf_check();
    $email = mb_strtolower(trim((string)($_POST['email'] ?? '')));
    $name = trim((string)($_POST['name'] ?? ''));
    $pass = (string)($_POST['password'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $err = t('Enter a valid email.');
    elseif ($name === '') $err = t('Enter your name.');
    elseif (mb_strlen($pass) < 8) $err = t('Password must be at least 8 characters.');
    elseif (($ex = row('SELECT id, is_guest FROM users WHERE email = ?', [$email])) && !$ex['is_guest']) $err = t('This email is already registered.');
    else {
        $role = $email === mb_strtolower(env('ADMIN_EMAIL', 'admin@basebase.ru')) ? 'admin' : $as;
        if ($ex) { // claim the account created by a guest checkout: keeps the orders placed earlier
            $uid = (int)$ex['id'];
            q('UPDATE users SET name = ?, password_hash = ?, role = ?, is_guest = 0, last_seen = NOW() WHERE id = ?', [$name, password_hash($pass, PASSWORD_DEFAULT), $role, $uid]);
        } else {
            q('INSERT INTO users (email, name, password_hash, role, last_seen) VALUES (?,?,?,?,NOW())', [$email, $name, password_hash($pass, PASSWORD_DEFAULT), $role]);
            $uid = (int)db()->lastInsertId();
        }
        if ($role !== 'customer') make_vendor($uid, trim((string)($_POST['shop'] ?? '')) ?: $name);
        session_regenerate_id(true);
        $_SESSION['uid'] = $uid;
        flash($role === 'admin' ? t('Welcome, Site Admin! You have full access.') : t('Account created. Welcome to basebase!'));
        redirect($role === 'supplier' ? '/cabinet/products/new' : ($role === 'vendor' ? '/products' : ($role === 'agent' ? '/cabinet/agent' : '/cabinet')));
    }
}
layout(t('Register'), function () use ($err, $as) { ?>
<div class="wrap"><div class="auth-card"><div class="card">
  <h2><?= t('Create account') ?></h2><p class="muted"><?= t('Choose how you want to use basebase.') ?></p>
  <?php if ($err): ?><div class="flash bad" style="margin-bottom:14px"><?= e($err) ?></div><?php endif; ?>
  <form method="post"><?= csrf_field() ?>
    <div class="seg">
      <label><input type="radio" name="role" value="vendor" <?= $as === 'vendor' ? 'checked' : '' ?>><span><?= t('Reseller') ?><small><?= t('collect &amp; earn') ?></small></span></label>
      <label><input type="radio" name="role" value="supplier" <?= $as === 'supplier' ? 'checked' : '' ?>><span><?= t('Supplier') ?><small><?= t('list products') ?></small></span></label>
      <label><input type="radio" name="role" value="agent" <?= $as === 'agent' ? 'checked' : '' ?>><span><?= t('Agent') ?><small><?= t('partner site') ?></small></span></label>
      <label><input type="radio" name="role" value="customer" <?= $as === 'customer' ? 'checked' : '' ?>><span><?= t('Customer') ?><small><?= t('just buy') ?></small></span></label>
    </div>
    <?= field(t('Your name'), 'name', $_POST['name'] ?? '', 'text', 'required autocomplete="name"') ?>
    <?= field(t('Shop / blog name (optional)'), 'shop', $_POST['shop'] ?? '') ?>
    <?= field(t('Email'), 'email', $_POST['email'] ?? '', 'email', 'required autocomplete="username"') ?>
    <?= field(t('Password (min 8 characters)'), 'password', '', 'password', 'required minlength="8" autocomplete="new-password"') ?>
    <button class="btn gold block lg"><?= t('Create account') ?></button>
  </form>
  <p class="muted center" style="margin:18px 0 0"><?= t('Already registered?') ?> <a class="link" href="/login" style="color:var(--accent-d)"><?= t('Sign in') ?></a></p>
</div></div></div>
<?php });
