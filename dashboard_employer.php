<?php
/* ================================================================
   LabourConnect · dashboard_employer.php  — COMPLETE REWRITE
   ================================================================ */
declare(strict_types=1);

/* Start session before anything else */
if (session_status() === PHP_SESSION_NONE)
    session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict']);

require_once __DIR__ . '/db.php';

/* ---- Auth guard (inline — no requireRole so we avoid db.php header clash) ---- */
if (empty($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'employer') {
    if (ob_get_level() > 0) ob_end_clean();
    header('Location: home.html'); exit;
}

$db      = getDB();
$empDbId = (int)$_SESSION['user_id'];

/* ================================================================
   AJAX — POST with ajax_action → return JSON + exit
   db.php already sent Content-Type: application/json, so these are fine
   ================================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    $act = trim($_POST['ajax_action']);

    if ($act === 'update_profile') {
        $name  = trim($_POST['name']     ?? '');
        $phone = trim($_POST['phone']    ?? '');
        $loc   = trim($_POST['location'] ?? '');
        if (mb_strlen($name) < 2)              jsonError('Name must be at least 2 characters.');
        if (!preg_match('/^\d{10}$/', $phone)) jsonError('Enter a valid 10-digit phone number.');
        if (mb_strlen($loc) < 2)               jsonError('Location is required.');
        $c = $db->prepare('SELECT id FROM users WHERE phone=? AND role="employer" AND id!=? LIMIT 1');
        $c->bind_param('si', $phone, $empDbId); $c->execute(); $c->store_result();
        if ($c->num_rows > 0) { $c->close(); jsonError('Phone already used by another employer.'); }
        $c->close();
        $u = $db->prepare('UPDATE users SET name=?,phone=?,location=? WHERE id=?');
        $u->bind_param('sssi', $name, $phone, $loc, $empDbId);
        if (!$u->execute()) jsonError('Update failed.', 500); $u->close();
        $_SESSION['user_name'] = $name;
        jsonSuccess(['message' => '✅ Profile updated!']);
    }

    if ($act === 'update_company') {
        $co  = trim($_POST['company']  ?? '');
        $loc = trim($_POST['location'] ?? '');
        if (mb_strlen($co) < 2)  jsonError('Company name must be at least 2 characters.');
        if (mb_strlen($loc) < 2) jsonError('Location is required.');
        $u = $db->prepare('UPDATE users SET company=?,location=? WHERE id=?');
        $u->bind_param('ssi', $co, $loc, $empDbId);
        if (!$u->execute()) jsonError('Update failed.', 500); $u->close();
        jsonSuccess(['message' => '✅ Company info updated!']);
    }

    if ($act === 'change_password') {
        $old = trim($_POST['old_password'] ?? '');
        $new = trim($_POST['new_password'] ?? '');
        if (strlen($new) < 6) jsonError('New password must be at least 6 characters.');
        $r = $db->prepare('SELECT password FROM users WHERE id=? LIMIT 1');
        $r->bind_param('i', $empDbId); $r->execute();
        $cur = $r->get_result()->fetch_assoc(); $r->close();
        if (!$cur || $cur['password'] !== $old) jsonError('Current password is incorrect.');
        $u = $db->prepare('UPDATE users SET password=? WHERE id=?');
        $u->bind_param('si', $new, $empDbId);
        if (!$u->execute()) jsonError('Update failed.', 500); $u->close();
        jsonSuccess(['message' => '✅ Password changed!']);
    }

    if ($act === 'send_request') {
        $lid = (int)($_POST['labour_id'] ?? 0);
        $jid = (int)($_POST['job_id']    ?? 0) ?: null;
        $msg = trim(mb_substr($_POST['message'] ?? '', 0, 300, 'UTF-8'));
        if ($lid <= 0) jsonError('Invalid labourer.');
        if ($msg === '') jsonError('Please write a message.');
        $c = $db->prepare('SELECT id FROM users WHERE id=? AND role="labour" AND status="active" LIMIT 1');
        $c->bind_param('i', $lid); $c->execute(); $c->store_result();
        if ($c->num_rows === 0) { $c->close(); jsonError('Labourer not found or inactive.'); }
        $c->close();
        $ins = $db->prepare('INSERT INTO work_requests (employer_id,labour_id,job_id,message) VALUES (?,?,?,?)');
        $ins->bind_param('iiis', $empDbId, $lid, $jid, $msg);
        if (!$ins->execute()) jsonError('Could not send request. Try again.', 500);
        $ins->close();
        jsonSuccess(['message' => '✅ Work request sent!']);
    }

    if ($act === 'cancel_request') {
        $wid = (int)($_POST['wr_id'] ?? 0);
        if ($wid <= 0) jsonError('Invalid request ID.');
        $u = $db->prepare('UPDATE work_requests SET status="cancelled",cancelled_at=NOW() WHERE id=? AND employer_id=? AND status="pending"');
        $u->bind_param('ii', $wid, $empDbId); $u->execute();
        if ($u->affected_rows === 0) { $u->close(); jsonError('Request not found or already actioned.'); }
        $u->close();
        jsonSuccess(['message' => '✅ Request cancelled.']);
    }

    if ($act === 'assign_job') {
        $lid = (int)($_POST['labour_id'] ?? 0);
        $jid = (int)($_POST['job_id']    ?? 0);
        if ($lid <= 0 || $jid <= 0) jsonError('Invalid labour or job ID.');
        $c = $db->prepare('SELECT id FROM jobs WHERE id=? AND employer_id=? AND status="open" LIMIT 1');
        $c->bind_param('ii', $jid, $empDbId); $c->execute(); $c->store_result();
        if ($c->num_rows === 0) { $c->close(); jsonError('Job not found or not open.'); }
        $c->close();
        $ins = $db->prepare('INSERT INTO applications (job_id,labour_id,status) VALUES (?,?,"accepted") ON DUPLICATE KEY UPDATE status="accepted",updated_at=NOW()');
        $ins->bind_param('ii', $jid, $lid);
        if (!$ins->execute()) jsonError('Could not assign.', 500); $ins->close();
        $q = $db->prepare('SELECT j.max_workers, COUNT(a.id) AS acc FROM jobs j LEFT JOIN applications a ON a.job_id=j.id AND a.status="accepted" WHERE j.id=? GROUP BY j.id');
        $q->bind_param('i', $jid); $q->execute();
        $qr = $q->get_result()->fetch_assoc(); $q->close();
        $closed = false;
        if ($qr && (int)$qr['acc'] >= (int)$qr['max_workers']) {
            $cl = $db->prepare('UPDATE jobs SET status="closed" WHERE id=?');
            $cl->bind_param('i', $jid); $cl->execute(); $cl->close();
            $closed = true;
        }
        jsonSuccess(['message' => '✅ Labour assigned!' . ($closed ? ' Job auto-closed (quota reached).' : '')]);
    }

    if ($act === 'rate_labour') {
        $lid    = (int)($_POST['labour_id'] ?? 0);
        $rating = (float)($_POST['rating']  ?? 0);
        if ($lid <= 0 || $rating < 1 || $rating > 5) jsonError('Invalid rating.');
        $r = $db->prepare('SELECT rating,ratings_count FROM users WHERE id=? LIMIT 1');
        $r->bind_param('i', $lid); $r->execute();
        $cur = $r->get_result()->fetch_assoc(); $r->close();
        if (!$cur) jsonError('Labourer not found.');
        $cnt = (int)$cur['ratings_count'] + 1;
        $avg = round(((float)$cur['rating'] * ((int)$cur['ratings_count']) + $rating) / $cnt, 2);
        $u = $db->prepare('UPDATE users SET rating=?,ratings_count=? WHERE id=?');
        $u->bind_param('dii', $avg, $cnt, $lid);
        if (!$u->execute()) jsonError('Rating save failed.', 500); $u->close();
        jsonSuccess(['message' => '⭐ Rating saved!', 'new_rating' => $avg]);
    }

    if ($act === 'mark_done') {
        $jid  = (int)($_POST['job_id'] ?? 0);
        $note = trim(mb_substr($_POST['note'] ?? '', 0, 300, 'UTF-8'));
        if ($jid <= 0) jsonError('Invalid job ID.');
        $chk = $db->prepare('SELECT id,title FROM jobs WHERE id=? AND employer_id=? AND deleted_at IS NULL LIMIT 1');
        $chk->bind_param('ii', $jid, $empDbId); $chk->execute();
        $chkRow = $chk->get_result()->fetch_assoc(); $chk->close();
        if (!$chkRow) jsonError('Job not found or already in history.');
        /* Use duration column for completion_note if completed_at column doesn't exist yet */
        $upd = $db->prepare('UPDATE jobs SET status="closed", deleted_at=NOW(), completed_at=NOW(), completion_note=? WHERE id=? AND employer_id=?');
        if (!$upd) {
            /* Fallback: columns may not exist yet — use safe update */
            $upd2 = $db->prepare('UPDATE jobs SET status="closed", deleted_at=NOW() WHERE id=? AND employer_id=?');
            $upd2->bind_param('ii', $jid, $empDbId);
            if (!$upd2->execute()) jsonError('Could not mark job as done.', 500);
            $upd2->close();
        } else {
            $upd->bind_param('sii', $note, $jid, $empDbId);
            if (!$upd->execute()) jsonError('Could not mark job as done.', 500);
            $upd->close();
        }
        jsonSuccess(['message' => '✅ "' . htmlspecialchars($chkRow['title']) . '" marked as completed and moved to History.']);
    }

    if ($act === 'search_user_id') {
        $uid = strtoupper(trim($_POST['search_uid'] ?? ''));
        if (!preg_match('/^(EMP|LAB)-\d{4}$/', $uid)) jsonError('Enter a valid ID like EMP-0001 or LAB-0001.');
        $q = $db->prepare('SELECT id,user_id,name,phone,role,location,skills,company,status,
                                  COALESCE(rating,0) AS rating,
                                  COALESCE(ratings_count,0) AS ratings_count,
                                  COALESCE(availability,"available") AS availability,
                                  created_at
                           FROM users WHERE user_id=? LIMIT 1');
        $q->bind_param('s', $uid); $q->execute();
        $u = $q->get_result()->fetch_assoc(); $q->close();
        if (!$u) jsonError("No user found with ID $uid.");
        jsonSuccess(['user' => $u]);
    }

    jsonError('Unknown action.', 400);
}

/* ================================================================
   FORM POST ACTIONS — HTML forms → redirect back to dashboard
   Override the JSON content-type that db.php set
   ================================================================ */
if (ob_get_level() > 0) ob_end_clean();
header('Content-Type: text/html; charset=utf-8', true);

/* Post new job */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['post_job'])) {
    $title       = trim($_POST['title']       ?? '');
    $description = trim($_POST['description'] ?? '');
    $skills      = trim($_POST['skills']      ?? '');
    $location    = trim($_POST['location']    ?? '');
    $wage        = filter_input(INPUT_POST, 'wage', FILTER_VALIDATE_FLOAT);
    $duration    = trim($_POST['duration']    ?? '');
    $expiryRaw   = trim($_POST['expiry_date'] ?? '');
    $maxWorkers  = max(1, (int)($_POST['max_workers'] ?? 1));
    $expiry      = ($expiryRaw && strtotime($expiryRaw) > strtotime('today')) ? $expiryRaw : null;
    $errors = [];
    if (mb_strlen($title) < 3)           $errors[] = 'Job title must be at least 3 characters.';
    if (mb_strlen($description) < 10)   $errors[] = 'Description must be at least 10 characters.';
    if (mb_strlen($location) < 2)        $errors[] = 'Location is required.';
    if (!$wage || $wage <= 0)            $errors[] = 'Enter a valid daily wage.';
    if ($skills === '')                  $errors[] = 'Please select a required skill.';
    if ($errors) {
        $_SESSION['flash'] = ['type'=>'error','message'=>implode(' ', $errors)];
        header('Location: dashboard_employer.php?tab=postjob'); exit;
    }
    $ins = $db->prepare('INSERT INTO jobs (employer_id,title,description,skills,location,wage,duration,expiry_date,max_workers) VALUES (?,?,?,?,?,?,?,?,?)');
    $ins->bind_param('issssdssi', $empDbId, $title, $description, $skills, $location, $wage, $duration, $expiry, $maxWorkers);
    if ($ins->execute()) {
        $_SESSION['flash'] = ['type'=>'success','message'=>'✅ Job "'.htmlspecialchars($title).'" posted successfully!'];
        header('Location: dashboard_employer.php?tab=myjobs'); exit;
    }
    $_SESSION['flash'] = ['type'=>'error','message'=>'❌ Could not post job: '.$db->error];
    header('Location: dashboard_employer.php?tab=postjob'); exit;
}

