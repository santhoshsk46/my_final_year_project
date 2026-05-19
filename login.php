<?php
/* ================================================================
   LabourConnect  ·  login.php
   Handles login for Labour, Employer, and Admin.
   Returns: JSON { success, message, redirect }

   Changes:
     • No password_verify() — plain text comparison
     • No 'pending' status check — users are active on registration
     • Stores user_uid (LAB-0001 / EMP-0001) in session
   ================================================================ */
declare(strict_types=1);

/* Session MUST start before db.php (which outputs headers) */
if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Strict',
    ]);
}

require_once __DIR__ . '/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Method not allowed.', 405);
}

/* ----------------------------------------------------------------
   Inputs
   ---------------------------------------------------------------- */
$role     = clean($_POST['role']     ?? '');
$phone    = clean($_POST['phone']    ?? '');
$password = trim($_POST['password']  ?? '');

/* ----------------------------------------------------------------
   Validation
   ---------------------------------------------------------------- */
if (!in_array($role, ['labour', 'employer', 'admin'], true)) {
    jsonError('Invalid role selected.');
}
if (!preg_match('/^\d{10}$/', $phone)) {
    jsonError('Please enter a valid 10-digit mobile number.');
}
if (strlen($password) < 6) {
    jsonError('Password must be at least 6 characters.');
}

/* ----------------------------------------------------------------
   Rate limiting — 5 failed attempts per IP per 10 minutes
   ---------------------------------------------------------------- */
if (!isset($_SESSION['attempts'])) {
    $_SESSION['attempts'] = [];
}
$ip         = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
$attemptKey = 'login_' . md5($ip . $phone . $role);
$now        = time();
$recent     = array_filter(
    $_SESSION['attempts'][$attemptKey] ?? [],
    fn($t) => ($now - $t) < 600
);
if (count($recent) >= 5) {
    jsonError('Too many failed login attempts. Please wait 10 minutes.');
}

$db = getDB();

/* ----------------------------------------------------------------
   Admin login
   ---------------------------------------------------------------- */
if ($role === 'admin') {
    $stmt = $db->prepare(
        'SELECT id, name, password FROM admins WHERE phone = ? LIMIT 1'
    );
    $stmt->bind_param('s', $phone);
    $stmt->execute();
    $admin = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    /* Plain text comparison */
    if (!$admin || $admin['password'] !== $password) {
        recordAttempt($attemptKey);
        jsonError('Invalid mobile number or password.');
    }

    $_SESSION['user_id']   = (int)$admin['id'];
    $_SESSION['user_name'] = $admin['name'];
    $_SESSION['user_role'] = 'admin';
    $_SESSION['user_uid']  = 'ADMIN';
    unset($_SESSION['attempts'][$attemptKey]);

    jsonSuccess([
        'message'  => 'Welcome back, ' . $admin['name'] . '!',
        'redirect' => 'admin_dashboard.php',
    ]);
}

/* ----------------------------------------------------------------
   Labour / Employer login
   ---------------------------------------------------------------- */
$stmt = $db->prepare(
    'SELECT id, user_id, name, password, status, role
     FROM users
     WHERE phone = ? AND role = ?
     LIMIT 1'
);
$stmt->bind_param('ss', $phone, $role);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

/* Plain text comparison */
if (!$user || $user['password'] !== $password) {
    recordAttempt($attemptKey);
    jsonError('Invalid mobile number or password.');
}

if ($user['status'] === 'suspended') {
    jsonError('Your account has been suspended. Please contact support.');
}

/* Set session — store the human-readable user_id too */
$_SESSION['user_id']   = (int)$user['id'];
$_SESSION['user_name'] = $user['name'];
$_SESSION['user_role'] = $user['role'];
$_SESSION['user_uid']  = $user['user_id'];   // e.g. LAB-0001
unset($_SESSION['attempts'][$attemptKey]);

$redirect = $user['role'] === 'employer'
    ? 'dashboard_employer.php'
    : 'dashboard_labour.php';

jsonSuccess([
    'message'  => 'Welcome back, ' . $user['name'] . '! (ID: ' . $user['user_id'] . ')',
    'redirect' => $redirect,
]);

/* ----------------------------------------------------------------
   Helper
   ---------------------------------------------------------------- */
function recordAttempt(string $key): void
{
    if (!isset($_SESSION['attempts'][$key])) {
        $_SESSION['attempts'][$key] = [];
    }
    $_SESSION['attempts'][$key][] = time();
}