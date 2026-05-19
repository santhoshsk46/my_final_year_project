<?php
/* ================================================================
   LabourConnect  ·  config.php
   Session helpers, auth guards, CSRF protection.
   Include FIRST in every PHP page — auto-loads db.php.
   ================================================================ */
declare(strict_types=1);

/* ---- Session must start before db.php sets headers ---- */
if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Strict',
    ]);
}

require_once __DIR__ . '/db.php';

/* ----------------------------------------------------------------
   Identity helpers
   ---------------------------------------------------------------- */
function isLoggedIn(): bool    { return !empty($_SESSION['user_id']); }
function getUserId(): int       { return (int)($_SESSION['user_id']   ?? 0); }
function getUserRole(): string  { return $_SESSION['user_role']  ?? ''; }
function getUserName(): string  { return $_SESSION['user_name']  ?? ''; }
function getUserUid(): string   { return $_SESSION['user_uid']   ?? ''; }  // LAB-0001 / EMP-0001

/* ----------------------------------------------------------------
   Redirect
   ---------------------------------------------------------------- */
function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

/* ----------------------------------------------------------------
   Auth guards
   ---------------------------------------------------------------- */
function requireLogin(): void
{
    if (!isLoggedIn()) redirect('home.html');
}

function requireRole(string $role): void
{
    if (!isLoggedIn() || getUserRole() !== $role) redirect('home.html');
}

/* ----------------------------------------------------------------
   CSRF protection
   ---------------------------------------------------------------- */
function csrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfField(): void
{
    echo '<input type="hidden" name="csrf_token" value="'
        . htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function verifyCsrf(bool $ajax = false): void
{
    $submitted = $_POST['csrf_token'] ?? '';
    if (!hash_equals(csrfToken(), $submitted)) {
        if ($ajax) jsonError('Invalid request token. Please refresh.', 403);
        else redirect('home.html');
    }
}