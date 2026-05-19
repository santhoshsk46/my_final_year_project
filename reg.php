<?php
/* ================================================================
   LabourConnect  ·  reg.php
   Handles Labour and Employer registration.

   Changes from previous version:
     • NO password hashing  — stored as plain text
     • NO admin approval    — status set to 'active' immediately
     • Auto-generates user_id (LAB-0001 / EMP-0001) on insert
     • Duplicate check changed from (phone) → (phone + role)
       so same phone can register under both roles
   ================================================================ */
declare(strict_types=1);
require_once __DIR__ . '/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Method not allowed.', 405);
}

/* ----------------------------------------------------------------
   Collect & sanitise inputs
   ---------------------------------------------------------------- */
$role     = clean($_POST['role']     ?? '');
$name     = clean($_POST['name']     ?? '');
$phone    = clean($_POST['phone']    ?? '');
$location = clean($_POST['location'] ?? '');
$password = trim($_POST['password']  ?? '');   // plain text — no hashing
$skills   = clean($_POST['skills']   ?? '');
$company  = clean($_POST['company']  ?? '');

/* ----------------------------------------------------------------
   Common validation
   ---------------------------------------------------------------- */
if (!in_array($role, ['labour', 'employer'], true)) {
    jsonError('Invalid role selected.');
}
if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
    jsonError('Full name must be 2–100 characters.');
}
if (!preg_match('/^\d{10}$/', $phone)) {
    jsonError('Please enter a valid 10-digit mobile number.');
}
if (mb_strlen($location) < 2 || mb_strlen($location) > 150) {
    jsonError('Location must be 2–150 characters.');
}
if (strlen($password) < 6 || strlen($password) > 128) {
    jsonError('Password must be 6–128 characters.');
}

/* ----------------------------------------------------------------
   Role-specific validation
   ---------------------------------------------------------------- */
$idProofPath = null;

if ($role === 'labour') {

    $allowedSkills = [
        'plumbing', 'carpentry', 'electrician', 'painting', 'cleaning',
        'loading_moving', 'welding', 'ac_repair', 'gardening', 'masonry',
    ];
    if (!in_array($skills, $allowedSkills, true)) {
        jsonError('Please select a valid skill.');
    }

    if (empty($_FILES['id_proof']) || $_FILES['id_proof']['error'] === UPLOAD_ERR_NO_FILE) {
        jsonError('Aadhaar / ID proof upload is required.');
    }

    $file = $_FILES['id_proof'];

    $uploadErrors = [
        UPLOAD_ERR_INI_SIZE   => 'File exceeds server upload limit.',
        UPLOAD_ERR_FORM_SIZE  => 'File exceeds form size limit.',
        UPLOAD_ERR_PARTIAL    => 'File only partially uploaded.',
        UPLOAD_ERR_NO_TMP_DIR => 'Server temporary directory missing.',
        UPLOAD_ERR_CANT_WRITE => 'Cannot write file to disk.',
    ];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        jsonError($uploadErrors[$file['error']] ?? 'Upload error.');
    }
    if ($file['size'] > MAX_FILE_SIZE) {
        jsonError('ID proof must not exceed 2 MB.');
    }

    /* Verify real MIME type — never trust browser value */
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = $finfo->file($file['tmp_name']);
    $mimeMap = [
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'application/pdf' => 'pdf',
    ];
    if (!isset($mimeMap[$mime])) {
        jsonError('ID proof must be a JPG, PNG, or PDF file.');
    }

    /* Create uploads directory if needed */
    if (!is_dir(UPLOAD_DIR) && !mkdir(UPLOAD_DIR, 0755, true)) {
        jsonError('Server error: could not create upload folder.', 500);
    }
    if (!is_writable(UPLOAD_DIR)) {
        jsonError('Server error: uploads folder is not writable. Run: chmod 755 uploads/', 500);
    }

    $ext      = $mimeMap[$mime];
    $filename = 'idproof_' . $phone . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], UPLOAD_DIR . $filename)) {
        jsonError('Could not save the uploaded file. Please try again.', 500);
    }
    $idProofPath = 'uploads/' . $filename;

} elseif ($role === 'employer') {

    if (mb_strlen($company) < 2 || mb_strlen($company) > 150) {
        jsonError('Company / business name must be 2–150 characters.');
    }
}

/* ----------------------------------------------------------------
   Check for duplicate  (phone + role)  combination
   Same phone CAN exist under different roles — this is intentional.
   ---------------------------------------------------------------- */
$db  = getDB();
$chk = $db->prepare('SELECT id FROM users WHERE phone = ? AND role = ? LIMIT 1');
$chk->bind_param('ss', $phone, $role);
$chk->execute();
$chk->store_result();

if ($chk->num_rows > 0) {
    $chk->close();
    jsonError('This mobile number is already registered as ' . ucfirst($role) . '. Please login.');
}
$chk->close();

/* ----------------------------------------------------------------
   Generate role-prefixed user ID  (LAB-0001 / EMP-0001)
   ---------------------------------------------------------------- */
$userId = generateUserId($role);

/* ----------------------------------------------------------------
   Insert — status is 'active' immediately (no admin approval)
   ---------------------------------------------------------------- */
if ($role === 'labour') {
    $ins = $db->prepare(
        'INSERT INTO users
           (user_id, role, name, phone, location, password, skills, id_proof_path, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, "active")'
    );
    if (!$ins) jsonError('Server error: prepare failed.', 500);
    $ins->bind_param('ssssssss',
        $userId, $role, $name, $phone, $location, $password, $skills, $idProofPath
    );
} else {
    $ins = $db->prepare(
        'INSERT INTO users
           (user_id, role, name, phone, location, password, company, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, "active")'
    );
    if (!$ins) jsonError('Server error: prepare failed.', 500);
    $ins->bind_param('sssssss',
        $userId, $role, $name, $phone, $location, $password, $company
    );
}

if (!$ins->execute()) {
    /* errno 1062 = duplicate key — extremely rare after our check above */
    jsonError(
        $db->errno === 1062
            ? 'This mobile number is already registered.'
            : 'Registration failed. Please try again.',
        500
    );
}

$ins->close();

jsonSuccess([
    'message'  => 'Account created! Your ID is ' . $userId . '. You can login now.',
    'user_id'  => $userId,
    'redirect' => 'home.html',
]);