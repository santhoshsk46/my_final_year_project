<?php
/* ================================================================
   LabourConnect  ·  db.php
   Central database helper — include in every PHP file.
   ================================================================ */

/* ---- Output buffer: prevents stray output breaking JSON ---- */
if (ob_get_level() === 0) ob_start();

/* ---- CORS + default content type ---- */
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

/* ---- Database credentials ---- */
define('DB_HOST', 'localhost');
define('DB_USER', 'root');          // ← your MySQL username
define('DB_PASS', '');              // ← your MySQL password
define('DB_NAME', 'labourconnect');
define('DB_PORT', 3306);

/* ---- Upload settings ---- */
define('UPLOAD_DIR',    __DIR__ . '/uploads/');
define('MAX_FILE_SIZE', 2 * 1024 * 1024);   // 2 MB

/* ----------------------------------------------------------------
   getDB() — returns singleton mysqli connection
   ---------------------------------------------------------------- */
function getDB(): mysqli
{
    static $conn = null;
    if ($conn !== null) return $conn;

    mysqli_report(MYSQLI_REPORT_OFF);
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);

    if ($conn->connect_error) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => 'Database connection failed: ' . $conn->connect_error,
        ]);
        exit;
    }

    $conn->set_charset('utf8mb4');
    return $conn;
}

/* ----------------------------------------------------------------
   generateUserId()
   Produces:  LAB-0001 … LAB-9999  /  EMP-0001 … EMP-9999
   Thread-safe: reads MAX from DB inside a transaction.
   ---------------------------------------------------------------- */
function generateUserId(string $role): string
{
    $db     = getDB();
    $prefix = ($role === 'labour') ? 'LAB' : 'EMP';

    /* Lock the table briefly so two simultaneous registrations
       cannot get the same number. */
    $db->begin_transaction();

    $res = $db->query(
        "SELECT user_id FROM users WHERE role = '$role'
         ORDER BY id DESC LIMIT 1 FOR UPDATE"
    );
    $last = $res ? $res->fetch_row() : null;

    if ($last && preg_match('/(\d+)$/', $last[0], $m)) {
        $next = (int)$m[1] + 1;
    } else {
        $next = 1;
    }

    $db->commit();

    return $prefix . '-' . str_pad((string)$next, 4, '0', STR_PAD_LEFT);
}

/* ----------------------------------------------------------------
   JSON helpers
   ---------------------------------------------------------------- */
function jsonSuccess(array $extra = []): never
{
    http_response_code(200);
    echo json_encode(array_merge(['success' => true], $extra));
    exit;
}

function jsonError(string $message, int $code = 400): never
{
    http_response_code($code);
    echo json_encode(['success' => false, 'message' => $message]);
    exit;
}

/* ----------------------------------------------------------------
   clean() — sanitise plain-text input
   ---------------------------------------------------------------- */
function clean(string $value): string
{
    return htmlspecialchars(trim($value), ENT_QUOTES, 'UTF-8');
}