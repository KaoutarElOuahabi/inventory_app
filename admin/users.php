<?php
require_once __DIR__.'/../config.php';
start_session();
$user = require_admin();

$msg = $err = '';

// ── Handle POST ───────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verify_csrf_request();
    $act = $_POST['act'] ?? '';

    if ($act === 'create') {
        $name  = trim($_POST['name'] ?? '');
        $login = trim($_POST['login'] ?? '');
        $pass  = $_POST['password'] ?? '';
        $role  = in_array($_POST['role']??'',['admin','user']) ? $_POST['role'] : 'user';
        if ($name && $login && $pass) {
            try {
                db()->prepare("INSERT INTO users (name,login,password,role) VALUES (?,?,?,?)")
                    ->execute([$name,$login,password_hash($pass,PASSWORD_DEFAULT),$role]);
                $uid = db()->lastInsertId();
                audit($user['id'],'USER_CREATE',null,null,'user_id',null,(string)$uid);
                $msg = "User '$name' created.";
            } catch (\PDOException $e) {
                $err = 'Login already exists.';
            }
        } else { $err = 'All fields required.'; }
    }

    if ($act === 'toggle') {
        $tid = (int)($_POST['user_id'] ?? 0);
        if ($tid && $tid !== $user['id']) {
            $st = db()->prepare("SELECT active FROM users WHERE id=?");
            $st->execute([$tid]); $u2 = $st->fetch();
            $new = $u2 ? ($u2['active'] ? 0 : 1) : 1;
            db()->prepare("UPDATE users SET active=? WHERE id=?")->execute([$new,$tid]);
            audit($user['id'],'USER_TOGGLE',null,null,'active',(string)(!$new),(string)$new);
            $msg = 'User status updated.';
        }
    }

    if ($act === 'update_user') {
      $tid = (int)($_POST['user_id'] ?? 0);
      $name = trim($_POST['name'] ?? '');
      $login = trim($_POST['login'] ?? '');
      if (!$tid || !$name || !$login) {
        $err = 'Name and username are required.';
      } else {
        try {
          db()->prepare("UPDATE users SET name=?, login=? WHERE id=?")
            ->execute([$name, $login, $tid]);
          audit($user['id'], 'USER_UPDATE', null, null, 'user_id', null, (string)$tid);
          $msg = 'User details updated.';
        } catch (\PDOException $e) {
          $err = 'Username already exists.';
        }
      }
    }

    if ($act === 'reset_password') {
      $tid = (int)($_POST['user_id'] ?? 0);
      $new_password = $_POST['new_password'] ?? '';
      if (!$tid || strlen($new_password) < 8) {
        $err = 'New password must contain at least 8 characters.';
      } else {
        db()->prepare("UPDATE users SET password=? WHERE id=?")
          ->execute([password_hash($new_password, PASSWORD_DEFAULT), $tid]);
        audit($user['id'], 'USER_PASSWORD_RESET', null, null, 'user_id', null, (string)$tid);
        $msg = 'Password updated. The user can log in with the new password.';
      }
    }

    if ($act === 'set_perm') {
        $tid   = (int)$_POST['user_id'];
        $areas = db()->query("SELECT id FROM areas WHERE active=1")->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($areas as $aid) {
            $entry = isset($_POST["entry_$aid"]) ? 1 : 0;
            $ctrl  = isset($_POST["ctrl_$aid"])  ? 1 : 0;
            db()->prepare("
                INSERT INTO user_area_permissions (user_id,area_id,can_data_entry,can_control)
                VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE can_data_entry=?,can_control=?
            ")->execute([$tid,$aid,$entry,$ctrl,$entry,$ctrl]);
        }
        audit($user['id'],'PERM_UPDATE',null,null,'user_id',null,(string)$tid);
        $msg = 'Permissions updated.';
    }
}

$users_list = db()->query("SELECT * FROM users ORDER BY role,name")->fetchAll();
$areas_list = db()->query("SELECT * FROM areas WHERE active=1 ORDER BY area_name")->fetchAll();