/* Delete job → history */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_job'])) {
    $jid = (int)($_POST['job_id'] ?? 0);
    if ($jid > 0) {
        $d = $db->prepare('UPDATE jobs SET deleted_at=NOW(),status="closed" WHERE id=? AND employer_id=?');
        $d->bind_param('ii', $jid, $empDbId); $d->execute(); $d->close();
        $_SESSION['flash'] = ['type'=>'success','message'=>'🗑 Job moved to History.'];
    }
    header('Location: dashboard_employer.php?tab=history'); exit;
}

/* Restore job from history */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['restore_job'])) {
    $jid = (int)($_POST['job_id'] ?? 0);
    if ($jid > 0) {
        $r = $db->prepare('UPDATE jobs SET deleted_at=NULL,completed_at=NULL,status="open" WHERE id=? AND employer_id=?');
        $r->bind_param('ii', $jid, $empDbId); $r->execute(); $r->close();
        $_SESSION['flash'] = ['type'=>'success','message'=>'✅ Job restored.'];
    }
    header('Location: dashboard_employer.php?tab=myjobs'); exit;
}

/* Close job */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['close_job'])) {
    $jid = (int)($_POST['job_id'] ?? 0);
    if ($jid > 0) {
        $c = $db->prepare('UPDATE jobs SET status="closed" WHERE id=? AND employer_id=?');
        $c->bind_param('ii', $jid, $empDbId); $c->execute(); $c->close();
        $_SESSION['flash'] = ['type'=>'success','message'=>'✅ Job closed.'];
    }
    header('Location: dashboard_employer.php?tab=myjobs'); exit;
}

/* Reopen job */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['open_job'])) {
    $jid = (int)($_POST['job_id'] ?? 0);
    if ($jid > 0) {
        $o = $db->prepare('UPDATE jobs SET status="open" WHERE id=? AND employer_id=?');
        $o->bind_param('ii', $jid, $empDbId); $o->execute(); $o->close();
        $_SESSION['flash'] = ['type'=>'success','message'=>'✅ Job reopened.'];
    }
    header('Location: dashboard_employer.php?tab=myjobs'); exit;
}

/* Update application status */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_app'])) {
    $aid    = (int)($_POST['app_id']     ?? 0);
    $status = trim($_POST['app_status'] ?? '');
    if ($aid > 0 && in_array($status, ['accepted','rejected'], true)) {
        $u = $db->prepare('UPDATE applications SET status=? WHERE id=?');
        $u->bind_param('si', $status, $aid); $u->execute(); $u->close();
        if ($status === 'accepted') {
            $jr = $db->prepare('SELECT job_id FROM applications WHERE id=? LIMIT 1');
            $jr->bind_param('i', $aid); $jr->execute();
            $jrow = $jr->get_result()->fetch_assoc(); $jr->close();
            if ($jrow) {
                $qc = $db->prepare('SELECT j.max_workers, (SELECT COUNT(*) FROM applications a2 WHERE a2.job_id=j.id AND a2.status="accepted") AS acc FROM jobs j WHERE j.id=?');
                $qc->bind_param('i', $jrow['job_id']); $qc->execute();
                $qr = $qc->get_result()->fetch_assoc(); $qc->close();
                if ($qr && (int)$qr['acc'] >= (int)$qr['max_workers']) {
                    $ac = $db->prepare('UPDATE jobs SET status="closed" WHERE id=?');
                    $ac->bind_param('i', $jrow['job_id']); $ac->execute(); $ac->close();
                }
            }
        }
        $_SESSION['flash'] = ['type'=>'success','message'=> $status==='accepted' ? '✅ Application accepted.' : '❌ Application rejected.'];
    }
    header('Location: dashboard_employer.php?tab=applications'); exit;
}

/* ================================================================
   PAGE RENDER — load all data then output HTML
   ================================================================ */

/* Auto-expire jobs past expiry date */
$db->query("UPDATE jobs SET status='closed' WHERE expiry_date IS NOT NULL AND expiry_date < CURDATE() AND status='open' AND deleted_at IS NULL");

$flash   = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$allowedTabs = ['overview','postjob','myjobs','history','applications','labourers','requests','profile'];
$openTab     = in_array($_GET['tab'] ?? '', $allowedTabs, true) ? $_GET['tab'] : 'overview';

$empName = htmlspecialchars($_SESSION['user_name'] ?? '');
$empUid  = htmlspecialchars($_SESSION['user_uid']  ?? '');

/* Profile */
$pr = $db->prepare('SELECT id,user_id,name,phone,location,company,status,created_at FROM users WHERE id=? LIMIT 1');
$pr->bind_param('i', $empDbId); $pr->execute();
$profile = $pr->get_result()->fetch_assoc() ?? []; $pr->close();

/* Active jobs */
$js = $db->prepare(
    'SELECT j.id, j.title, j.location, j.wage, j.skills, j.description, j.duration,
            j.status, j.created_at, j.expiry_date,
            COALESCE(j.max_workers, 1)                                   AS max_workers,
            COUNT(a.id)                                                   AS total_apps,
            COALESCE(SUM(CASE WHEN a.status="accepted" THEN 1 ELSE 0 END),0) AS accepted_count,
            COALESCE(SUM(CASE WHEN a.status="pending"  THEN 1 ELSE 0 END),0) AS pending_count
     FROM jobs j
     LEFT JOIN applications a ON a.job_id = j.id
     WHERE j.employer_id = ? AND j.deleted_at IS NULL
     GROUP BY j.id
     ORDER BY j.created_at DESC'
);
$js->bind_param('i', $empDbId); $js->execute();
$myJobs = $js->get_result()->fetch_all(MYSQLI_ASSOC); $js->close();

/* History */
$hs = $db->prepare(
    'SELECT j.id, j.title, j.location, j.wage, j.skills, j.status,
            j.created_at, j.deleted_at, j.expiry_date,
            COALESCE(j.max_workers, 1)      AS max_workers,
            COALESCE(j.completed_at, NULL)  AS completed_at,
            COALESCE(j.completion_note, "") AS completion_note,
            COUNT(a.id) AS total_apps,
            COALESCE(SUM(CASE WHEN a.status="accepted" THEN 1 ELSE 0 END),0) AS accepted_count
     FROM jobs j
     LEFT JOIN applications a ON a.job_id = j.id
     WHERE j.employer_id = ? AND j.deleted_at IS NOT NULL
     GROUP BY j.id
     ORDER BY j.deleted_at DESC'
);
$hs->bind_param('i', $empDbId); $hs->execute();
$historyJobs = $hs->get_result()->fetch_all(MYSQLI_ASSOC); $hs->close();

/* Applications on my jobs */
$as = $db->prepare(
    'SELECT a.id, a.status, a.applied_at,
            j.id    AS job_db_id,    j.title    AS job_title,
            j.location AS job_location, j.wage  AS job_wage,
            COALESCE(j.max_workers,1) AS max_workers,
            (SELECT COUNT(*) FROM applications a2 WHERE a2.job_id=j.id AND a2.status="accepted") AS job_accepted_count,
            u.id    AS labour_db_id, u.user_id  AS labour_uid,
            u.name  AS labour_name,  u.phone    AS labour_phone,
            u.location AS labour_location,      u.skills AS labour_skill,
            COALESCE(u.rating,0)         AS labour_rating,
            COALESCE(u.ratings_count,0)  AS labour_rc,
            COALESCE(u.availability,"available") AS labour_avail,
            COALESCE(u.id_proof_path,"")  AS labour_proof,
            u.created_at AS labour_joined
     FROM applications a
     JOIN jobs  j ON j.id  = a.job_id
     JOIN users u ON u.id  = a.labour_id
     WHERE j.employer_id = ? AND j.deleted_at IS NULL
     ORDER BY a.applied_at DESC'
);
$as->bind_param('i', $empDbId); $as->execute();
$allApps = $as->get_result()->fetch_all(MYSQLI_ASSOC); $as->close();

/* Work requests — initialized empty in case table doesn't exist yet */
$workRequests = [];
$wrQ = $db->prepare(
    'SELECT wr.id, wr.status, wr.message, wr.created_at,
            COALESCE(wr.cancelled_at, NULL) AS cancelled_at,
            u.id   AS labour_db_id,  u.user_id AS labour_uid,
            u.name AS labour_name,   u.phone   AS labour_phone,
            u.location AS labour_location,
            COALESCE(u.skills,"")         AS labour_skill,
            COALESCE(u.rating,0)          AS labour_rating,
            COALESCE(u.availability,"available") AS labour_avail,
            j.title AS job_title,    j.id AS job_db_id
     FROM work_requests wr
     JOIN  users u ON u.id  = wr.labour_id
     LEFT JOIN jobs j ON j.id = wr.job_id
     WHERE wr.employer_id = ?
     ORDER BY wr.created_at DESC'
);
if ($wrQ) {
    $wrQ->bind_param('i', $empDbId); $wrQ->execute();
    $workRequests = $wrQ->get_result()->fetch_all(MYSQLI_ASSOC);
    $wrQ->close();
}

/* All active labourers */
$ls = $db->prepare(
    'SELECT id, user_id, name, phone, location,
            COALESCE(skills,"")              AS skills,
            COALESCE(rating,0)               AS rating,
            COALESCE(ratings_count,0)        AS ratings_count,
            COALESCE(availability,"available") AS availability,
            COALESCE(availability_data,"")   AS availability_data,
            created_at
     FROM users WHERE role="labour" AND status="active"
     ORDER BY rating DESC, created_at DESC'
);
$ls->execute();
$labourers = $ls->get_result()->fetch_all(MYSQLI_ASSOC); $ls->close();

/* Build helper sets */
$appliedLabourIds   = array_unique(array_map('intval', array_column($allApps, 'labour_db_id')));
$assignedLabourIds  = array_unique(array_map('intval',
    array_column(array_filter($allApps, fn($a) => $a['status'] === 'accepted'), 'labour_db_id')
));
/* Labourers with an ACCEPTED work request (already working) */
$acceptedWRLabourIds = array_unique(array_map('intval',
    array_column(array_filter($workRequests, fn($r) => $r['status'] === 'accepted'), 'labour_db_id')
));
/* Pending WR labour IDs — only used for "all open jobs already requested" check */
$pendingWRLabourIds = array_unique(array_map('intval',
    array_column(array_filter($workRequests, fn($r) => $r['status'] === 'pending'), 'labour_db_id')
));
$requestedLabourIds = $pendingWRLabourIds; /* kept for filter compat */
$labourJobMap = [];
foreach ($allApps as $ap) {
    $lid = (int)$ap['labour_db_id'];
    $labourJobMap[$lid][] = (int)$ap['job_db_id'];
}
/* Map: job_id → count of accepted work requests for that job */
$wrAcceptedByJob = [];
foreach ($workRequests as $wr) {
    if ($wr['status'] === 'accepted' && !empty($wr['job_db_id'])) {
        $jid = (int)$wr['job_db_id'];
        $wrAcceptedByJob[$jid] = ($wrAcceptedByJob[$jid] ?? 0) + 1;
    }
}
/* Per-labour per-job pending WR map:  labour_id → [job_id, job_id, ...]
   Used in Find Labourers to show "Already requested for THIS job" warning
   while still allowing requests for OTHER jobs */
