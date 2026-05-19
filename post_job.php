<?php
/* ================================================================
   LabourConnect  ·  post_job.php
   Handles job-post form from dashboard_employer.php.
   ================================================================ */
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict']);
}
require_once __DIR__ . '/config.php';
requireRole('employer');
verifyCsrf();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['post_job'])) {
    redirect('dashboard_employer.php');
}

$title       = clean($_POST['title']       ?? '');
$description = trim($_POST['description']  ?? '');
$skills      = clean($_POST['skills']      ?? '');
$location    = clean($_POST['location']    ?? '');
$wage        = filter_input(INPUT_POST, 'wage', FILTER_VALIDATE_FLOAT);
$duration    = clean($_POST['duration']    ?? '');

/* ---- Validation ---- */
$errors = [];
if (mb_strlen($title) < 3 || mb_strlen($title) > 150) {
    $errors[] = 'Job title must be 3–150 characters.';
}
if (mb_strlen($description) < 10) {
    $errors[] = 'Description must be at least 10 characters.';
}
if (mb_strlen($location) < 2 || mb_strlen($location) > 150) {
    $errors[] = 'Location must be 2–150 characters.';
}
if ($wage === false || $wage <= 0) {
    $errors[] = 'Please enter a valid daily wage.';
}
if (!empty($errors)) {
    $_SESSION['flash'] = ['type' => 'error', 'message' => implode(' ', $errors)];
    redirect('dashboard_employer.php');
}

/* ---- Insert ---- */
$db         = getDB();
$employerId = getUserId();

$stmt = $db->prepare(
    'INSERT INTO jobs
       (employer_id, title, description, skills, location, wage, duration)
     VALUES (?, ?, ?, ?, ?, ?, ?)'
);
$stmt->bind_param('issssds', $employerId, $title, $description, $skills, $location, $wage, $duration);

$_SESSION['flash'] = $stmt->execute()
    ? ['type' => 'success', 'message' => '✅ Job "' . $title . '" posted successfully!']
    : ['type' => 'error',   'message' => '❌ Could not post job. Please try again.'];

$stmt->close();
redirect('dashboard_employer.php');