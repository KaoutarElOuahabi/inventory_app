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

// Labels really expected to be counted; the overall Entry % is measured against this
// instead of the generated ranges, which are larger than needed.
define('EXPECTED_LABELS', 6000);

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
    ini_set('session.cookie_secure', (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 1 : 0);
    ini_set('session.cookie_samesite', 'Lax');
    ini_set('session.use_strict_mode', 1);
    session_name(SESSION_NAME);
    session_start();
    if (isset($_SESSION['last_activity']) && time() - $_SESSION['last_activity'] > SESSION_LIFETIME) {
        $_SESSION = [];
        session_destroy();
        session_start();
    }
    $_SESSION['last_activity'] = time();
    $token = csrf_token();
    setcookie('SINV_CSRF', $token, [
        'expires' => 0,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => false,
        'samesite' => 'Lax',
    ]);
}

function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf_request(): void {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
    if (!$token || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        if (str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
            json_err('Invalid CSRF token.', 403);
        }
        http_response_code(403);
        die('Invalid CSRF token.');
    }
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

function active_part(int $part_id, string $part_number, string $unit): ?array {
    $st = db()->prepare('SELECT * FROM part_master WHERE id=? AND active=1');
    $st->execute([$part_id]);
    $part = $st->fetch();
    if (!$part || $part['part_number'] !== $part_number || $part['unit'] !== $unit) return null;
    return $part;
}

function valid_quantity(string $quantity, bool $allow_decimal): bool {
    return (bool)preg_match($allow_decimal ? '/^\d+(?:\.\d)?$/' : '/^\d+$/', $quantity);
}

const PIECE_UNITS = ['PCS', 'PC', 'PCE', 'ST', 'STK', 'STCK', 'STUECK', 'STÜCK', 'EA', 'EACH'];

// Maps SAP/German piece aliases (ST, STK, EA…) to PCS; other units are kept as-is.
function normalize_unit(string $unit): string {
    $unit = strtoupper(trim($unit));
    return in_array($unit, PIECE_UNITS, true) ? 'PCS' : $unit;
}

function unit_is_piece(string $unit): bool {
    return in_array(strtoupper(trim($unit)), PIECE_UNITS, true);
}

// Units counted in whole numbers: pieces and rolls. Every other unit (M, KG, L…) takes 1 decimal.
const WHOLE_UNITS = [...PIECE_UNITS, 'ROL'];

function unit_is_whole(string $unit): bool {
    return in_array(strtoupper(trim($unit)), WHOLE_UNITS, true);
}

function valid_quantity_for_unit(string $quantity, string $unit): bool {
    return valid_quantity($quantity, !unit_is_whole($unit));
}

function quantity_error(string $unit): string {
    return unit_is_whole($unit) ? "$unit: whole numbers only (no decimals)." : "$unit: max. 1 decimal (e.g. 1,3).";
}
