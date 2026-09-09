<?php
// ============================================================
// SUPRAJIT INVENTORY APP — Configuration
// ============================================================

define('DB_HOST', getenv('MYSQLHOST') ?: getenv('DB_HOST') ?: 'localhost');
define('DB_PORT', getenv('MYSQLPORT') ?: getenv('DB_PORT') ?: '3306');
define('DB_NAME', getenv('MYSQLDATABASE') ?: getenv('DB_NAME') ?: 'suprajit_inventory');
define('DB_USER', getenv('MYSQLUSER') ?: getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('MYSQLPASSWORD') ?: getenv('DB_PASS') ?: '');
define('DB_CHARSET', 'utf8mb4');

define('APP_NAME',    'Suprajit Inventory');
define('APP_VERSION', '1.0.0');
define('APP_COMPANY', 'Suprajit Engineering Limited — Plant 6000');
define('TIMEZONE',    'Africa/Casablanca');

define('SESSION_LIFETIME', 8 * 3600); // 8 hours
define('SESSION_NAME', 'SINV_SESSION');

define('INVENTORY_PERIOD', 'September 2026');

date_default_timezone_set(TIMEZONE);

// ── DB Connection ─────────────────────────────────────────────────────────────
function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = "mysql:host=".DB_HOST.";port=".DB_PORT.";dbname=".DB_NAME.";charset=".DB_CHARSET;
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
    return $pdo;
}

// ── Session ───────────────────────────────────────────────────────────────────
function start_session(): void {
    ini_set('session.cookie_httponly', 1);
    ini_set('session.use_strict_mode', 1);
    session_name(SESSION_NAME);
    session_start();
}

// ── Auth helpers ──────────────────────────────────────────────────────────────
function current_user(): ?array {
    if (!isset($_SESSION['user_id'])) return null;
    $st = db()->prepare("SELECT * FROM users WHERE id=? AND active=1");
    $st->execute([$_SESSION['user_id']]);
    return $st->fetch() ?: null;
}

function require_login(): array {
    $u = current_user();
    if (!$u) { header('Location: /login.php'); exit; }
    return $u;
}

function require_admin(): array {
    $u = require_login();
    if ($u['role'] !== 'admin') { http_response_code(403); die('Forbidden'); }
    return $u;
}

function user_can(int $user_id, int $area_id, string $perm): bool {
    $st = db()->prepare(
        "SELECT $perm FROM user_area_permissions WHERE user_id=? AND area_id=?"
    );
    $st->execute([$user_id, $area_id]);
    $row = $st->fetch();
    return $row && $row[$perm];
}

function audit(int $user_id, string $action, ?int $record_id=null,
               ?string $label=null, ?string $field=null,
               ?string $old=null, ?string $new=null): void {
    db()->prepare(
        "INSERT INTO audit_log
         (inventory_record_id,label_id,action,field_changed,old_value,new_value,user_id,ip_address)
         VALUES (?,?,?,?,?,?,?,?)"
    )->execute([
        $record_id, $label, $action, $field, $old, $new,
        $user_id, $_SERVER['REMOTE_ADDR'] ?? null
    ]);
}

// ── JSON API helpers ──────────────────────────────────────────────────────────
function json_ok(mixed $data=null, string $msg=''): void {
    header('Content-Type: application/json');
    echo json_encode(['ok'=>true,'msg'=>$msg,'data'=>$data]);
    exit;
}

function json_err(string $msg, int $code=400): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode(['ok'=>false,'msg'=>$msg,'data'=>null]);
    exit;
}

function body(): array {
    $raw = file_get_contents('php://input');
    return json_decode($raw, true) ?? [];
}