$wrPendingByLabour = [];
foreach ($workRequests as $wr) {
    if ($wr['status'] === 'pending') {
        $lid = (int)$wr['labour_db_id'];
        $jid = !empty($wr['job_db_id']) ? (int)$wr['job_db_id'] : 0;
        $wrPendingByLabour[$lid][] = $jid;
    }
}

/* Stats */
$totalJobs    = count($myJobs);
$openJobs     = count(array_filter($myJobs,     fn($j) => $j['status'] === 'open'));
$totalApps    = count($allApps);
$pendingApps  = count(array_filter($allApps,    fn($a) => $a['status'] === 'pending'));
$acceptedApps = count(array_filter($allApps,    fn($a) => $a['status'] === 'accepted'));
$rejectedApps = count(array_filter($allApps,    fn($a) => $a['status'] === 'rejected'));
$pendingWR    = count(array_filter($workRequests, fn($r) => $r['status'] === 'pending'));

/* Skills */
$SKILLS = [
    ''             => '— Select skill —',
    'electrician'  => 'Electrician',
    'plumbing'     => 'Plumbing',
    'carpentry'    => 'Carpentry',
    'painting'     => 'Painting',
    'cleaning'     => 'Cleaning',
    'loading_moving'=> 'Loading / Moving',
    'welding'      => 'Welding',
    'ac_repair'    => 'AC Repair',
    'gardening'    => 'Gardening',
    'masonry'      => 'Masonry',
    'other'        => 'Other / General Labour',
];

