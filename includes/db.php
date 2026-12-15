<?php
/** ExpiryGuard shared helpers. All data access goes through database functions and procedures. */
session_start();

// username => [app_users.user_id, PostgreSQL login role]. Password = that role's DB password (demo-grade auth).
const USERS = ['owner01' => [1, 'app_owner'], 'staff01' => [2, 'app_staff'],
               'staff02' => [3, 'app_staff'], 'manager01' => [4, 'app_manager']];
const SECTIONS = ['dashboard' => '/index.php', 'products' => '/products.php', 'batches' => '/batches.php',
                  'transactions' => '/transactions.php', 'reports' => '/report.php'];
const PAGE_SIZE = 25;

set_exception_handler(function (Throwable $e) {
    http_response_code(503);
    exit('<p style="font:16px system-ui;padding:2rem">No writable database server available. Please try again in a moment.</p>');
});

function password(string $role): string
{
    $env = ['app_owner' => ['OWNER_DB_PASSWORD', 'Owner#2026'], 'app_staff' => ['STAFF_DB_PASSWORD', 'Staff#2026'],
            'app_manager' => ['MANAGER_DB_PASSWORD', 'Manager#2026']];
    return getenv($env[$role][0]) ?: $env[$role][1];
}

/** Run one statement as the logged-in user's database role. DB_HOSTS / DB_PORTS accept lists for failover. */
function db(string $sql, array $args = []): array
{
    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s;target_session_attrs=read-write;connect_timeout=3',
        getenv('DB_HOSTS') ?: 'localhost', getenv('DB_PORTS') ?: '5432', getenv('DB_NAME') ?: 'expiryguard_db');
    $role = $_SESSION['db_user'];
    $pdo = new PDO($dsn, $role, password($role), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                                                  PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->columnCount() ? $st->fetchAll() : [];
}

function h($value): string { return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES); }
/** Bootstrap colour class for a risk level or audit action. */
function badge(string $level): string
{
    return ['HIGH' => 'text-bg-danger', 'EXPIRED' => 'text-bg-danger', 'MODERATE' => 'text-bg-gold',
            'LOW' => 'text-bg-green'][$level] ?? 'text-bg-secondary';
}
function flash(string $message, string $type = 'ok'): void { $_SESSION['flash'][] = [$type, $message]; }
function redirect(string $to) { header("Location: $to"); exit; }
function is_owner(): bool { return ($_SESSION['db_user'] ?? '') === 'app_owner'; }
function can_edit(): bool { return in_array($_SESSION['db_user'] ?? '', ['app_owner', 'app_staff']); }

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
