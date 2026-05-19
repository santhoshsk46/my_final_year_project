<?php
/* ================================================================
   LabourConnect  ·  apply_job.php
   Handles Apply Now form from dashboard_labour.php.
   ================================================================ */
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict']);
}
require_once __DIR__ . '/config.php';
requireRole('labour');
verifyCsrf();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['apply'])) {
    redirect('dashboard_labour.php');
}

$jobId    = (int)($_POST['job_id'] ?? 0);
$labourId = getUserId();

if ($jobId <= 0) {
    $_SESSION['flash'] = ['type' => 'error', 'message' => 'Invalid job selected.'];
    redirect('dashboard_labour.php');
}

$db = getDB();

/* ---- Verify job is still open ---- */
$chk = $db->prepare('SELECT id FROM jobs WHERE id = ? AND status = "open" LIMIT 1');
$chk->bind_param('i', $jobId);
$chk->execute();
$chk->store_result();
if ($chk->num_rows === 0) {
    $chk->close();
    $_SESSION['flash'] = ['type' => 'error', 'message' => 'This job is no longer available.'];
    redirect('dashboard_labour.php');
}
$chk->close();

/* ---- Insert (IGNORE duplicate — UNIQUE KEY handles it) ---- */
$stmt = $db->prepare(
    'INSERT IGNORE INTO applications (job_id, labour_id) VALUES (?, ?)'
);
$stmt->bind_param('ii', $jobId, $labourId);
$stmt->execute();

$_SESSION['flash'] = $stmt->affected_rows > 0
    ? ['type' => 'success', 'message' => '✅ Application submitted successfully!']
    : ['type' => 'error',   'message' => '⚠️ You have already applied for this job.'];

$stmt->close();
redirect('dashboard_labour.php');