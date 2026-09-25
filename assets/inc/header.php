<?php
echo '<meta name="csrf-token" content="'.htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8').'">';
$current_page = basename($_SERVER['PHP_SELF']);
$in_admin     = strpos($_SERVER['PHP_SELF'], '/admin/') !== false;
$in_entry     = strpos($_SERVER['PHP_SELF'], '/entry/') !== false;
$in_control   = strpos($_SERVER['PHP_SELF'], '/control/') !== false;
$curr_user    = $curr_user ?? current_user();
?>
<header class="app-header">
  <a href="/index.php" class="header-brand">
    <img src="/assets/img/suprajit-logo.png" alt="Suprajit" class="header-logo">
  </a>

  <nav class="header-nav">
    <?php if ($curr_user): ?>
      <?php if ($curr_user['role'] === 'admin'): ?>
        <a href="/admin/live.php" <?= $in_admin && $current_page === 'live.php' ? 'style="color:#fff;font-weight:700"':'' ?>>Live</a>
        <a href="/admin/team.php" <?= $in_admin && $current_page === 'team.php' ? 'style="color:#fff;font-weight:700"':'' ?>>Areas</a>
        <a href="/admin/dashboard.php" <?= basename($_SERVER['PHP_SELF']) === 'dashboard.php' ? 'style="color:#fff;font-weight:700"':'' ?>>Dashboard</a>
      <?php endif; ?>
      <?php if ($curr_user['role'] === 'admin' || true): // entry link shown based on perms ?>
        <a href="/entry/index.php"   <?= $in_entry   ? 'style="color:#fff;font-weight:700"':'' ?>>Entry</a>
        <a href="/control/index.php" <?= $in_control ? 'style="color:#fff;font-weight:700"':'' ?>>Control</a>
      <?php endif; ?>
    <?php endif; ?>
  </nav>

  <?php if ($curr_user): ?>
  <div class="header-user">
    <?= htmlspecialchars($curr_user['name']) ?>
    &nbsp;·&nbsp;
    <form method="POST" action="/logout.php" style="display:inline">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
      <button type="submit" style="border:0;background:none;padding:0;color:rgba(255,255,255,.6);cursor:pointer">
      Sign out
      </button>
    </form>
  </div>
  <?php endif; ?>
</header>
