<?php
require_once __DIR__.'/config.php';
start_session();
if (current_user()) { header('Location: /index.php'); exit; }

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verify_csrf_request();
  $attempts = $_SESSION['login_attempts'] ?? ['count' => 0, 'started' => time()];
  if (time() - $attempts['started'] > 60) $attempts = ['count' => 0, 'started' => time()];
  if ($attempts['count'] >= 5) $error = 'Too many failed attempts. Please wait one minute.';
    $login = trim($_POST['login'] ?? '');
    $pass  = $_POST['password'] ?? '';
  if (!$error && $login && $pass) {
        $st = db()->prepare("SELECT * FROM users WHERE login=? AND active=1");
        $st->execute([$login]);
        $u = $st->fetch();
        if ($u && password_verify($pass, $u['password'])) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = $u['id'];
            db()->prepare("UPDATE users SET last_login=NOW() WHERE id=?")->execute([$u['id']]);
            audit($u['id'], 'LOGIN');
            header('Location: '.($u['role'] === 'admin' ? '/admin/dashboard.php' : '/index.php')); exit;
        }
    }
    if (!$error) {
      $attempts['count']++;
      $_SESSION['login_attempts'] = $attempts;
      $error = 'Invalid username or password.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Login — Suprajit Inventory</title>
<link rel="stylesheet" href="/assets/css/app.css">
<link rel="icon" type="image/png" href="/assets/img/suprajit-swirl.png">
</head>
<body class="login-page">
<div class="login-wrap">
  <div class="login-logo">
    <img src="/assets/img/suprajit-swirl.png" alt="Suprajit" class="login-swirl">
    <div>
      <div class="login-sub">Physical Inventory — <?= INVENTORY_PERIOD ?></div>
    </div>
  </div>

  <?php if ($error): ?>
  <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
  <?php endif; ?>

  <form method="POST" class="login-form" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
    <div class="field">
      <label>Username</label>
      <input type="text" name="login" autofocus required
             placeholder="Enter your username"
             value="<?= htmlspecialchars($_POST['login'] ?? '') ?>">
    </div>
    <div class="field">
      <label>Password</label>
      <input type="password" name="password" required placeholder="Enter your password">
    </div>
    <button type="submit" class="btn btn-primary btn-full btn-lg">Sign In</button>
  </form>
  <p class="login-footer"><?= APP_COMPANY ?></p>
</div>
</body>
</html>
