<?php
/* ================================================================
   LabourConnect  ·  availability_sync.php
   Called by labourdas.js whenever the labour changes their calendar.
   Saves the availability_data JSON and availability status to DB.
   ================================================================ */
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE)
    session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict']);

require_once __DIR__ . '/db.php';

if (empty($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'labour') {
    jsonError('Not authorised.', 401);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Method not allowed.', 405);
}

$userId       = (int)$_SESSION['user_id'];
$availData    = trim($_POST['availability_data'] ?? '');
$availability = trim($_POST['availability']      ?? 'available');

/* Validate availability enum */
if (!in_array($availability, ['available','unavailable','busy'], true)) {
    $availability = 'available';
}

/* Validate JSON */
if ($availData !== '') {
    $decoded = json_decode($availData, true);
    if (!is_array($decoded)) jsonError('Invalid availability data format.');
    /* Re-encode to ensure clean JSON */
    $availData = json_encode($decoded);
}

$upd = $db->prepare(
    'UPDATE users SET availability_data=?, availability=? WHERE id=?'
);
$upd->bind_param('ssi', $availData, $availability, $userId);

if (!$upd->execute()) {
    jsonError('Could not save availability.', 500);
}
$upd->close();

jsonSuccess(['message' => 'Availability saved.']);