$totals = db()->query("
    SELECT COUNT(*) AS total,
           COALESCE(SUM(u.active=1), 0) AS active,
           COALESCE(SUM(u.active=0), 0) AS inactive,
           COALESCE(SUM(u.role='admin'), 0) AS admins,
           COALESCE(SUM(u.active=1 AND p.entry_areas > 0), 0) AS with_entry,
           COALESCE(SUM(u.active=1 AND p.ctrl_areas > 0), 0) AS with_control,
           COALESCE(SUM(u.active=1 AND u.role='user' AND COALESCE(p.entry_areas,0)=0 AND COALESCE(p.ctrl_areas,0)=0), 0) AS unassigned,
           COALESCE(SUM(u.last_login >= CURDATE()), 0) AS today
    FROM users u
    LEFT JOIN (SELECT user_id, SUM(can_data_entry=1) AS entry_areas, SUM(can_control=1) AS ctrl_areas
               FROM user_area_permissions GROUP BY user_id) p ON p.user_id=u.id
")->fetch();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Users — <?= APP_NAME ?></title>
<link rel="stylesheet" href="/assets/css/app.css">
<link rel="icon" type="image/png" href="/assets/img/suprajit-swirl.png">
</head>
<body>
<?php include __DIR__.'/../assets/inc/header.php'; ?>
<main class="admin-main">
  <div class="page-title">User Management
    <a href="/admin/team.php" class="btn btn-outline btn-sm">Areas heatmap →</a>
  </div>

  <div class="kpi-grid">
    <div class="kpi-card"><div class="kpi-value"><?= (int)$totals['total'] ?></div><div class="kpi-label">Total users</div></div>
    <div class="kpi-card kpi-card--green"><div class="kpi-value"><?= (int)$totals['active'] ?></div><div class="kpi-label">Active</div></div>
    <div class="kpi-card kpi-card--blue"><div class="kpi-value"><?= (int)$totals['with_entry'] ?></div><div class="kpi-label">With entry rights</div></div>
    <div class="kpi-card kpi-card--blue"><div class="kpi-value"><?= (int)$totals['with_control'] ?></div><div class="kpi-label">With control rights</div></div>
    <div class="kpi-card kpi-card--orange"><div class="kpi-value"><?= (int)$totals['unassigned'] ?></div><div class="kpi-label">Active, no area</div></div>
    <div class="kpi-card"><div class="kpi-value"><?= (int)$totals['today'] ?></div><div class="kpi-label">Logged in today</div></div>
    <div class="kpi-card kpi-card--red"><div class="kpi-value"><?= (int)$totals['inactive'] ?></div><div class="kpi-label">Inactive</div></div>
  </div>

  <?php if ($msg): ?><div class="alert alert-success"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
  <?php if ($err): ?><div class="alert alert-error"><?= htmlspecialchars($err) ?></div><?php endif; ?>

  <!-- Create user -->
  <details class="collapsible">
    <summary class="collapsible-title">➕ Create New User</summary>
    <form method="POST" class="inline-form">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
      <input type="hidden" name="act" value="create">
      <div class="inline-form-fields">
        <input type="text"     name="name"     placeholder="Full Name"  class="form-input" required>
        <input type="text"     name="login"    placeholder="Username"   class="form-input" required>
        <input type="password" name="password" placeholder="Password"   class="form-input" required>
        <select name="role" class="form-input">
          <option value="user">User</option>
          <option value="admin">Admin</option>
        </select>
        <button type="submit" class="btn btn-primary">Create</button>
      </div>
    </form>
  </details>

  <!-- Users table -->
  <div class="table-wrap mt">
  <table class="data-table">
    <thead>
      <tr>
        <th>Name</th><th>Username</th><th>Role</th>
        <th>Status</th><th>Last Login</th><th>Actions</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($users_list as $u): ?>
    <tr class="<?= !$u['active']?'row-inactive':'' ?>">
      <td><b><?= htmlspecialchars($u['name']) ?></b></td>
      <td><?= htmlspecialchars($u['login']) ?></td>
      <td><span class="badge <?= $u['role']==='admin'?'badge--blue':'badge--gray' ?>"><?= $u['role'] ?></span></td>
      <td><?= $u['active'] ? '<span class="badge badge--green">Active</span>' : '<span class="badge">Inactive</span>' ?></td>
      <td><?= $u['last_login'] ?? 'Never' ?></td>
      <td class="td-actions">
        <details class="user-edit">
          <summary class="btn btn-outline btn-xs">Edit</summary>
          <form method="POST" class="user-edit-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
            <input type="hidden" name="act" value="update_user">
            <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
            <input type="text" name="name" value="<?= htmlspecialchars($u['name']) ?>" class="form-input" placeholder="Full name" required>
            <input type="text" name="login" value="<?= htmlspecialchars($u['login']) ?>" class="form-input" placeholder="Username" required>
            <button class="btn btn-primary btn-xs" type="submit">Save</button>
          </form>
        </details>
        <?php if ($u['id'] !== $user['id']): ?>
        <form method="POST" style="display:inline">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
          <input type="hidden" name="act" value="toggle">
          <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
          <button class="btn btn-outline btn-xs" type="submit">
            <?= $u['active'] ? 'Deactivate' : 'Activate' ?>
          </button>
        </form>
        <?php endif; ?>
        <button class="btn btn-outline btn-xs"
                onclick="togglePerm(<?= $u['id'] ?>, '<?= htmlspecialchars($u['name']) ?>')">
          Permissions
        </button>
        <?php if ($u['id'] !== $user['id']): ?>
        <details class="password-reset">
          <summary class="btn btn-outline btn-xs">Reset password</summary>
          <form method="POST" class="password-reset-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
            <input type="hidden" name="act" value="reset_password">
            <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
            <input type="password" name="new_password" class="form-input" minlength="8" placeholder="New password" required>
            <button class="btn btn-primary btn-xs" type="submit">Save</button>
          </form>
        </details>
        <?php endif; ?>
      </td>
    </tr>
    <!-- Permissions panel (hidden) -->
    <tr id="perm-row-<?= $u['id'] ?>" class="perm-row hidden">
      <td colspan="6">
        <form method="POST" class="perm-form">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
          <input type="hidden" name="act" value="set_perm">
          <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
          <div class="perm-title">Permissions for <?= htmlspecialchars($u['name']) ?></div>
          <p class="perm-help">Select every area this user should work in. To move the user, clear the old area, select the new area, then save.</p>
          <?php
          $perm_st = db()->prepare("SELECT * FROM user_area_permissions WHERE user_id=?");
          $perm_st->execute([$u['id']]);
          $user_perms = [];
          foreach ($perm_st->fetchAll() as $p) $user_perms[$p['area_id']] = $p;
          ?>
          <div class="perm-grid">
            <?php foreach ($areas_list as $a): $p = $user_perms[$a['id']] ?? []; ?>
            <div class="perm-area-block">
              <div class="perm-area-name"><?= htmlspecialchars($a['area_name']) ?></div>
              <label class="perm-check">
                <input type="checkbox" name="entry_<?= $a['id'] ?>"
                       <?= ($p['can_data_entry'] ?? 0) ? 'checked' : '' ?>>
                Data Entry
              </label>
              <label class="perm-check">
                <input type="checkbox" name="ctrl_<?= $a['id'] ?>"
                       <?= ($p['can_control'] ?? 0) ? 'checked' : '' ?>>
                Control
              </label>
            </div>
            <?php endforeach; ?>
          </div>
          <button type="submit" class="btn btn-primary btn-sm mt">Save Permissions</button>
        </form>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</main>
<script src="/assets/js/app.js"></script>
<script>
function togglePerm(uid, name) {
  const row = document.getElementById('perm-row-' + uid);
  row.classList.toggle('hidden');
}
</script>
</body>
</html>
