<?php
/** ExpiryGuard shared helpers. All data access goes through database functions and procedures. */
if (is_file($envFile = __DIR__ . '/../.env')) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
        [$k, $v] = array_map('trim', explode('=', $line, 2));
        $v = trim($v, "\"'");
        if ($k !== '' && getenv($k) === false) putenv("$k=$v");
    }
}
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

// username => [app_users.user_id, PostgreSQL login role]. Password = that role's DB password (demo-grade auth).
const USERS = ['owner01' => [1, 'app_owner'], 'staff01' => [2, 'app_staff'],
               'staff02' => [3, 'app_staff'], 'manager01' => [4, 'app_manager']];
const SECTIONS = ['dashboard' => '/index.php', 'products' => '/products.php', 'batches' => '/batches.php',
                  'transactions' => '/transactions.php', 'reports' => '/report.php'];
const PAGE_SIZE = 25;

set_exception_handler(function (Throwable $e) {
    $isDbConn = $e instanceof PDOException && (
        empty($e->errorInfo[2]) ||
        str_starts_with((string) $e->getCode(), '08') ||
        str_starts_with((string) ($e->errorInfo[0] ?? ''), '08') ||
        $e->getCode() === 7
    );
    if ($isDbConn) {
        http_response_code(503);
        exit('<p style="font:16px system-ui;padding:2rem">No writable database server available. Please try again in a moment.</p>');
    }
    error_log((string) $e);
    http_response_code(500);
    exit('<p style="font:16px system-ui;padding:2rem">An unexpected application error occurred. Please try again.</p>');
});

function db_dsn(): string
{
    $hosts = array_map('trim', explode(',', getenv('DB_HOSTS') ?: 'localhost'));
    $ports = array_map('trim', explode(',', getenv('DB_PORTS') ?: '5432'));
    $pairs = [];
    foreach ($hosts as $i => $h) {
        if ($h !== '') $pairs[] = [$h, $ports[$i] ?? $ports[0] ?? '5432'];
    }
    $pref = $_SESSION['preferred_host'] ?? '';
    if ($pref !== '' && count($pairs) > 1) {
        usort($pairs, fn($a, $b) => ($b[0] === $pref) <=> ($a[0] === $pref));
    }
    $timeout = max(1, (int) (getenv('DB_CONNECT_TIMEOUT') ?: 1));
    return sprintf('pgsql:host=%s;port=%s;dbname=%s;target_session_attrs=read-write;connect_timeout=%d',
        implode(',', array_column($pairs, 0)),
        implode(',', array_column($pairs, 1)),
        getenv('DB_NAME') ?: 'expiryguard_db',
        $timeout);
}

function db_connect(string $role, string $pass): PDO
{
    return new PDO(db_dsn(), $role, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

/** Run one statement as the logged-in user's database role, reusing one connection per request. */
function db(string $sql, array $args = []): array
{
    static $pdo = null, $connectedRole = null;
    $role = $_SESSION['db_user'] ?? '';
    $pass = $_SESSION['db_pass'] ?? '';
    if ($role === '' || $pass === '') redirect('/login.php');
    if ($pdo === null || $connectedRole !== $role) {
        $pdo = db_connect($role, $pass);
        $connectedRole = $role;
        $addr = $pdo->query('SELECT host(inet_server_addr())')->fetchColumn();
        if (is_string($addr) && $addr !== '') $_SESSION['preferred_host'] = $addr;
    }
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->columnCount() ? $st->fetchAll() : [];
}

function h($value): string { return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES); }
/** Bootstrap colour class for a risk level, transaction type, or audit action. */
function badge(string $level): string
{
    return [
        'HIGH' => 'text-bg-danger', 'EXPIRED' => 'text-bg-danger', 'DISPOSAL' => 'text-bg-danger',
        'MODERATE' => 'text-bg-gold', 'MARKDOWN' => 'text-bg-gold',
        'LOW' => 'text-bg-green', 'SOLD' => 'text-bg-green',
        'STOCK_IN' => 'text-bg-secondary',
    ][$level] ?? 'text-bg-secondary';
}
function flash(string $message, string $type = 'ok'): void { $_SESSION['flash'][] = [$type, $message]; }
function redirect(string $to) { header("Location: $to"); exit; }
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf_token" value="' . h(csrf_token()) . '">'; }
function verify_csrf(): void
{
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals(csrf_token(), $token)) {
        http_response_code(403);
        flash('Invalid or expired form token. Please try again.', 'error');
        redirect($_SERVER['REQUEST_URI'] ?? '/index.php');
    }
}
function is_owner(): bool { return ($_SESSION['db_user'] ?? '') === 'app_owner'; }
function can_edit(): bool { return in_array($_SESSION['db_user'] ?? '', ['app_owner', 'app_staff']); }
function role_label(): string
{
    return ['app_owner' => 'Owner', 'app_staff' => 'Staff', 'app_manager' => 'Manager'][$_SESSION['db_user'] ?? ''] ?? '';
}