/* Helpers */
function badge(string $s, array $map): string {
    [$bg, $fg] = $map[$s] ?? ['#f1f5f9','#475569'];
    return "<span style='background:{$bg};color:{$fg};padding:3px 10px;border-radius:20px;font-size:11px;font-weight:700;display:inline-block;white-space:nowrap;'>".ucfirst($s)."</span>";
}
function jBadge(string $s): string { return badge($s, ['open'=>['#dcfce7','#166534'],'closed'=>['#f1f5f9','#475569'],'cancelled'=>['#fef3c7','#92400e']]); }
function aBadge(string $s): string { return badge($s, ['pending'=>['#fef3c7','#92400e'],'accepted'=>['#dcfce7','#166534'],'rejected'=>['#fee2e2','#991b1b'],'cancelled'=>['#f1f5f9','#475569']]); }
function avBadge(string $s): string { return badge($s, ['available'=>['#dcfce7','#166534'],'busy'=>['#fef3c7','#92400e'],'unavailable'=>['#fee2e2','#991b1b']]); }
function stars(float $r): string {
    $out = '';
    for ($i = 1; $i <= 5; $i++) $out .= $r >= $i ? '★' : ($r >= $i - 0.5 ? '½' : '☆');
    return $out;
}
function dLeft(?string $d): string {
    if (!$d) return '<small style="color:#94a3b8;">No expiry</small>';
    $diff = ceil((strtotime($d) - time()) / 86400);
    if ($diff < 0) return '<span style="color:#ef4444;font-weight:700;font-size:11px;">Expired</span>';
    $c = $diff <= 3 ? '#f97316' : '#166534';
    return "<span style='color:{$c};font-weight:600;font-size:11px;'>{$diff}d left</span><br><small style='color:#94a3b8;font-size:10px;'>".date('d M Y',strtotime($d))."</small>";
}
$csrf = (function() {
    if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8');
})();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Employer Dashboard – LabourConnect</title>
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
body{font-family:'Segoe UI',system-ui,sans-serif;background:#f1f5f9;display:flex;flex-direction:column;min-height:100vh;}
/* Topbar */
.topbar{display:flex;justify-content:space-between;align-items:center;background:linear-gradient(135deg,#1e3a8a,#1e40af);padding:0 20px;height:60px;position:sticky;top:0;z-index:100;box-shadow:0 3px 12px rgba(0,0,0,.25);}
.t-logo{font-size:18px;font-weight:800;color:#fff;}.t-logo span{color:#93c5fd;}
.t-right{display:flex;align-items:center;gap:10px;}
.t-name{font-size:13px;color:#bfdbfe;}
.uid-chip{background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:4px 12px;border-radius:20px;font-size:12px;font-weight:700;}
.logout-a{background:#ef4444;color:#fff;border:none;padding:6px 14px;border-radius:7px;cursor:pointer;font-size:12px;font-weight:600;text-decoration:none;}
/* Layout */
.page{display:flex;flex:1;}
/* Sidebar */
.sb{width:220px;min-width:220px;background:linear-gradient(180deg,#1e3a8a,#0f172a);padding:14px 8px;display:flex;flex-direction:column;gap:3px;min-height:calc(100vh - 60px);}
.sb-id{text-align:center;background:rgba(255,255,255,.07);border-radius:10px;padding:12px 8px;margin-bottom:12px;border:1px solid rgba(255,255,255,.09);}
.sb-id .lbl{font-size:9px;color:#64748b;font-weight:700;text-transform:uppercase;letter-spacing:1px;}
.sb-id .val{font-size:15px;font-weight:800;color:#f59e0b;margin-top:3px;}
.sb-id .nm{font-size:11px;color:#94a3b8;margin-top:2px;}
.sb-id .co{font-size:10px;color:#60a5fa;margin-top:1px;}
.nb{display:flex;align-items:center;gap:8px;width:100%;padding:9px 11px;background:transparent;border:none;border-radius:8px;color:#94a3b8;font-size:12px;font-weight:500;cursor:pointer;text-align:left;transition:.2s;}
.nb:hover,.nb.active{background:rgba(255,255,255,.11);color:#fff;}
.nb.active{color:#93c5fd;font-weight:700;}
.nbadge{margin-left:auto;padding:1px 6px;border-radius:8px;font-size:10px;font-weight:700;background:#ef4444;color:#fff;}
.nbadge.b{background:#2563eb;}
.sp{flex:1;}
.nb-out{display:flex;align-items:center;gap:8px;width:100%;padding:9px 11px;background:rgba(239,68,68,.14);border:none;border-radius:8px;color:#fca5a5;font-size:12px;font-weight:600;cursor:pointer;margin-top:6px;}
.nb-out:hover{background:rgba(239,68,68,.28);}
/* Main */
.main{flex:1;padding:20px;overflow-y:auto;}
.sec{display:none;} .sec.active{display:block;}
.sh{display:flex;justify-content:space-between;align-items:center;margin-bottom:18px;flex-wrap:wrap;gap:8px;}
.sh h1{font-size:19px;font-weight:700;color:#0f172a;}
.chip{background:#e2e8f0;color:#475569;padding:3px 10px;border-radius:20px;font-size:11px;font-weight:700;}
/* Flash */
.flash{padding:10px 14px;border-radius:8px;margin-bottom:14px;font-size:13px;font-weight:500;}
.fs{background:#dcfce7;color:#166534;border-left:4px solid #22c55e;}
.fe{background:#fee2e2;color:#991b1b;border-left:4px solid #ef4444;}
/* Stats */
.sg{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:12px;margin-bottom:20px;}
.sc{background:#fff;padding:16px 12px;border-radius:12px;box-shadow:0 4px 12px rgba(0,0,0,.07);border-left:4px solid #2563eb;}
.sc.g{border-color:#22c55e;} .sc.o{border-color:#f97316;} .sc.y{border-color:#f59e0b;} .sc.r{border-color:#ef4444;}
.sc label{font-size:10px;color:#64748b;font-weight:700;text-transform:uppercase;letter-spacing:.4px;display:block;margin-bottom:6px;}
.sc .v{font-size:26px;font-weight:800;color:#0f172a;}
.sc .s{font-size:10px;color:#94a3b8;margin-top:2px;}
/* Form */
.fc{background:#fff;border-radius:14px;padding:22px;box-shadow:0 4px 16px rgba(0,0,0,.07);max-width:680px;}
.fc h2{font-size:17px;font-weight:700;color:#0f172a;margin-bottom:16px;}
.fg{margin-bottom:13px;} .fg label{display:block;margin-bottom:4px;font-size:12px;font-weight:600;color:#374151;}
.fg input,.fg textarea,.fg select{width:100%;padding:9px 12px;border:1px solid #e2e8f0;border-radius:8px;font-size:13px;color:#0f172a;background:#fff;transition:border-color .2s;}
.fg input:focus,.fg textarea:focus,.fg select:focus{outline:none;border-color:#2563eb;box-shadow:0 0 0 3px rgba(37,99,235,.1);}
.fg-r{display:flex;gap:12px;} .fg-r .fg{flex:1;}
.req{color:#ef4444;}
.hint{font-size:10px;color:#94a3b8;margin-top:2px;}
.pb{width:100%;padding:11px;background:linear-gradient(135deg,#2563eb,#1d4ed8);color:#fff;border:none;border-radius:10px;font-size:14px;font-weight:700;cursor:pointer;margin-top:4px;}
.pb:hover{opacity:.9;}
/* Table */
.tw{background:#fff;border-radius:12px;box-shadow:0 4px 12px rgba(0,0,0,.07);overflow:auto;}
.dt{width:100%;border-collapse:collapse;min-width:500px;}
.dt th{background:#f8fafc;padding:9px 11px;text-align:left;font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.3px;border-bottom:2px solid #e2e8f0;white-space:nowrap;}
.dt td{padding:9px 11px;border-bottom:1px solid #f1f5f9;font-size:12px;color:#374151;vertical-align:middle;}
.dt tbody tr:hover{background:#f8fafc;}
.uc{font-weight:700;font-size:11px;color:#f59e0b;}
.sk{background:#eff6ff;color:#1d4ed8;padding:2px 7px;border-radius:6px;font-size:11px;font-weight:600;}
/* Buttons */
.btn{padding:5px 10px;border-radius:6px;border:none;cursor:pointer;font-size:11px;font-weight:600;white-space:nowrap;}
.btn:hover{opacity:.85;}
.bs{background:#22c55e;color:#fff;} .bd{background:#ef4444;color:#fff;} .bw{background:#f59e0b;color:#fff;} .bb{background:#2563eb;color:#fff;} .bgr{background:#64748b;color:#fff;}
.ag{display:flex;gap:4px;flex-wrap:wrap;}
/* Labour cards */
.lg{display:grid;grid-template-columns:repeat(auto-fill,minmax(255px,1fr));gap:14px;}
.lc{background:#fff;border-radius:13px;padding:15px;box-shadow:0 4px 12px rgba(0,0,0,.07);transition:transform .2s;border-top:3px solid #2563eb;}
.lc:hover{transform:translateY(-2px);}
.lab-hidden{display:none!important;}
.lct{display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:8px;}
.lav{width:38px;height:38px;border-radius:50%;background:linear-gradient(135deg,#2563eb,#38bdf8);display:flex;align-items:center;justify-content:center;color:#fff;font-size:15px;font-weight:800;flex-shrink:0;}
.ln{font-size:13px;font-weight:700;color:#0f172a;}
.lu{font-size:10px;font-weight:700;color:#f59e0b;}
.li{font-size:11px;color:#475569;margin:2px 0;}
.rs{color:#f59e0b;font-size:11px;}
.la{display:flex;gap:5px;margin-top:10px;flex-wrap:wrap;}
.la button{flex:1;min-width:60px;padding:6px 4px;border-radius:7px;border:none;cursor:pointer;font-size:10px;font-weight:700;}
.ba{background:#eff6ff;color:#1d4ed8;border:1.5px solid #bfdbfe;} .ba:hover{background:#2563eb;color:#fff;border-color:#2563eb;}
.br{background:#fdf4ff;color:#7c3aed;border:1.5px solid #e9d5ff;} .br:hover{background:#8b5cf6;color:#fff;border-color:#8b5cf6;}
.bra{background:#fffbeb;color:#92400e;border:1.5px solid #fde68a;} .bra:hover{background:#f59e0b;color:#fff;border-color:#f59e0b;}
/* Search row */
.sr{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;background:#fff;padding:12px 14px;border-radius:10px;box-shadow:0 3px 8px rgba(0,0,0,.05);}
.sr input,.sr select{flex:1;min-width:100px;padding:7px 10px;border:1px solid #e2e8f0;border-radius:7px;font-size:12px;background:#fff;}
.sr input:focus,.sr select:focus{outline:none;border-color:#2563eb;}
.cb{padding:7px 12px;background:#f1f5f9;color:#475569;border:none;border-radius:7px;font-size:11px;font-weight:600;cursor:pointer;}
/* Profile */
.pg{display:grid;grid-template-columns:240px 1fr;gap:18px;}
.pcard{background:#fff;border-radius:14px;padding:20px;box-shadow:0 4px 12px rgba(0,0,0,.07);text-align:center;display:flex;flex-direction:column;align-items:center;gap:8px;}
.av{width:80px;height:80px;border-radius:50%;background:linear-gradient(135deg,#1e3a8a,#2563eb);display:flex;align-items:center;justify-content:center;font-size:30px;color:#fff;font-weight:800;margin-bottom:4px;position:relative;overflow:hidden;}
.av img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;border-radius:50%;}
.pe{position:absolute;bottom:1px;right:1px;background:#f59e0b;color:#fff;width:22px;height:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:10px;cursor:pointer;z-index:2;}
.puid{background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:4px 12px;border-radius:18px;font-size:12px;font-weight:800;}
.pname{font-size:16px;font-weight:700;color:#0f172a;}
.pco{font-size:12px;color:#2563eb;font-weight:600;}
.ploc,.psince{font-size:10px;color:#94a3b8;}
.pst{padding:3px 9px;border-radius:18px;font-size:11px;font-weight:700;background:#dcfce7;color:#166534;}
.pi{border-top:1px solid #f1f5f9;padding-top:8px;width:100%;}
.pi div{font-size:11px;color:#475569;margin-bottom:4px;}
.pi span{color:#0f172a;font-weight:500;}
.pfc{background:#fff;border-radius:14px;padding:20px;box-shadow:0 4px 12px rgba(0,0,0,.07);}
.tabs{display:flex;gap:6px;margin-bottom:16px;border-bottom:2px solid #f1f5f9;padding-bottom:10px;flex-wrap:wrap;}
.tab{padding:5px 13px;border:none;border-radius:18px;background:#f1f5f9;color:#64748b;font-size:11px;font-weight:600;cursor:pointer;}
.tab.active{background:#2563eb;color:#fff;}
.tp{display:none;} .tp.active{display:block;}
.sb2{width:100%;padding:10px;background:#2563eb;color:#fff;border:none;border-radius:9px;font-size:13px;font-weight:700;cursor:pointer;margin-top:4px;}
.sm{margin-top:6px;text-align:center;font-size:12px;font-weight:500;min-height:14px;}
/* Modal */
.modal{display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:500;overflow-y:auto;}
.mb{background:#fff;width:460px;max-width:95vw;margin:70px auto 40px;border-radius:14px;padding:22px;position:relative;}
.mc{position:absolute;top:12px;right:14px;font-size:19px;cursor:pointer;color:#64748b;background:none;border:none;}
.mb h3{font-size:16px;font-weight:700;margin-bottom:10px;}
.mr{font-size:12px;color:#475569;margin:4px 0;} .mr span{color:#0f172a;font-weight:500;}
.ms{margin-top:12px;padding:12px;background:#f8fafc;border-radius:9px;}
.ms h4{font-size:11px;font-weight:700;color:#0f172a;margin-bottom:7px;}
.star{font-size:22px;cursor:pointer;color:#d1d5db;background:none;border:none;line-height:1;}
.star.lit{color:#f59e0b;}
.mi{width:100%;padding:8px 11px;border:1px solid #e2e8f0;border-radius:7px;font-size:12px;margin-top:5px;background:#fff;}
.mi:focus{outline:none;border-color:#2563eb;}
.msel{width:100%;padding:8px 11px;border:1px solid #e2e8f0;border-radius:7px;font-size:12px;margin-top:5px;background:#fff;}
.mbtn{width:100%;padding:9px;border:none;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;margin-top:6px;}
.mbs{background:#22c55e;color:#fff;} .mbp{background:#8b5cf6;color:#fff;} .mbw{background:#f59e0b;color:#fff;} .mbd{background:#ef4444;color:#fff;}
/* Empty */
.es{text-align:center;padding:40px 16px;color:#94a3b8;font-size:13px;}
.es .ic{font-size:36px;margin-bottom:10px;display:block;}
/* Toast */
#toast{position:fixed;bottom:20px;right:20px;background:#0f172a;color:#fff;padding:12px 16px;border-radius:10px;font-size:13px;z-index:9999;display:none;max-width:300px;box-shadow:0 8px 24px rgba(0,0,0,.2);}
/* Responsive */
@media(max-width:860px){.pg{grid-template-columns:1fr;}.fg-r{flex-direction:column;}}
@media(max-width:600px){.page{flex-direction:column;}.sb{width:100%;min-height:auto;}.main{padding:12px;}}
</style>
</head>
<body>
<div id="toast"></div>

<header class="topbar">
    <div class="t-logo">Labour<span>Connect</span></div>
    <div class="t-right">
        <span class="t-name">🏢 <?= $empName ?></span>
        <span class="uid-chip"><?= $empUid ?></span>
        <a href="logout.php" class="logout-a">Logout</a>
    </div>
</header>

<div class="page">
<aside class="sb">
    <div class="sb-id">
        <div class="lbl">Employer ID</div>
        <div class="val"><?= $empUid ?></div>
        <div class="nm"><?= $empName ?></div>
        <?php if (!empty($profile['company'])): ?><div class="co">🏢 <?= htmlspecialchars($profile['company']) ?></div><?php endif; ?>
    </div>
    <button class="nb" id="nb-overview"     onclick="go('overview')">📊 Overview</button>
    <button class="nb" id="nb-postjob"      onclick="go('postjob')">📝 Post Job</button>
    <button class="nb" id="nb-myjobs"       onclick="go('myjobs')">💼 My Jobs
        <?php if ($openJobs): ?><span class="nbadge b"><?= $openJobs ?></span><?php endif; ?>
    </button>
    <button class="nb" id="nb-history"      onclick="go('history')">🗂 History
        <?php if (count($historyJobs)): ?><span class="nbadge b"><?= count($historyJobs) ?></span><?php endif; ?>
    </button>
    <button class="nb" id="nb-applications" onclick="go('applications')">📋 Applications
        <?php if ($pendingApps): ?><span class="nbadge"><?= $pendingApps ?></span><?php endif; ?>
    </button>
    <button class="nb" id="nb-labourers"    onclick="go('labourers')">👷 Find Labourers
        <span class="nbadge b"><?= count($labourers) ?></span>
    </button>
    <button class="nb" id="nb-requests"     onclick="go('requests')">📨 Work Requests
        <?php if ($pendingWR): ?><span class="nbadge"><?= $pendingWR ?></span><?php endif; ?>
    </button>
    <button class="nb" id="nb-profile"      onclick="go('profile')">👤 My Profile</button>
    <div class="sp"></div>
    <button class="nb-out" onclick="location.href='logout.php'">🚪 Logout</button>
</aside>

<main class="main">
<?php if ($flash): ?>
<div class="flash <?= $flash['type']==='success' ? 'fs' : 'fe' ?>"><?= htmlspecialchars($flash['message']) ?></div>
<?php endif; ?>

<!-- OVERVIEW -->
<section id="sec-overview" class="sec">
    <div class="sh"><h1>Overview</h1><span class="chip"><?= date('d M Y, h:i A') ?></span></div>
    <div class="sg">
        <div class="sc y"><label>Employer ID</label><div class="v" style="font-size:16px;"><?= $empUid ?></div><div class="s"><?= htmlspecialchars($profile['company'] ?? 'Set company name') ?></div></div>
        <div class="sc"><label>Jobs Posted</label><div class="v"><?= $totalJobs ?></div><div class="s"><?= $openJobs ?> open</div></div>
        <div class="sc o"><label>Pending Apps</label><div class="v"><?= $pendingApps ?></div><div class="s">Need response</div></div>
        <div class="sc g"><label>Accepted</label><div class="v"><?= $acceptedApps ?></div><div class="s">of <?= $totalApps ?> total</div></div>
        <div class="sc"><label>Labourers</label><div class="v"><?= count($labourers) ?></div><div class="s">Active on platform</div></div>
    </div>
    <?php $pl = array_slice(array_values(array_filter($allApps, fn($a)=>$a['status']==='pending')), 0, 5); ?>
    <div class="sh" style="margin-top:6px;"><h1 style="font-size:16px;">Pending Applications</h1>
        <?php if ($totalApps > 5): ?><button onclick="go('applications')" style="background:#2563eb;color:#fff;border:none;padding:6px 14px;border-radius:16px;cursor:pointer;font-size:11px;font-weight:600;">View All →</button><?php endif; ?>
    </div>
    <?php if (empty($pl)): ?>
    <div class="es"><span class="ic">📋</span><p>No pending applications.</p>
        <?php if (!$totalJobs): ?><button onclick="go('postjob')" style="margin-top:10px;background:#2563eb;color:#fff;border:none;padding:9px 18px;border-radius:9px;cursor:pointer;font-size:12px;font-weight:600;">📝 Post Your First Job</button><?php endif; ?>
    </div>
    <?php else: ?>
    <div class="tw"><table class="dt">
        <thead><tr><th>Labourer</th><th>ID</th><th>Skill</th><th>Job</th><th>Wage</th><th>Applied</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach ($pl as $ap): ?>
        <tr>
            <td><strong><?= htmlspecialchars($ap['labour_name']) ?></strong><br><small style="color:#64748b;">📞 <?= htmlspecialchars($ap['labour_phone']) ?></small></td>
            <td class="uc"><?= htmlspecialchars($ap['labour_uid']) ?></td>
            <td><?= $ap['labour_skill'] ? '<span class="sk">'.htmlspecialchars($ap['labour_skill']).'</span>' : '—' ?></td>
            <td><?= htmlspecialchars($ap['job_title']) ?></td>
            <td><strong>₹<?= number_format((float)$ap['job_wage'],0) ?></strong></td>
            <td><?= date('d M Y',strtotime($ap['applied_at'])) ?></td>
            <td class="ag">
                <form method="post" style="display:inline;"><input type="hidden" name="app_id" value="<?= $ap['id'] ?>"><input type="hidden" name="app_status" value="accepted"><button type="submit" name="update_app" class="btn bs">✓</button></form>
                <form method="post" style="display:inline;"><input type="hidden" name="app_id" value="<?= $ap['id'] ?>"><input type="hidden" name="app_status" value="rejected"><button type="submit" name="update_app" class="btn bd">✗</button></form>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<!-- POST JOB -->
<section id="sec-postjob" class="sec">
    <div class="sh"><h1>Post a New Job</h1></div>
    <div class="fc">
        <h2>📝 Job Details</h2>
        <form method="post" action="dashboard_employer.php">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <div class="fg"><label>Job Title <span class="req">*</span></label>
                <input type="text" name="title" placeholder="e.g. House Wiring, Plumbing Repair" maxlength="150" required></div>
            <div class="fg"><label>Job Description <span class="req">*</span></label>
                <textarea name="description" rows="4" placeholder="Describe the work in detail…" required></textarea></div>
            <div class="fg-r">
                <div class="fg"><label>Location <span class="req">*</span></label>
                    <input type="text" name="location" placeholder="e.g. Coimbatore" maxlength="150" required></div>
                <div class="fg"><label>Required Skill <span class="req">*</span></label>
                    <select name="skills" required>
                        <?php foreach ($SKILLS as $v=>$l): ?><option value="<?= $v ?>"><?= $l ?></option><?php endforeach; ?>
                    </select></div>
            </div>
            <div class="fg-r">
                <div class="fg"><label>Daily Wage ₹ <span class="req">*</span></label>
                    <input type="number" name="wage" placeholder="e.g. 800" min="1" step="0.01" required></div>
                <div class="fg"><label>Duration</label>
                    <input type="text" name="duration" placeholder="e.g. 7 days" maxlength="80"></div>
            </div>
            <div class="fg-r">
                <div class="fg"><label>Job Expires On</label>
                    <input type="date" name="expiry_date" min="<?= date('Y-m-d', strtotime('+1 day')) ?>">
                    <div class="hint">Auto-closes on this date. Leave blank = no expiry.</div></div>
                <div class="fg"><label>Workers Needed <span class="req">*</span></label>
                    <input type="number" name="max_workers" value="1" min="1" max="100" required>
                    <div class="hint">Job auto-closes once this many are accepted.</div></div>
            </div>
            <button type="submit" name="post_job" class="pb">🚀 Post Job Now</button>
        </form>
    </div>
</section>

<!-- MY JOBS -->
<section id="sec-myjobs" class="sec">
    <div class="sh"><h1>My Job Posts</h1><span class="chip"><?= $totalJobs ?> total · <?= $openJobs ?> open</span></div>
    <?php if (empty($myJobs)): ?>
    <div class="es"><span class="ic">💼</span><p>No jobs posted yet.</p>
        <button onclick="go('postjob')" style="margin-top:10px;background:#2563eb;color:#fff;border:none;padding:9px 18px;border-radius:9px;cursor:pointer;font-size:12px;font-weight:600;">📝 Post First Job</button></div>
    <?php else: ?>
    <div class="tw"><table class="dt">
        <thead><tr><th>#</th><th>Title</th><th>Skill</th><th>Location</th><th>Wage</th><th>Filled/Max</th><th>Apps</th><th>Status</th><th>Posted</th><th>Expiry</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach ($myJobs as $j): ?>
        <tr>
            <td style="color:#94a3b8;font-size:10px;">#<?= $j['id'] ?></td>
            <td><strong><?= htmlspecialchars($j['title']) ?></strong></td>
            <td><?= $j['skills'] ? '<span class="sk">'.htmlspecialchars($j['skills']).'</span>' : '—' ?></td>
            <td>📍 <?= htmlspecialchars($j['location']) ?></td>
            <td><strong>₹<?= number_format((float)$j['wage'],0) ?></strong></td>
            <?php $wrExtra = $wrAcceptedByJob[(int)$j['id']] ?? 0; $totalFilled = (int)$j['accepted_count'] + $wrExtra; ?>
            <td style="text-align:center;font-weight:700;color:<?= $totalFilled >= (int)$j['max_workers'] ? '#ef4444' : '#2563eb' ?>;"><?= $totalFilled ?>/<?= (int)$j['max_workers'] ?><?= $wrExtra>0?' <small style="color:#8b5cf6;font-size:9px;">(+'.$wrExtra.' WR)</small>':'' ?></td>
            <td><?= (int)$j['total_apps'] ?></td>
            <td><?= jBadge($j['status']) ?></td>
            <td style="font-size:10px;"><?= date('d M Y',strtotime($j['created_at'])) ?></td>
            <td><?= dLeft($j['expiry_date'] ?? null) ?></td>
            <td class="ag">
                <?php if ($j['status']==='open'): ?>
                <form method="post" style="display:inline;"><input type="hidden" name="job_id" value="<?= $j['id'] ?>"><button type="submit" name="close_job" class="btn bw">Close</button></form>
                <?php else: ?>
                <form method="post" style="display:inline;"><input type="hidden" name="job_id" value="<?= $j['id'] ?>"><button type="submit" name="open_job" class="btn bs">Open</button></form>
                <?php endif; ?>
                <button class="btn bb" onclick="openMarkDone(<?= $j['id'] ?>,'<?= htmlspecialchars(addslashes($j['title'])) ?>')">✅ Done</button>
                <form method="post" style="display:inline;" onsubmit="return confirm('Move to History?')"><input type="hidden" name="job_id" value="<?= $j['id'] ?>"><button type="submit" name="delete_job" class="btn bd">🗑</button></form>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<!-- HISTORY -->
<section id="sec-history" class="sec">
    <div class="sh"><h1>Job History</h1><span class="chip"><?= count($historyJobs) ?> jobs</span></div>
    <?php if (empty($historyJobs)): ?>
    <div class="es"><span class="ic">🗂</span><p>No deleted or completed jobs yet.</p></div>
    <?php else: ?>
    <div class="tw"><table class="dt">
        <thead><tr><th>#</th><th>Title</th><th>Skill</th><th>Location</th><th>Wage</th><th>Filled/Max</th><th>Apps</th><th>Result</th><th>Posted</th><th>Completed / Moved</th><th>Note</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach ($historyJobs as $j): ?>
        <tr>
            <td style="color:#94a3b8;font-size:10px;">#<?= $j['id'] ?></td>
            <td><strong><?= htmlspecialchars($j['title']) ?></strong></td>
            <td><?= $j['skills'] ? '<span class="sk">'.htmlspecialchars($j['skills']).'</span>' : '—' ?></td>
            <td>📍 <?= htmlspecialchars($j['location']) ?></td>
            <td>₹<?= number_format((float)$j['wage'],0) ?></td>
            <td style="text-align:center;"><strong><?= (int)$j['accepted_count'] ?>/<?= (int)$j['max_workers'] ?></strong></td>
            <td><?= (int)$j['total_apps'] ?></td>
            <td>
                <?php if (!empty($j['completed_at'])): ?>
                <span style="background:#dcfce7;color:#166534;padding:3px 8px;border-radius:12px;font-size:10px;font-weight:700;">✅ Completed</span>
                <?php elseif (!empty($j['expiry_date']) && strtotime($j['expiry_date']) < time()): ?>
                <span style="background:#fef3c7;color:#92400e;padding:3px 8px;border-radius:12px;font-size:10px;font-weight:700;">⏰ Expired</span>
                <?php else: ?>
                <span style="background:#f1f5f9;color:#475569;padding:3px 8px;border-radius:12px;font-size:10px;font-weight:700;">🗑 Deleted</span>
                <?php endif; ?>
            </td>
            <td style="font-size:10px;"><?= date('d M Y',strtotime($j['created_at'])) ?></td>
            <td style="font-size:10px;">
                <?php if (!empty($j['completed_at'])): ?>
                <span style="color:#166534;font-weight:600;">✅ <?= date('d M Y, h:i A',strtotime($j['completed_at'])) ?></span>
                <?php else: ?>
                <span style="color:#ef4444;"><?= $j['deleted_at'] ? date('d M Y',strtotime($j['deleted_at'])) : '—' ?></span>
                <?php endif; ?>
            </td>
            <td style="font-size:10px;max-width:120px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="<?= htmlspecialchars($j['completion_note'] ?? '') ?>">
                <?= !empty($j['completion_note']) ? htmlspecialchars(mb_substr($j['completion_note'],0,50,'UTF-8')) : '<span style="color:#94a3b8;">—</span>' ?>
            </td>
            <td class="ag">
                <form method="post" style="display:inline;" onsubmit="return confirm('Restore this job?')"><input type="hidden" name="job_id" value="<?= $j['id'] ?>"><button type="submit" name="restore_job" class="btn bs">♻ Restore</button></form>
                <?php /* Rate button only on completed jobs that had accepted labourers */ ?>
                <?php
                $jobAcceptedLabours = array_filter($allApps, fn($a) => (int)$a['job_db_id'] === (int)$j['id'] && $a['status'] === 'accepted');
                /* Also include accepted work request labourers for this job */
                $jobWRAccepted = array_filter($workRequests, fn($r) => !empty($r['job_db_id']) && (int)$r['job_db_id'] === (int)$j['id'] && $r['status'] === 'accepted');
                $rateTargets = array_merge(
                    array_values(array_map(fn($a)=>['id'=>$a['labour_db_id'],'name'=>$a['labour_name'],'user_id'=>$a['labour_uid'],'rating'=>$a['labour_rating'],'ratings_count'=>$a['labour_rc']], $jobAcceptedLabours)),
                    array_values(array_map(fn($r)=>['id'=>$r['labour_db_id'],'name'=>$r['labour_name'],'user_id'=>$r['labour_uid'],'rating'=>$r['labour_rating'],'ratings_count'=>0], $jobWRAccepted))
                );
                ?>
                <?php if (!empty($j['completed_at']) && !empty($rateTargets)): ?>
                <button class="btn" style="background:#f59e0b;color:#fff;" onclick="mRateJob(<?= htmlspecialchars(json_encode($rateTargets),ENT_QUOTES) ?>,'<?= htmlspecialchars(addslashes($j['title'])) ?>')">⭐ Rate Workers</button>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<!-- APPLICATIONS -->
<section id="sec-applications" class="sec">
    <div class="sh"><h1>All Applications</h1><span class="chip"><?= $totalApps ?> total · <?= $pendingApps ?> pending</span></div>
    <div style="display:flex;gap:6px;margin-bottom:12px;flex-wrap:wrap;">
        <button class="tab active" onclick="fApps('all',this)">All (<?= $totalApps ?>)</button>
        <button class="tab" onclick="fApps('pending',this)">Pending (<?= $pendingApps ?>)</button>
        <button class="tab" onclick="fApps('accepted',this)">Accepted (<?= $acceptedApps ?>)</button>
        <button class="tab" onclick="fApps('rejected',this)">Rejected (<?= $rejectedApps ?>)</button>
    </div>
    <?php if (empty($allApps)): ?>
    <div class="es"><span class="ic">📋</span><p>No applications yet.</p></div>
    <?php else: ?>
    <div class="tw"><table class="dt" id="appsTbl">
        <thead><tr><th>Name</th><th>ID</th><th>Phone</th><th>Skill</th><th>Location</th><th>Rating</th><th>Availability</th><th>ID Proof</th><th>Joined</th><th>Job</th><th>Filled/Max</th><th>Wage</th><th>Status</th><th>Applied</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach ($allApps as $ap): ?>
        <tr data-st="<?= $ap['status'] ?>">
            <td><strong><?= htmlspecialchars($ap['labour_name']) ?></strong></td>
            <td class="uc"><?= htmlspecialchars($ap['labour_uid']) ?></td>
            <td>📞 <?= htmlspecialchars($ap['labour_phone']) ?></td>
            <td><?= $ap['labour_skill'] ? '<span class="sk">'.htmlspecialchars($ap['labour_skill']).'</span>' : '—' ?></td>
            <td>📍 <?= htmlspecialchars($ap['labour_location']) ?></td>
            <td><span style="color:#f59e0b;"><?= stars((float)$ap['labour_rating']) ?></span><br><small><?= number_format((float)$ap['labour_rating'],1) ?>/5 (<?= (int)$ap['labour_rc'] ?> reviews)</small></td>
            <td><?= avBadge($ap['labour_avail']) ?></td>
            <td><?= $ap['labour_proof'] ? '<a href="'.htmlspecialchars($ap['labour_proof']).'" target="_blank" style="color:#2563eb;font-size:11px;">📄 View</a>' : '<span style="color:#94a3b8;font-size:10px;">—</span>' ?></td>
            <td style="font-size:10px;"><?= date('d M Y',strtotime($ap['labour_joined'])) ?></td>
            <td><strong><?= htmlspecialchars($ap['job_title']) ?></strong><br><small style="color:#64748b;">📍 <?= htmlspecialchars($ap['job_location']) ?></small></td>
            <td style="text-align:center;font-weight:700;color:<?= (int)$ap['job_accepted_count'] >= (int)$ap['max_workers'] ? '#ef4444' : '#2563eb' ?>;"><?= (int)$ap['job_accepted_count'] ?>/<?= (int)$ap['max_workers'] ?></td>
            <td><strong>₹<?= number_format((float)$ap['job_wage'],0) ?></strong></td>
            <td><?= aBadge($ap['status']) ?></td>
            <td style="font-size:10px;"><?= date('d M Y',strtotime($ap['applied_at'])) ?></td>
            <td class="ag">
                <?php if ($ap['status']==='pending'): ?>
                <form method="post" style="display:inline;"><input type="hidden" name="app_id" value="<?= $ap['id'] ?>"><input type="hidden" name="app_status" value="accepted"><button type="submit" name="update_app" class="btn bs">✓ Accept</button></form>
                <form method="post" style="display:inline;"><input type="hidden" name="app_id" value="<?= $ap['id'] ?>"><input type="hidden" name="app_status" value="rejected"><button type="submit" name="update_app" class="btn bd">✗ Reject</button></form>
                <?php elseif ($ap['status']==='accepted'): ?>
                <form method="post" style="display:inline;"><input type="hidden" name="app_id" value="<?= $ap['id'] ?>"><input type="hidden" name="app_status" value="rejected"><button type="submit" name="update_app" class="btn bw">Revoke</button></form>
                <?php else: ?>
                <form method="post" style="display:inline;"><input type="hidden" name="app_id" value="<?= $ap['id'] ?>"><input type="hidden" name="app_status" value="accepted"><button type="submit" name="update_app" class="btn bs">Re-Accept</button></form>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<!-- FIND LABOURERS -->
<section id="sec-labourers" class="sec">
    <div class="sh"><h1>Find Labourers</h1><span class="chip" id="lcnt"><?= count($labourers) ?> workers</span></div>
    <!-- UID Search (inside this module only) -->
    <div class="sr" style="margin-bottom:8px;">
        <input type="text" id="fUID" placeholder="🔍 Search by Labour ID (e.g. LAB-0001)…" maxlength="12"
               oninput="this.value=this.value.toUpperCase();fLab()"
               style="font-family:inherit;">
        <button class="cb" onclick="clearLab()">Clear All</button>
    </div>
    <div class="sr">
        <select id="fSk" onchange="fLab()"><option value="">All Skills</option>
            <?php foreach ($SKILLS as $v=>$l): if(!$v)continue; ?><option value="<?= $v ?>"><?= $l ?></option><?php endforeach; ?>
        </select>
        <input type="text" id="fLo" placeholder="📍 Location…" oninput="fLab()">
        <select id="fAv" onchange="fLab()"><option value="">Any Availability</option><option value="available">Available</option><option value="busy">Busy</option><option value="unavailable">Unavailable</option></select>
        <input type="date" id="fDt" onchange="fLab()" title="Check labour calendar for this date">
    </div>
    <p style="font-size:10px;color:#94a3b8;margin-bottom:12px;">⚡ <strong>Assign Job</strong> = only for labourers who applied. 📨 <strong>Send Request</strong> = invite any labourer for any open job. You can send multiple requests to the same labourer for different jobs. A ⚠ warning shows if a request already exists for a specific job.</p>
    <?php if (empty($labourers)): ?>
    <div class="es"><span class="ic">👷</span><p>No registered labourers yet.</p></div>
    <?php else: ?>
    <div class="lg" id="labGrid">
        <?php foreach ($labourers as $l):
            $labId       = (int)$l['id'];
            $hasApplied  = in_array($labId, $appliedLabourIds,    true);
            $isAssigned  = in_array($labId, $assignedLabourIds,   true);
            $hasAccWR    = in_array($labId, $acceptedWRLabourIds, true);
            $appliedJobs = $labourJobMap[$labId] ?? [];
            /* Job IDs that already have a pending WR to this labour */
            $pendingWRJobIds = $wrPendingByLabour[$labId] ?? [];
            $calData = [];
            if (!empty($l['availability_data'])) { $d = json_decode($l['availability_data'],true); if(is_array($d)) $calData=$d; }
        ?>
        <div class="lc"
             data-uid="<?= strtoupper(htmlspecialchars($l['user_id'])) ?>"
             data-sk="<?= strtolower(htmlspecialchars($l['skills'])) ?>"
             data-lo="<?= strtolower(htmlspecialchars($l['location'])) ?>"
             data-av="<?= $l['availability'] ?>"
             data-cal="<?= htmlspecialchars(json_encode($calData),ENT_QUOTES) ?>"
             data-id="<?= $labId ?>"
             data-ap="<?= htmlspecialchars(json_encode($appliedJobs),ENT_QUOTES) ?>"
             data-wr-jobs="<?= htmlspecialchars(json_encode($pendingWRJobIds),ENT_QUOTES) ?>"
             id="lcard-<?= $labId ?>">
            <div class="lct">
                <div style="display:flex;gap:7px;align-items:center;">
                    <div class="lav"><?= strtoupper(mb_substr($l['name'],0,1,'UTF-8')) ?></div>
                    <div><div class="ln"><?= htmlspecialchars($l['name']) ?></div><div class="lu"><?= htmlspecialchars($l['user_id']) ?></div></div>
                </div>
                <?= avBadge($l['availability']) ?>
            </div>

            <?php /* Status banners */ ?>
            <?php if ($isAssigned): ?>
            <div style="background:#dcfce7;border:1px solid #86efac;border-radius:8px;padding:5px 10px;font-size:11px;font-weight:700;color:#166534;margin-bottom:6px;">✅ Already Assigned to a Job</div>
            <?php elseif ($hasAccWR): ?>
            <div style="background:#dbeafe;border:1px solid #93c5fd;border-radius:8px;padding:5px 10px;font-size:11px;font-weight:700;color:#1e40af;margin-bottom:6px;">✅ Work Request Accepted</div>
            <?php elseif (!empty($pendingWRJobIds)): ?>
            <div style="background:#fef3c7;border:1px solid #fde68a;border-radius:8px;padding:5px 10px;font-size:11px;font-weight:700;color:#92400e;margin-bottom:6px;">
                ⏳ Request sent for <?= count($pendingWRJobIds) === 1 ? '1 job' : count($pendingWRJobIds).' jobs' ?> — can still request for other jobs
            </div>
            <?php endif; ?>

            <?php if ($l['skills']): ?><div class="li"><span class="sk">🛠 <?= htmlspecialchars($l['skills']) ?></span></div><?php endif; ?>
            <div class="li">📍 <?= htmlspecialchars($l['location']) ?></div>
            <div class="li">📞 <?= htmlspecialchars($l['phone']) ?></div>
            <?php if ((int)$l['ratings_count'] > 0): ?>
            <div class="li"><span class="rs"><?= stars((float)$l['rating']) ?></span> <small style="color:#64748b;"><?= number_format((float)$l['rating'],1) ?>/5 (<?= (int)$l['ratings_count'] ?> review<?= (int)$l['ratings_count']!==1?'s':'' ?>)</small></div>
            <?php else: ?>
            <div class="li" style="color:#94a3b8;font-size:11px;">☆ No ratings yet</div>
            <?php endif; ?>
            <div class="li" style="font-size:10px;color:#94a3b8;">Joined <?= date('d M Y',strtotime($l['created_at'])) ?></div>
            <div class="la">
                <?php if ($isAssigned || $hasAccWR): ?>
                    <button class="ba" disabled style="opacity:.35;cursor:not-allowed;" title="Already working">⚡ Assign</button>
                    <button class="br" disabled style="opacity:.35;cursor:not-allowed;" title="Already working">📨 Request</button>
                <?php else: ?>
                    <?php if ($hasApplied): ?>
                    <button class="ba" onclick="mAssign(<?= htmlspecialchars(json_encode(['id'=>$labId,'name'=>$l['name'],'user_id'=>$l['user_id'],'applied_jobs'=>$appliedJobs]),ENT_QUOTES) ?>)">⚡ Assign</button>
                    <?php else: ?>
                    <button class="ba" disabled style="opacity:.35;cursor:not-allowed;" title="Hasn't applied yet">⚡ Assign</button>
                    <?php endif; ?>
                    <button class="br" onclick="mRequest(<?= htmlspecialchars(json_encode(['id'=>$labId,'name'=>$l['name'],'user_id'=>$l['user_id'],'phone'=>$l['phone'],'skills'=>$l['skills'],'location'=>$l['location'],'rating'=>$l['rating'],'ratings_count'=>$l['ratings_count'],'availability'=>$l['availability'],'wr_jobs'=>$pendingWRJobIds]),ENT_QUOTES) ?>)">📨 Request</button>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <p id="noLab" style="display:none;text-align:center;padding:24px;color:#94a3b8;">No labourers match your search.</p>
    <?php endif; ?>
</section>

<!-- WORK REQUESTS -->
<section id="sec-requests" class="sec">
    <div class="sh"><h1>Work Requests Sent</h1><span class="chip"><?= count($workRequests) ?> total</span></div>
    <?php if (empty($workRequests)): ?>
    <div class="es"><span class="ic">📨</span><p>No work requests sent yet.</p>
        <button onclick="go('labourers')" style="margin-top:10px;background:#8b5cf6;color:#fff;border:none;padding:9px 18px;border-radius:9px;cursor:pointer;font-size:12px;font-weight:600;">👷 Browse Labourers</button></div>
    <?php else: ?>
    <div class="tw"><table class="dt">
        <thead><tr><th>#</th><th>Labourer</th><th>ID</th><th>Phone</th><th>Skill</th><th>Location</th><th>Rating</th><th>Availability</th><th>For Job</th><th>Message</th><th>Status</th><th>Sent On</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach ($workRequests as $wr): ?>
        <tr id="wr-<?= $wr['id'] ?>">
            <td style="color:#94a3b8;font-size:10px;">#<?= $wr['id'] ?></td>
            <td><strong><?= htmlspecialchars($wr['labour_name']) ?></strong></td>
            <td class="uc"><?= htmlspecialchars($wr['labour_uid']) ?></td>
            <td>📞 <?= htmlspecialchars($wr['labour_phone']) ?></td>
            <td><?= $wr['labour_skill'] ? '<span class="sk">'.htmlspecialchars($wr['labour_skill']).'</span>' : '—' ?></td>
            <td>📍 <?= htmlspecialchars($wr['labour_location']) ?></td>
            <td><span style="color:#f59e0b;"><?= stars((float)($wr['labour_rating']??0)) ?></span> <?= number_format((float)($wr['labour_rating']??0),1) ?>/5</td>
            <td><?= avBadge($wr['labour_avail'] ?? 'available') ?></td>
            <td><?= !empty($wr['job_title']) ? htmlspecialchars($wr['job_title']) : '<span style="color:#94a3b8;">—</span>' ?></td>
            <td style="max-width:140px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="<?= htmlspecialchars($wr['message']) ?>"><?= htmlspecialchars(mb_substr($wr['message'],0,45,'UTF-8')) ?><?= mb_strlen($wr['message'],'UTF-8')>45?'…':'' ?></td>
            <td><?= aBadge($wr['status']) ?></td>
            <td style="font-size:10px;"><?= date('d M Y',strtotime($wr['created_at'])) ?></td>
            <td>
                <?php if ($wr['status']==='pending'): ?>
                <button class="btn bd" onclick="cancelWR(<?= $wr['id'] ?>)">✗ Cancel</button>
                <?php elseif ($wr['status']==='cancelled'): ?>
                <span style="font-size:10px;color:#94a3b8;">Cancelled<?= $wr['cancelled_at'] ? '<br>'.date('d M',strtotime($wr['cancelled_at'])) : '' ?></span>
                <?php else: ?>
                <span style="font-size:10px;color:#64748b;"><?= ucfirst($wr['status']) ?></span>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<!-- PROFILE -->
<section id="sec-profile" class="sec">
    <div class="sh"><h1>My Profile</h1><span class="uid-chip"><?= $empUid ?></span></div>
    <div class="pg">
        <div class="pcard">
            <div class="av" id="avBox">
                <span id="avIni"><?= strtoupper(mb_substr($empName,0,1,'UTF-8')) ?></span>
                <img id="avImg" src="" alt="" style="display:none;">
                <label for="picUp" class="pe" title="Change photo">✎</label>
                <input type="file" id="picUp" accept="image/*" hidden>
            </div>
            <div class="puid"><?= $empUid ?></div>
            <div class="pname"><?= $empName ?></div>
            <?php if (!empty($profile['company'])): ?><div class="pco">🏢 <?= htmlspecialchars($profile['company']) ?></div><?php endif; ?>
            <div class="ploc">📍 <?= htmlspecialchars($profile['location'] ?? '') ?></div>
            <div class="pst">● <?= ucfirst($profile['status'] ?? 'active') ?></div>
            <div class="psince">Member since <?= date('d M Y', strtotime($profile['created_at'] ?? 'now')) ?></div>
            <div class="pi">
                <div>📞 <span><?= htmlspecialchars($profile['phone'] ?? '') ?></span></div>
                <div>💼 <?= $totalJobs ?> jobs · <?= $openJobs ?> open</div>
                <div>👥 <?= $totalApps ?> applications</div>
            </div>
        </div>
        <div class="pfc">
            <div class="tabs">
                <button class="tab active" onclick="oTab('t-basic',this)">Basic Info</button>
                <button class="tab" onclick="oTab('t-co',this)">Company</button>
                <button class="tab" onclick="oTab('t-sec',this)">Security</button>
            </div>
            <div id="t-basic" class="tp active">
                <div class="fg"><label>Full Name</label><input type="text" id="pNm" value="<?= $empName ?>"></div>
                <div class="fg-r">
                    <div class="fg"><label>Phone</label><input type="text" id="pPh" value="<?= htmlspecialchars($profile['phone'] ?? '') ?>" maxlength="10"></div>
                    <div class="fg"><label>Location</label><input type="text" id="pLo" value="<?= htmlspecialchars($profile['location'] ?? '') ?>"></div>
                </div>
                <button class="sb2" onclick="saveProf('basic')">💾 Save Changes</button>
                <div class="sm" id="sm-basic"></div>
            </div>
            <div id="t-co" class="tp">
                <div class="fg"><label>Company / Business Name</label><input type="text" id="pCo" value="<?= htmlspecialchars($profile['company'] ?? '') ?>"></div>
                <div class="fg"><label>Business Location</label><input type="text" id="pCL" value="<?= htmlspecialchars($profile['location'] ?? '') ?>"></div>
                <button class="sb2" onclick="saveProf('company')">💾 Save Company Info</button>
                <div class="sm" id="sm-company"></div>
            </div>
            <div id="t-sec" class="tp">
                <p style="font-size:12px;color:#64748b;margin-bottom:12px;">Change your login password.</p>
                <div class="fg"><label>Current Password</label><input type="password" id="pOP"></div>
                <div class="fg"><label>New Password (min 6 chars)</label><input type="password" id="pNP"></div>
                <div class="fg"><label>Confirm New Password</label><input type="password" id="pCP"></div>
                <button class="sb2" onclick="savePwd()">🔒 Update Password</button>
                <div class="sm" id="sm-sec"></div>
            </div>
        </div>
    </div>
</section>

</main>
</div><!-- /page -->

<!-- MODAL -->
<div id="modal" class="modal">
    <div class="mb"><button class="mc" onclick="cModal()">×</button><div id="mBody"></div></div>
</div>

<script>
/* Pass data to JS */
const OPEN_JOBS = <?= json_encode(array_values(array_map(fn($j)=>['id'=>$j['id'],'title'=>$j['title'],'location'=>$j['location']], array_filter($myJobs,fn($j)=>$j['status']==='open')))) ?>;
const OPEN_TAB  = <?= json_encode($openTab) ?>;

/* Navigation */
function go(id) {
    document.querySelectorAll('.sec').forEach(s=>s.classList.remove('active'));
    document.querySelectorAll('.nb').forEach(b=>b.classList.remove('active'));
    document.getElementById('sec-'+id)?.classList.add('active');
    document.getElementById('nb-'+id)?.classList.add('active');
}
document.addEventListener('DOMContentLoaded', () => {
    go(OPEN_TAB);
    const pic = localStorage.getItem('empPic');
    if (pic) { const i=document.getElementById('avImg'),n=document.getElementById('avIni'); if(i){i.src=pic;i.style.display='block';}if(n)n.style.display='none'; }
});

/* Profile tabs */
function oTab(id, btn) {
    document.querySelectorAll('.tp').forEach(p=>p.classList.remove('active'));
    document.querySelectorAll('.tab').forEach(b=>b.classList.remove('active'));
    document.getElementById(id)?.classList.add('active'); if(btn)btn.classList.add('active');
}

/* Toast */
function toast(msg, ok=true) {
    const t=document.getElementById('toast'); t.textContent=msg;
    t.style.background=ok?'#166534':'#991b1b'; t.style.display='block';
    clearTimeout(t._t); t._t=setTimeout(()=>t.style.display='none',3000);
}

/* Profile photo */
document.getElementById('picUp')?.addEventListener('change',()=>{
    const f=document.getElementById('picUp').files[0]; if(!f||!f.type.startsWith('image'))return;
    const r=new FileReader(); r.onload=()=>{const i=document.getElementById('avImg'),n=document.getElementById('avIni');i.src=r.result;i.style.display='block';if(n)n.style.display='none';localStorage.setItem('empPic',r.result);}; r.readAsDataURL(f);
});

/* AJAX */
function api(data) {
    const fd=new FormData(); Object.entries(data).forEach(([k,v])=>{if(v!==null&&v!==undefined)fd.append(k,v);});
    return fetch('dashboard_employer.php',{method:'POST',body:fd}).then(r=>r.json());
}

/* Save profile */
function saveProf(tab) {
    const el=document.getElementById('sm-'+tab), d={};
    if(tab==='basic')   d={ajax_action:'update_profile',name:document.getElementById('pNm').value.trim(),phone:document.getElementById('pPh').value.trim(),location:document.getElementById('pLo').value.trim()};
    if(tab==='company') d={ajax_action:'update_company',company:document.getElementById('pCo').value.trim(),location:document.getElementById('pCL').value.trim()};
    api(d).then(r=>{el.textContent=r.message;el.style.color=r.success?'#166534':'#991b1b';if(r.success)toast(r.message);}).catch(()=>{el.textContent='Network error.';el.style.color='#991b1b';});
}
function savePwd() {
    const op=document.getElementById('pOP').value, np=document.getElementById('pNP').value, cp=document.getElementById('pCP').value, el=document.getElementById('sm-sec');
    if(np.length<6){el.textContent='Min 6 characters.';el.style.color='#991b1b';return;}
    if(np!==cp){el.textContent='Passwords do not match.';el.style.color='#991b1b';return;}
    api({ajax_action:'change_password',old_password:op,new_password:np}).then(r=>{el.textContent=r.message;el.style.color=r.success?'#166534':'#991b1b';if(r.success){['pOP','pNP','pCP'].forEach(i=>document.getElementById(i).value='');toast(r.message);}}).catch(()=>{el.textContent='Error.';el.style.color='#991b1b';});
}

/* Application filter */
function fApps(s,btn) {
    document.querySelectorAll('.tab').forEach(b=>b.classList.remove('active')); if(btn)btn.classList.add('active');
    document.querySelectorAll('#appsTbl tbody tr').forEach(r=>r.style.display=(s==='all'||r.dataset.st===s)?'':'none');
}

/* Labourer filter */
function fLab() {
    const uid=(document.getElementById('fUID')?.value||'').trim().toUpperCase();
    const sk=(document.getElementById('fSk')?.value||'').toLowerCase();
    const lo=(document.getElementById('fLo')?.value||'').toLowerCase();
    const av=(document.getElementById('fAv')?.value||'');
    const dt=(document.getElementById('fDt')?.value||'');
    let v=0;
    document.querySelectorAll('#labGrid .lc').forEach(c=>{
        let m=(!uid||c.dataset.uid.includes(uid))&&(!sk||c.dataset.sk.includes(sk))&&(!lo||c.dataset.lo.includes(lo))&&(!av||c.dataset.av===av);
        if(m&&dt){try{const cal=JSON.parse(c.dataset.cal||'{}');const[y,mo,dy]=dt.split('-');const key=y+'-'+parseInt(mo)+'-'+parseInt(dy);if(cal[key]!=='a')m=false;}catch(e){m=false;}}
        c.style.display=m?'':'none'; if(m)v++;
    });
    const nm=document.getElementById('noLab'); if(nm)nm.style.display=v===0?'block':'none';
    const ch=document.getElementById('lcnt'); if(ch)ch.textContent=v+' worker'+(v!==1?'s':'')+' shown';
}
function clearLab() {
    ['fUID','fLo','fDt'].forEach(i=>{const e=document.getElementById(i);if(e)e.value='';});
    ['fSk','fAv'].forEach(i=>{const e=document.getElementById(i);if(e)e.value='';});
    document.querySelectorAll('#labGrid .lc').forEach(c=>{c.style.display='';});
    const nm=document.getElementById('noLab'); if(nm)nm.style.display='none';
    const ch=document.getElementById('lcnt');
    if(ch)ch.textContent=document.querySelectorAll('#labGrid .lc').length+' workers shown';
}

/* Cancel work request */
function cancelWR(id) {
    if(!confirm('Cancel this work request?'))return;
    api({ajax_action:'cancel_request',wr_id:id}).then(d=>{
        toast(d.message,d.success);
        if(d.success){const row=document.getElementById('wr-'+id); if(row){const cells=[...row.querySelectorAll('td')];if(cells[10])cells[10].innerHTML='<span style="background:#f1f5f9;color:#475569;padding:3px 8px;border-radius:10px;font-size:11px;font-weight:700;">Cancelled</span>';if(cells[12])cells[12].innerHTML='<span style="font-size:10px;color:#94a3b8;">Cancelled</span>';}}
    }).catch(()=>toast('Network error',false));
}

/* Modal state */
let _L=null, _R=0;
const RL=['','⭐ Poor','⭐⭐ Fair','⭐⭐⭐ Good','⭐⭐⭐⭐ Very Good','⭐⭐⭐⭐⭐ Excellent'];

function mAssign(l) {
    _L=l;
    const aIds=(l.applied_jobs||[]).map(Number);
    const elig=OPEN_JOBS.filter(j=>aIds.includes(Number(j.id)));
    const opts=elig.length?elig.map(j=>'<option value="'+j.id+'">#'+j.id+' – '+esc(j.title)+' ('+esc(j.location)+')</option>').join(''):'<option value="">No matching open jobs</option>';
    document.getElementById('mBody').innerHTML='<h3>⚡ Assign to Job</h3><p style="font-size:12px;color:#475569;margin-bottom:10px;">Assign <strong>'+esc(l.name)+'</strong> <span style="background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:2px 7px;border-radius:8px;font-size:10px;font-weight:700;">'+esc(l.user_id)+'</span> to a job they applied for.</p><div class="ms"><h4>Select Job</h4><select class="msel" id="aJob">'+opts+'</select><button class="mbtn mbs" onclick="doAssign()" '+(elig.length?'':'disabled')+'>⚡ Assign Now</button>'+(elig.length?'':'<p style="color:#ef4444;font-size:10px;margin-top:4px;">⚠ No matching open jobs found.</p>')+'</div>';
    document.getElementById('modal').style.display='block';
}
function doAssign() {
    const jid=parseInt(document.getElementById('aJob')?.value||0);
    if(!jid){toast('Select a job.',false);return;}
    api({ajax_action:'assign_job',labour_id:_L.id,job_id:jid}).then(d=>{
        toast(d.message,d.success);
        if(d.success){
            cModal();
            /* Update card to show Assigned status */
            const card = document.getElementById('lcard-'+_L.id);
            if (card) {
                let banner = document.getElementById('req-badge-'+_L.id);
                if (!banner) {
                    banner = document.createElement('div');
                    banner.id = 'req-badge-'+_L.id;
                    const firstLi = card.querySelector('.li');
                    card.insertBefore(banner, firstLi);
                }
                banner.style.cssText = 'background:#dcfce7;border:1px solid #86efac;border-radius:8px;padding:5px 10px;font-size:11px;font-weight:700;color:#166534;margin-bottom:6px;';
                banner.textContent = '✅ Assigned to Job';
                card.querySelectorAll('.br,.ba').forEach(btn=>{btn.disabled=true;btn.style.opacity='.35';btn.style.cursor='not-allowed';});
            }
        }
    }).catch(()=>toast('Network error',false));
}

function mRequest(l) {
    _L=l;
    const wrJobs = (l.wr_jobs || []).map(Number); /* job IDs with pending WR to this labour */
    /* Build job options — mark jobs that already have a pending WR */
    const opts = '<option value="">— No specific job —</option>' +
        OPEN_JOBS.map(j => {
            const alreadySent = wrJobs.includes(Number(j.id));
            return '<option value="'+j.id+'"'+(alreadySent?' data-sent="1"':'')+'>#'+j.id+' – '+esc(j.title)+(alreadySent?' ⚠ Already Requested':'')+' ('+esc(j.location)+')</option>';
        }).join('');

    document.getElementById('mBody').innerHTML =
        '<h3>📨 Send Work Request</h3>' +
        '<div class="ms"><h4>Labourer</h4>' +
        '<div class="mr">👤 <span>'+esc(l.name)+'</span> <span style="background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:2px 7px;border-radius:8px;font-size:10px;font-weight:700;margin-left:4px;">'+esc(l.user_id)+'</span></div>' +
        '<div class="mr">🛠 Skill: <span>'+esc(l.skills||'Not specified')+'</span></div>' +
        '<div class="mr">📍 Location: <span>'+esc(l.location)+'</span></div>' +
        '<div class="mr">📞 Phone: <span>'+esc(l.phone)+'</span></div>' +
        '<div class="mr">⭐ Rating: <span>'+parseFloat(l.rating||0).toFixed(1)+'/5</span></div>' +
        '</div>' +
        '<div class="ms"><h4>Request Details</h4>' +
        '<select class="msel" id="rJob" onchange="checkJobWR('+JSON.stringify(wrJobs)+')">'+opts+'</select>' +
        '<div id="wrWarn" style="display:none;background:#fef3c7;border:1px solid #fde68a;border-radius:7px;padding:7px 10px;font-size:11px;font-weight:700;color:#92400e;margin-top:6px;">⚠ You already sent a request to this labour for this job. Sending again will create a duplicate.</div>' +
        '<textarea class="mi" id="rMsg" rows="3" placeholder="Describe the work, date, expected wage…" maxlength="300" style="margin-top:8px;"></textarea>' +
        '<div style="text-align:right;font-size:10px;color:#94a3b8;margin-top:2px;" id="rCC">0/300</div>' +
        '<button class="mbtn mbp" id="rSendBtn" onclick="doRequest()">📨 Send Request</button>' +
        '</div>';

    document.getElementById('rMsg')?.addEventListener('input',function(){document.getElementById('rCC').textContent=this.value.length+'/300';});
    document.getElementById('modal').style.display='block';
}

function checkJobWR(wrJobs) {
    const sel = document.getElementById('rJob');
    const warn = document.getElementById('wrWarn');
    const btn  = document.getElementById('rSendBtn');
    if (!sel || !warn) return;
    const jid = parseInt(sel.value) || 0;
    const alreadySent = jid > 0 && wrJobs.includes(jid);
    warn.style.display = alreadySent ? 'block' : 'none';
    /* Still allow sending — just warn. Change button colour to orange as extra signal */
    if (btn) {
        btn.style.background = alreadySent ? '#f97316' : '#8b5cf6';
        btn.textContent = alreadySent ? '⚠ Send Anyway' : '📨 Send Request';
    }
}
function doRequest() {
    const jid=parseInt(document.getElementById('rJob')?.value||0)||null;
    const msg=(document.getElementById('rMsg')?.value||'').trim();
    if(!msg){toast('Please write a message.',false);return;}
    api({ajax_action:'send_request',labour_id:_L.id,job_id:jid,message:msg}).then(d=>{
        toast(d.message,d.success);
        if(d.success){
            cModal();
            /* Update the card banner — add the sent job to wr_jobs and refresh banner text */
            const sentJid = parseInt(document.getElementById('rJob')?.value||0)||0;
            if (!_L.wr_jobs) _L.wr_jobs = [];
            if (sentJid && !_L.wr_jobs.includes(sentJid)) _L.wr_jobs.push(sentJid);
            const card = document.getElementById('lcard-'+_L.id);
            if (card) {
                /* Update data-wr-jobs attribute so future modal opens are accurate */
                card.dataset.wrJobs = JSON.stringify(_L.wr_jobs);
                /* Find or create the status banner (the first div inside .lc after .lct) */
                let banner = card.querySelector('.wr-status-banner');
                if (!banner) {
                    banner = document.createElement('div');
                    banner.className = 'wr-status-banner';
                    const lct = card.querySelector('.lct');
                    if (lct && lct.nextSibling) card.insertBefore(banner, lct.nextSibling);
                    else card.insertBefore(banner, card.querySelector('.li'));
                }
                const cnt = _L.wr_jobs.filter(j=>j>0).length;
                banner.style.cssText = 'background:#fef3c7;border:1px solid #fde68a;border-radius:8px;padding:5px 10px;font-size:11px;font-weight:700;color:#92400e;margin-bottom:6px;';
                banner.textContent = '⏳ Request sent for '+(cnt===1?'1 job':cnt+' jobs')+' — can still request for other jobs';
                /* Update the request button data so it carries the new wr_jobs list */
                const reqBtn = card.querySelector('.br');
                if (reqBtn && reqBtn.onclick) {
                    /* Rebuild onclick with updated wr_jobs */
                    const newData = Object.assign({}, _L);
                    reqBtn.onclick = function(){ mRequest(newData); };
                }
            }
        }
    }).catch(()=>toast('Network error',false));
}

function mRate(l) {
    _L=l; _R=0;
    document.getElementById('mBody').innerHTML='<h3>⭐ Rate Labourer</h3><p style="font-size:12px;color:#475569;margin-bottom:10px;">Rating <strong>'+esc(l.name)+'</strong> <span style="background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:2px 7px;border-radius:8px;font-size:10px;font-weight:700;margin-left:4px;">'+esc(l.user_id)+'</span><br>Current: '+parseFloat(l.rating||0).toFixed(1)+'/5 ('+l.ratings_count+' ratings)</p><div class="ms"><h4>Your Rating</h4><div style="display:flex;gap:4px;margin:10px 0;" id="sRow">'+'★★★★★'.split('').map((_,i)=>'<button class="star" data-v="'+(i+1)+'" onclick="sRate('+(i+1)+')">★</button>').join('')+'</div><p id="sLbl" style="font-size:11px;color:#64748b;min-height:14px;"></p><button class="mbtn mbw" id="rBtn" onclick="doRate()" disabled>⭐ Submit Rating</button></div>';
    document.getElementById('modal').style.display='block';
}
function sRate(v){_R=v;document.querySelectorAll('#sRow .star').forEach(b=>b.classList.toggle('lit',parseInt(b.dataset.v)<=v));document.getElementById('sLbl').textContent=RL[v]||'';document.getElementById('rBtn').disabled=false;}
function doRate(){
    if(!_R){toast('Select a rating.',false);return;}
    api({ajax_action:'rate_labour',labour_id:_L.id,rating:_R}).then(d=>{toast(d.message,d.success);if(d.success)cModal();}).catch(()=>toast('Network error',false));
}

/* Rate workers after job completion — from History section */
let _rateTargets=[], _rateIdx=0, _jobTitle='';
function mRateJob(targets, jobTitle) {
    _rateTargets = targets;
    _rateIdx = 0;
    _jobTitle = jobTitle;
    showRateStep();
}
function showRateStep() {
    const jobTitle = _jobTitle;
    if (_rateIdx >= _rateTargets.length) {
        toast('⭐ All ratings submitted!');
        cModal();
        return;
    }
    const l = _rateTargets[_rateIdx];
    _L = l; _R = 0;
    const total = _rateTargets.length;
    const step  = _rateIdx + 1;
    document.getElementById('mBody').innerHTML =
        '<h3>⭐ Rate Workers ('+ step +' of '+ total +')</h3>' +
        '<p style="font-size:12px;color:#475569;margin-bottom:4px;">Job: <strong>'+esc(jobTitle)+'</strong></p>' +
        '<p style="font-size:12px;color:#475569;margin-bottom:10px;">Rating <strong>'+esc(l.name)+'</strong> ' +
        '<span style="background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:2px 7px;border-radius:8px;font-size:10px;font-weight:700;margin-left:4px;">'+esc(l.user_id)+'</span><br>' +
        'Current: '+parseFloat(l.rating||0).toFixed(1)+'/5 ('+parseInt(l.ratings_count||0)+' ratings)</p>' +
        '<div class="ms"><h4>Your Rating</h4>' +
        '<div style="display:flex;gap:4px;margin:10px 0;" id="sRow">' +
        '★★★★★'.split('').map((_,i)=>'<button class="star" data-v="'+(i+1)+'" onclick="sRate('+(i+1)+')">★</button>').join('') +
        '</div><p id="sLbl" style="font-size:11px;color:#64748b;min-height:14px;"></p>' +
        '<div style="display:flex;gap:8px;margin-top:8px;">' +
        '<button class="mbtn mbw" id="rBtn" onclick="doRateStep()" disabled style="flex:2;">⭐ Submit & Next</button>' +
        (_rateIdx + 1 < total ?
            '<button class="mbtn" style="flex:1;background:#f1f5f9;color:#475569;" onclick="skipRateStep()">Skip</button>' :
            '<button class="mbtn" style="flex:1;background:#f1f5f9;color:#475569;" onclick="cModal()">Cancel</button>'
        ) +
        '</div></div>';
    document.getElementById('modal').style.display='block';
}
function doRateStep() {
    if (!_R) { toast('Select a rating.', false); return; }
    api({ajax_action:'rate_labour', labour_id:_L.id, rating:_R}).then(d=>{
        toast(d.message, d.success);
        if (d.success) { _rateIdx++; showRateStep(); }
    }).catch(()=>toast('Network error',false));
}
function skipRateStep() { _rateIdx++; showRateStep(); }

function openMarkDone(jid, title) {
    document.getElementById('mBody').innerHTML='<h3>✅ Mark Job as Done</h3><p style="font-size:12px;color:#475569;margin-bottom:12px;">Mark <strong>"'+esc(title)+'"</strong> as completed. It will move to <strong>History</strong> with a timestamp.</p><div class="ms"><h4>Completion Note (optional)</h4><textarea class="mi" id="dNote" rows="3" placeholder="e.g. All work done, paid ₹4800 total." maxlength="300"></textarea><div style="text-align:right;font-size:10px;color:#94a3b8;margin-top:2px;" id="dCC">0/300</div></div><div style="display:flex;gap:7px;margin-top:12px;"><button class="mbtn mbs" style="flex:2" onclick="doMarkDone('+jid+')">✅ Confirm Done</button><button class="mbtn" style="flex:1;background:#f1f5f9;color:#475569;" onclick="cModal()">Cancel</button></div>';
    document.getElementById('dNote')?.addEventListener('input',function(){document.getElementById('dCC').textContent=this.value.length+'/300';});
    document.getElementById('modal').style.display='block';
}
function doMarkDone(jid) {
    const note=(document.getElementById('dNote')?.value||'').trim();
    api({ajax_action:'mark_done',job_id:jid,note:note}).then(d=>{toast(d.message,d.success);if(d.success){cModal();setTimeout(()=>go('history'),600);}}).catch(()=>toast('Network error',false));
}

function cModal(){document.getElementById('modal').style.display='none';_L=null;_R=0;}
document.getElementById('modal').addEventListener('click',e=>{if(e.target===document.getElementById('modal'))cModal();});
function esc(s){const d=document.createElement('div');d.textContent=s??'';return d.innerHTML;}
</script>
</body>
</html>