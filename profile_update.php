<?php
/* ================================================================
   LabourConnect  ·  profile_update.php
   Handles AJAX profile updates from dashboard_labour.php.
   Actions: update_profile | update_skill | change_password
   ================================================================ */
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE)
    session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict']);

require_once __DIR__ . '/db.php';

/* Auth guard */
if (empty($_SESSION['user_id'])) {
    jsonError('Not logged in.', 401);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Method not allowed.', 405);
}

$userId = (int)$_SESSION['user_id'];
$action = trim($_POST['action'] ?? '');
$db     = getDB();

/* ---- Update basic profile ---- */
if ($action === 'update_profile') {
    $name     = clean($_POST['name']     ?? '');
    $phone    = clean($_POST['phone']    ?? '');
    $location = clean($_POST['location'] ?? '');

    if (mb_strlen($name) < 2)     jsonError('Name must be at least 2 characters.');
    if (!preg_match('/^\d{10}$/', $phone)) jsonError('Please enter a valid 10-digit phone number.');
    if (mb_strlen($location) < 2) jsonError('Location must be at least 2 characters.');

    /* Check phone not taken by another account with same role */
    $role = $_SESSION['user_role'] ?? '';
    $chk  = $db->prepare('SELECT id FROM users WHERE phone=? AND role=? AND id!=? LIMIT 1');
    $chk->bind_param('ssi', $phone, $role, $userId);
    $chk->execute();
    $chk->store_result();
    if ($chk->num_rows > 0) {
        $chk->close();
        jsonError('That phone number is already used by another account.');
    }
    $chk->close();

    $upd = $db->prepare('UPDATE users SET name=?, phone=?, location=? WHERE id=?');
    $upd->bind_param('sssi', $name, $phone, $location, $userId);
    if (!$upd->execute()) jsonError('Could not update profile. Please try again.', 500);
    $upd->close();

    /* Update session name */
    $_SESSION['user_name'] = $name;

    jsonSuccess(['message' => 'Profile updated successfully!']);
}

/* ---- Update skill ---- */
if ($action === 'update_skill') {
    $allowed = ['plumbing','carpentry','electrician','painting','cleaning',
                'loading_moving','welding','ac_repair','gardening','masonry'];
    $skill   = trim($_POST['skill'] ?? '');
    if (!in_array($skill, $allowed, true)) jsonError('Invalid skill selected.');

    $upd = $db->prepare('UPDATE users SET skills=? WHERE id=?');
    $upd->bind_param('si', $skill, $userId);
    if (!$upd->execute()) jsonError('Could not update skill. Please try again.', 500);
    $upd->close();

    jsonSuccess(['message' => 'Skill updated successfully!']);
}

/* ---- Change password ---- */
if ($action === 'change_password') {
    $oldPass = trim($_POST['old_password'] ?? '');
    $newPass = trim($_POST['new_password'] ?? '');

    if (strlen($newPass) < 6) jsonError('New password must be at least 6 characters.');

    /* Verify old password */
    $row = $db->prepare('SELECT password FROM users WHERE id=? LIMIT 1');
    $row->bind_param('i', $userId);
    $row->execute();
    $cur = $row->get_result()->fetch_assoc();
    $row->close();

    if (!$cur || $cur['password'] !== $oldPass) {
        jsonError('Current password is incorrect.');
    }

    $upd = $db->prepare('UPDATE users SET password=? WHERE id=?');
    $upd->bind_param('si', $newPass, $userId);
    if (!$upd->execute()) jsonError('Could not change password. Please try again.', 500);
    $upd->close();

    jsonSuccess(['message' => 'Password changed successfully!']);
}

jsonError('Unknown action.', 400);