/** Call a stored procedure; flash success or the database's own error message. */
function act(string $sql, array $args, string $done): void
{
    try {
        db($sql, $args);
        flash($done);
    } catch (PDOException $e) {
        if (empty($e->errorInfo[2])) throw $e;                       // connection problem, not a validation error
        flash(preg_replace('/^ERROR:\s+/', '', strtok($e->errorInfo[2], "\n")), 'error');
    }
}

/** Lightweight active product list for dropdowns (falls back if 13_improvements.sql is not yet applied). */
function product_options(): array
{
    try {
        return db('SELECT * FROM expiryguard.fn_product_options()');
    } catch (PDOException $e) {
        if ($e->getCode() !== '42883') throw $e;
        return db('SELECT product_id, product_name FROM expiryguard.fn_search_products()');
    }
}

/** Render First / Previous / Page X of Y / Next / Last pagination bar. */
function render_pager(int $page, int $pages, string $qs = '', string $param = 'page'): string
{
    if ($pages <= 1) return '';
    $prefix = $qs !== '' ? $qs . '&' : '';
    $prev = $page > 1
        ? '<a href="?' . $prefix . $param . '=1">&laquo; First</a><a href="?' . $prefix . $param . '=' . ($page - 1) . '">&larr; Previous</a>'
        : '';
    $next = $page < $pages
        ? '<a href="?' . $prefix . $param . '=' . ($page + 1) . '">Next &rarr;</a><a href="?' . $prefix . $param . '=' . $pages . '">Last &raquo;</a>'
        : '';
    return '<div class="d-flex justify-content-between align-items-center mb-3">'
         . '<span class="d-flex gap-3">' . $prev . '</span>'
         . '<span>Page ' . number_format($page) . ' of ' . number_format($pages) . '</span>'
         . '<span class="d-flex gap-3">' . $next . '</span>'
         . '</div>';
}

/** Sections the current role may open. The manager's list comes live from the database. */
function sections(): array
{
    static $list = null;
    $role = $_SESSION['db_user'] ?? null;
    if ($list === null) {
        $list = in_array($role, ['app_owner', 'app_staff']) ? array_keys(SECTIONS)
              : ($role === 'app_manager' ? array_column(db('SELECT * FROM expiryguard.fn_my_sections()'), 'section') : []);
    }
    return $list;
}

/** Require login; optionally an owner, or a section the manager has been granted. */
function access(?string $section = null, bool $owner = false): void
{
    if (empty($_SESSION['uid'])) redirect('/login.php');
    if (($owner && !is_owner()) || ($section && !in_array($section, sections()))) {
        http_response_code(403);
        flash('You do not have access to this page. Ask the owner.', 'error');
        require __DIR__ . '/header.php';
        require __DIR__ . '/footer.php';
        exit;
    }
}
