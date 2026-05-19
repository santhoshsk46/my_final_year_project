<?php
/* ================================================================
   LabourConnect · dashboard_labour.php  (FINAL COMPLETE)

   SECTIONS:
   1. Overview      – live stats
   2. Find Jobs     – browse & apply to open jobs
   3. My Applications – all applications + cancel pending
   4. Work Requests  – incoming requests from employers
                       Accept → job moves to My Jobs
                       Reject → job moves to Job History
   5. My Jobs        – active jobs:
                       • Application accepted (by employer)
                       • Work request accepted (by labour)
                       Both sources, only active (not completed/deleted)
   6. Job History    – completed/cancelled jobs:
                       • Employer marked job as done
                       • Job deleted/expired
                       • Labour rejected a work request
   7. Availability   – calendar
   8. Earnings       – financial summary
   9. Profile        – edit info

   DATA SOURCES:
   My Jobs    → applications WHERE status=accepted + jobs WHERE not completed
   My Jobs    → work_requests WHERE status=accepted + jobs WHERE not completed
   Job History → applications WHERE status=accepted + jobs WHERE completed_at IS NOT NULL
   Job History → work_requests WHERE status=rejected
   Job History → work_requests WHERE status=accepted + jobs WHERE completed_at IS NOT NULL
   ================================================================ */
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE)
    session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict']);

require_once __DIR__ . '/db.php';

/* Auth */
if (empty($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'labour') {
    header('Location: home.html'); exit;
}

$db       = getDB();
$labourId = (int)$_SESSION['user_id'];

/* ================================================================
   AJAX — JSON responses, exit before HTML
   ================================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    $act = trim($_POST['ajax_action']);

    /* Accept or Reject a work request */
    if ($act === 'respond_request') {
        $wrId   = (int)($_POST['wr_id'] ?? 0);
        $status = trim($_POST['status'] ?? '');
        if ($wrId <= 0)                                        jsonError('Invalid request ID.');
        if (!in_array($status, ['accepted','rejected'], true)) jsonError('Invalid status.');
        $chk = $db->prepare('SELECT id, status FROM work_requests WHERE id=? AND labour_id=? LIMIT 1');
        if (!$chk) jsonError('DB error: ' . $db->error, 500);
        $chk->bind_param('ii', $wrId, $labourId); $chk->execute();
        $row = $chk->get_result()->fetch_assoc(); $chk->close();
        if (!$row)                        jsonError('Work request not found.');
        if ($row['status'] !== 'pending') jsonError('Already ' . $row['status'] . '.');
        $upd = $db->prepare('UPDATE work_requests SET status=?, updated_at=NOW() WHERE id=? AND labour_id=?');
        if (!$upd) jsonError('DB error: ' . $db->error, 500);
        $upd->bind_param('sii', $status, $wrId, $labourId);
        if (!$upd->execute()) jsonError('Could not save.', 500);
        $upd->close();
        $msg = ($status === 'accepted') ? '✅ Work request accepted! Job added to My Jobs.' : '❌ Work request rejected. Moved to Job History.';
        jsonSuccess(['message' => $msg, 'new_status' => $status]);
    }

    /* Cancel a pending application */
    if ($act === 'cancel_application') {
        $appId = (int)($_POST['app_id'] ?? 0);
        if ($appId <= 0) jsonError('Invalid application ID.');
        $del = $db->prepare('DELETE FROM applications WHERE id=? AND labour_id=? AND status="pending"');
        $del->bind_param('ii', $appId, $labourId); $del->execute();
        if ($del->affected_rows === 0) { $del->close(); jsonError('Not found or already processed.'); }
        $del->close();
        jsonSuccess(['message' => '✅ Application cancelled.']);
    }

    /* Save availability */
    if ($act === 'save_availability') {
        $json    = trim($_POST['availability_json'] ?? '{}');
        $overall = trim($_POST['overall_status'] ?? 'available');
        if (json_decode($json) === null)                                    jsonError('Invalid JSON.');
        if (mb_strlen($json, 'UTF-8') > 20000)                             jsonError('Data too large.');
        if (!in_array($overall, ['available','unavailable','busy'], true))  $overall = 'available';
        $upd = $db->prepare('UPDATE users SET availability_data=?, availability=? WHERE id=?');
        $upd->bind_param('ssi', $json, $overall, $labourId);
        if (!$upd->execute()) jsonError('Could not save.', 500); $upd->close();
        jsonSuccess(['message' => 'Saved!']);
    }

    /* Update profile */
    if ($act === 'update_profile') {
        $name = trim($_POST['name'] ?? ''); $phone = trim($_POST['phone'] ?? ''); $loc = trim($_POST['location'] ?? '');
        if (mb_strlen($name) < 2)              jsonError('Name must be at least 2 characters.');
        if (!preg_match('/^\d{10}$/', $phone)) jsonError('Enter a valid 10-digit phone number.');
        if (mb_strlen($loc) < 2)               jsonError('Location is required.');
        $c = $db->prepare('SELECT id FROM users WHERE phone=? AND role="labour" AND id!=? LIMIT 1');
        $c->bind_param('si', $phone, $labourId); $c->execute(); $c->store_result();
        if ($c->num_rows > 0) { $c->close(); jsonError('Phone already used.'); } $c->close();
        $upd = $db->prepare('UPDATE users SET name=?,phone=?,location=? WHERE id=?');
        $upd->bind_param('sssi', $name, $phone, $loc, $labourId);
        if (!$upd->execute()) jsonError('Update failed.', 500); $upd->close();
        $_SESSION['user_name'] = $name;
        jsonSuccess(['message' => '✅ Profile updated!']);
    }

    /* Update skill */
    if ($act === 'update_skill') {
        $allowed = ['electrician','plumbing','carpentry','painting','cleaning','loading_moving','welding','ac_repair','gardening','masonry','other'];
        $skill = trim($_POST['skill'] ?? '');
        if (!in_array($skill, $allowed, true)) jsonError('Invalid skill.');
        $upd = $db->prepare('UPDATE users SET skills=? WHERE id=?');
        $upd->bind_param('si', $skill, $labourId);
        if (!$upd->execute()) jsonError('Update failed.', 500); $upd->close();
        jsonSuccess(['message' => '✅ Skill updated!']);
    }

    /* Change password */
    if ($act === 'change_password') {
        $old = trim($_POST['old_password'] ?? ''); $new = trim($_POST['new_password'] ?? '');
        if (strlen($new) < 6) jsonError('New password must be at least 6 characters.');
        $r = $db->prepare('SELECT password FROM users WHERE id=? LIMIT 1');
        $r->bind_param('i', $labourId); $r->execute();
        $cur = $r->get_result()->fetch_assoc(); $r->close();
        if (!$cur || $cur['password'] !== $old) jsonError('Current password is incorrect.');
        $upd = $db->prepare('UPDATE users SET password=? WHERE id=?');
        $upd->bind_param('si', $new, $labourId);
        if (!$upd->execute()) jsonError('Update failed.', 500); $upd->close();
        jsonSuccess(['message' => '✅ Password changed!']);
    }

    jsonError('Unknown action.', 400);
}

/* ================================================================
   FORM POST — Apply for a job
   ================================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply'])) {
    header('Content-Type: text/html; charset=utf-8', true);
    $jobId = (int)($_POST['job_id'] ?? 0);
    if ($jobId <= 0) { $_SESSION['flash'] = ['type'=>'error','message'=>'Invalid job.']; header('Location: dashboard_labour.php?tab=jobs'); exit; }
    $chk = $db->prepare('SELECT id FROM jobs WHERE id=? AND status="open" AND deleted_at IS NULL LIMIT 1');
    $chk->bind_param('i', $jobId); $chk->execute(); $chk->store_result();
    if ($chk->num_rows === 0) { $chk->close(); $_SESSION['flash'] = ['type'=>'error','message'=>'Job is no longer available.']; header('Location: dashboard_labour.php?tab=jobs'); exit; }
    $chk->close();
    $ins = $db->prepare('INSERT IGNORE INTO applications (job_id,labour_id) VALUES (?,?)');
    $ins->bind_param('ii', $jobId, $labourId); $ins->execute();
    $_SESSION['flash'] = $ins->affected_rows > 0
        ? ['type'=>'success','message'=>'✅ Application submitted!']
        : ['type'=>'error',  'message'=>'⚠️ You already applied for this job.'];
    $ins->close();
    header('Location: dashboard_labour.php?tab=applications'); exit;
}

/* ================================================================
   PAGE RENDER
   ================================================================ */
header('Content-Type: text/html; charset=utf-8', true);

$flash   = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
$allowed = ['overview','findjobs','applications','requests','myjobs','jobhistory','availability','earnings','profile'];
$openTab = in_array($_GET['tab'] ?? '', $allowed, true) ? $_GET['tab'] : 'overview';
$labName = htmlspecialchars($_SESSION['user_name'] ?? '');
$labUid  = htmlspecialchars($_SESSION['user_uid']  ?? '');

/* Profile */
$pr = $db->prepare('SELECT name, phone, location, COALESCE(skills,"") AS skills, COALESCE(rating,0) AS rating, COALESCE(ratings_count,0) AS ratings_count, COALESCE(availability,"available") AS availability, status, created_at FROM users WHERE id=? LIMIT 1');
$pr->bind_param('i', $labourId); $pr->execute();
$profile = $pr->get_result()->fetch_assoc() ?? []; $pr->close();

/* Open jobs for Find Jobs */
$js = $db->prepare(
    'SELECT j.id, j.title, j.location, j.wage, j.duration, j.description,
            j.skills AS job_skills, j.created_at,
            COALESCE(j.expiry_date,NULL) AS expiry_date,
            COALESCE(j.max_workers,1)   AS max_workers,
            (SELECT COUNT(*) FROM applications a2 WHERE a2.job_id=j.id AND a2.status="accepted") AS accepted_count,
            u.name AS employer_name, u.user_id AS employer_uid,
            COALESCE(u.company,"") AS employer_company, u.location AS employer_location
     FROM jobs j JOIN users u ON u.id=j.employer_id
     WHERE j.status="open" AND j.deleted_at IS NULL
     ORDER BY j.created_at DESC'
);
$js->execute(); $openJobs = $js->get_result()->fetch_all(MYSQLI_ASSOC); $js->close();

/* Already-applied job IDs */
$ai = $db->prepare('SELECT job_id FROM applications WHERE labour_id=?');
$ai->bind_param('i', $labourId); $ai->execute();
$appIds = array_map('intval', array_column($ai->get_result()->fetch_all(MYSQLI_ASSOC), 'job_id'));
$ai->close();

/* My Applications */
$as = $db->prepare(
    'SELECT a.id, a.status, a.applied_at, j.id AS job_id, j.title AS job_title, j.location AS job_location, j.wage AS job_wage, j.duration AS job_duration, j.skills AS job_skills, COALESCE(j.description,"") AS job_description, COALESCE(j.expiry_date,NULL) AS job_expiry, COALESCE(j.max_workers,1) AS job_max_workers,
            (SELECT COUNT(*) FROM applications a2 WHERE a2.job_id=j.id AND a2.status="accepted") AS job_accepted,
            u.name AS employer_name, u.user_id AS employer_uid, u.phone AS employer_phone, COALESCE(u.company,"") AS employer_company
     FROM applications a JOIN jobs j ON j.id=a.job_id JOIN users u ON u.id=j.employer_id
     WHERE a.labour_id=? ORDER BY a.applied_at DESC'
);
$as->bind_param('i', $labourId); $as->execute();
$myApps = $as->get_result()->fetch_all(MYSQLI_ASSOC); $as->close();

/* Work Requests */
$workRequests = [];
$wrQ = $db->prepare(
    'SELECT wr.id, wr.status, wr.message, wr.created_at,
            u.user_id AS employer_uid, u.name AS employer_name, u.phone AS employer_phone,
            COALESCE(u.company,"") AS employer_company, u.location AS employer_location,
            COALESCE(j.id,0)          AS job_id,
            COALESCE(j.title,"")      AS job_title,
            COALESCE(j.location,"")   AS job_location,
            COALESCE(j.wage,0)        AS job_wage,
            COALESCE(j.skills,"")     AS job_skills,
            COALESCE(j.duration,"")   AS job_duration,
            COALESCE(j.description,"") AS job_description,
            COALESCE(j.completed_at,NULL) AS job_completed_at,
            COALESCE(j.completion_note,"") AS job_completion_note,
            COALESCE(j.deleted_at,NULL) AS job_deleted_at
     FROM work_requests wr
     JOIN  users u ON u.id = wr.employer_id
     LEFT JOIN jobs j ON j.id = wr.job_id
     WHERE wr.labour_id = ?
     ORDER BY CASE wr.status WHEN "pending" THEN 0 ELSE 1 END, wr.created_at DESC'
);
if ($wrQ) {
    $wrQ->bind_param('i', $labourId); $wrQ->execute();
    $workRequests = $wrQ->get_result()->fetch_all(MYSQLI_ASSOC);
    $wrQ->close();
}

/* ================================================================
   MY JOBS — two sources combined:
   SOURCE 1: Applications where employer accepted + job still active
   SOURCE 2: Work requests where labour accepted + job still active
   ================================================================ */
$myJobs = [];

/* Source 1: accepted applications on active jobs */
$mj1 = $db->prepare(
    'SELECT "application" AS source, a.id AS source_id, a.applied_at AS start_date,
            j.id AS job_id, j.title, j.location, j.wage, j.skills, j.duration,
            COALESCE(j.description,"") AS description,
            j.created_at AS job_posted,
            u.name AS employer_name, u.user_id AS employer_uid,
            u.phone AS employer_phone, COALESCE(u.company,"") AS employer_company
     FROM applications a
     JOIN jobs  j ON j.id  = a.job_id
     JOIN users u ON u.id  = j.employer_id
     WHERE a.labour_id = ? AND a.status = "accepted"
       AND j.deleted_at IS NULL AND j.completed_at IS NULL
     ORDER BY a.applied_at DESC'
);
$mj1->bind_param('i', $labourId); $mj1->execute();
$myJobs = $mj1->get_result()->fetch_all(MYSQLI_ASSOC); $mj1->close();

/* Source 2: accepted work requests on active jobs */
$mj2 = $db->prepare(
    'SELECT "workrequest" AS source, wr.id AS source_id, wr.updated_at AS start_date,
            j.id AS job_id, j.title, j.location, j.wage, j.skills, j.duration,
            COALESCE(j.description,"") AS description,
            j.created_at AS job_posted,
            u.name AS employer_name, u.user_id AS employer_uid,
            u.phone AS employer_phone, COALESCE(u.company,"") AS employer_company
     FROM work_requests wr
     JOIN  users u ON u.id  = wr.employer_id
     LEFT JOIN jobs  j ON j.id = wr.job_id
     WHERE wr.labour_id = ? AND wr.status = "accepted"
       AND wr.job_id IS NOT NULL
       AND j.deleted_at IS NULL AND j.completed_at IS NULL
     ORDER BY wr.updated_at DESC'
);
$mj2->bind_param('i', $labourId); $mj2->execute();
$myJobsWR = $mj2->get_result()->fetch_all(MYSQLI_ASSOC); $mj2->close();
$myJobs = array_merge($myJobs, $myJobsWR);

/* ================================================================
   JOB HISTORY — three sources:
   SOURCE 1: accepted applications on completed/deleted jobs
   SOURCE 2: accepted work requests on completed/deleted jobs
   SOURCE 3: rejected work requests (labour rejected them)
   ================================================================ */
$jobHistory = [];

/* Source 1: accepted applications on completed/deleted jobs */
$jh1 = $db->prepare(
    'SELECT "application" AS source, "completed" AS reason,
            a.id AS source_id, a.applied_at AS start_date,
            j.id AS job_id, j.title, j.location, j.wage, j.skills, j.duration,
            COALESCE(j.description,"") AS description,
            COALESCE(j.completed_at,NULL) AS completed_at,
            COALESCE(j.completion_note,"") AS completion_note,
            COALESCE(j.deleted_at,NULL) AS deleted_at,
            u.name AS employer_name, u.user_id AS employer_uid,
            u.phone AS employer_phone, COALESCE(u.company,"") AS employer_company
     FROM applications a
     JOIN jobs  j ON j.id  = a.job_id
     JOIN users u ON u.id  = j.employer_id
     WHERE a.labour_id = ? AND a.status = "accepted"
       AND (j.completed_at IS NOT NULL OR j.deleted_at IS NOT NULL)
     ORDER BY COALESCE(j.completed_at, j.deleted_at) DESC'
);
$jh1->bind_param('i', $labourId); $jh1->execute();
$jobHistory = $jh1->get_result()->fetch_all(MYSQLI_ASSOC); $jh1->close();

/* Source 2: accepted work requests on completed/deleted jobs */
$jh2 = $db->prepare(
    'SELECT "workrequest" AS source, "completed" AS reason,
            wr.id AS source_id, wr.updated_at AS start_date,
            j.id AS job_id, j.title, j.location, j.wage, j.skills, j.duration,
            COALESCE(j.description,"") AS description,
            COALESCE(j.completed_at,NULL) AS completed_at,
            COALESCE(j.completion_note,"") AS completion_note,
            COALESCE(j.deleted_at,NULL) AS deleted_at,
            u.name AS employer_name, u.user_id AS employer_uid,
            u.phone AS employer_phone, COALESCE(u.company,"") AS employer_company
     FROM work_requests wr
     JOIN  users u ON u.id  = wr.employer_id
     LEFT JOIN jobs  j ON j.id = wr.job_id
     WHERE wr.labour_id = ? AND wr.status = "accepted"
       AND wr.job_id IS NOT NULL
       AND (j.completed_at IS NOT NULL OR j.deleted_at IS NOT NULL)
     ORDER BY COALESCE(j.completed_at, j.deleted_at) DESC'
);
$jh2->bind_param('i', $labourId); $jh2->execute();
$jobHistoryWR = $jh2->get_result()->fetch_all(MYSQLI_ASSOC); $jh2->close();

/* Source 3: rejected work requests (labour said no) */
$jh3 = $db->prepare(
    'SELECT "workrequest" AS source, "rejected" AS reason,
            wr.id AS source_id, wr.updated_at AS start_date,
            COALESCE(j.id,0) AS job_id,
            COALESCE(j.title,"Direct Request")  AS title,
            COALESCE(j.location,u.location)     AS location,
            COALESCE(j.wage,0)                  AS wage,
            COALESCE(j.skills,"")               AS skills,
            COALESCE(j.duration,"")             AS duration,
            COALESCE(j.description,"")          AS description,
            NULL AS completed_at, "" AS completion_note, NULL AS deleted_at,
            u.name AS employer_name, u.user_id AS employer_uid,
            u.phone AS employer_phone, COALESCE(u.company,"") AS employer_company
     FROM work_requests wr
     JOIN  users u ON u.id  = wr.employer_id
     LEFT JOIN jobs  j ON j.id = wr.job_id
     WHERE wr.labour_id = ? AND wr.status = "rejected"
     ORDER BY wr.updated_at DESC'
);
$jh3->bind_param('i', $labourId); $jh3->execute();
$jobHistoryRej = $jh3->get_result()->fetch_all(MYSQLI_ASSOC); $jh3->close();

$jobHistory = array_merge($jobHistory, $jobHistoryWR, $jobHistoryRej);

/* Stats */
$totalEarnings = 0;
foreach ($myJobs as $j) $totalEarnings += (float)$j['wage'];
foreach ($jobHistory as $j) if (($j['reason']??'') === 'completed') $totalEarnings += (float)$j['wage'];
$pendingApps = count(array_filter($myApps, fn($a) => $a['status'] === 'pending'));
$pendingWR   = count(array_filter($workRequests, fn($r) => $r['status'] === 'pending'));

/* Helpers */
function lBadge(string $s, string $label = ''): string {
    $m = ['pending'=>['#fef3c7','#92400e'],'accepted'=>['#dcfce7','#166534'],'rejected'=>['#fee2e2','#991b1b'],'cancelled'=>['#f1f5f9','#475569'],'completed'=>['#dbeafe','#1e40af'],'active'=>['#dcfce7','#166534']];
    [$bg,$fg] = $m[$s] ?? ['#f1f5f9','#475569'];
    $txt = $label ?: ucfirst($s);
    return "<span style='background:{$bg};color:{$fg};padding:3px 10px;border-radius:20px;font-size:11px;font-weight:700;display:inline-block;'>{$txt}</span>";
}
$SKILLS = ['electrician'=>'Electrician','plumbing'=>'Plumbing','carpentry'=>'Carpentry','painting'=>'Painting','cleaning'=>'Cleaning','loading_moving'=>'Loading / Moving','welding'=>'Welding','ac_repair'=>'AC Repair','gardening'=>'Gardening','masonry'=>'Masonry','other'=>'Other'];
$csrf = empty($_SESSION['csrf_token']) ? ($_SESSION['csrf_token'] = bin2hex(random_bytes(32))) : $_SESSION['csrf_token'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Labour Dashboard – LabourConnect</title>
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
body{font-family:'Segoe UI',system-ui,sans-serif;background:#f1f5f9;display:flex;flex-direction:column;min-height:100vh;}
.topbar{display:flex;justify-content:space-between;align-items:center;background:linear-gradient(135deg,#0f172a,#1e293b);padding:0 20px;height:60px;position:sticky;top:0;z-index:100;box-shadow:0 3px 12px rgba(0,0,0,.3);}
.t-logo{font-size:18px;font-weight:800;color:#fff;}.t-logo span{color:#38bdf8;}
.t-right{display:flex;align-items:center;gap:10px;}
.t-name{font-size:13px;color:#cbd5e1;}
.uid-chip{background:linear-gradient(135deg,#2563eb,#1d4ed8);color:#fff;padding:4px 12px;border-radius:20px;font-size:12px;font-weight:700;}
.logout-a{background:#ef4444;color:#fff;border:none;padding:6px 14px;border-radius:7px;cursor:pointer;font-size:12px;font-weight:600;text-decoration:none;}
.page{display:flex;flex:1;}
.sb{width:220px;min-width:220px;background:linear-gradient(180deg,#0f172a,#1e293b);padding:14px 8px;display:flex;flex-direction:column;gap:3px;min-height:calc(100vh - 60px);}
.sb-id{text-align:center;background:rgba(255,255,255,.07);border-radius:10px;padding:12px;margin-bottom:12px;border:1px solid rgba(255,255,255,.08);}
.sb-id .lbl{font-size:9px;color:#64748b;font-weight:700;text-transform:uppercase;letter-spacing:1px;}
.sb-id .val{font-size:15px;font-weight:800;color:#38bdf8;margin-top:3px;}
.sb-id .nm{font-size:11px;color:#94a3b8;margin-top:2px;}
.sb-id .sk{font-size:10px;color:#f59e0b;margin-top:1px;}
.nb{display:flex;align-items:center;gap:8px;width:100%;padding:9px 11px;background:transparent;border:none;border-radius:8px;color:#94a3b8;font-size:12px;font-weight:500;cursor:pointer;text-align:left;transition:.2s;}
.nb:hover,.nb.active{background:rgba(255,255,255,.1);color:#fff;}
.nb.active{color:#38bdf8;font-weight:700;}
.nbadge{margin-left:auto;padding:1px 6px;border-radius:8px;font-size:10px;font-weight:700;background:#ef4444;color:#fff;}
.nbadge.b{background:#2563eb;}
.sp{flex:1;}
.nb-out{display:flex;align-items:center;gap:8px;width:100%;padding:9px 11px;background:rgba(239,68,68,.13);border:none;border-radius:8px;color:#fca5a5;font-size:12px;font-weight:600;cursor:pointer;margin-top:6px;}
.nb-out:hover{background:rgba(239,68,68,.26);}
.main{flex:1;padding:20px;overflow-y:auto;}
.sec{display:none;}.sec.active{display:block;}
.sh{display:flex;justify-content:space-between;align-items:center;margin-bottom:18px;flex-wrap:wrap;gap:8px;}
.sh h1{font-size:19px;font-weight:700;color:#0f172a;}
.chip{background:#e2e8f0;color:#475569;padding:3px 10px;border-radius:18px;font-size:11px;font-weight:700;}
.flash{padding:10px 14px;border-radius:8px;margin-bottom:14px;font-size:13px;font-weight:500;}
.fs{background:#dcfce7;color:#166534;border-left:4px solid #22c55e;}.fe{background:#fee2e2;color:#991b1b;border-left:4px solid #ef4444;}
.sg{display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:12px;margin-bottom:20px;}
.sc{background:#fff;padding:15px 12px;border-radius:12px;box-shadow:0 4px 12px rgba(0,0,0,.07);border-left:4px solid #2563eb;}
.sc.g{border-color:#22c55e;}.sc.o{border-color:#f97316;}.sc.y{border-color:#f59e0b;}.sc.c{border-color:#38bdf8;}.sc.p{border-color:#8b5cf6;}
.sc label{font-size:10px;color:#64748b;font-weight:700;text-transform:uppercase;letter-spacing:.4px;display:block;margin-bottom:5px;}
.sc .v{font-size:24px;font-weight:800;color:#0f172a;}.sc .s{font-size:10px;color:#94a3b8;margin-top:2px;}
/* Job cards */
.jg{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:14px;}
.jc{background:#fff;border-radius:14px;padding:16px;box-shadow:0 4px 14px rgba(0,0,0,.07);border-top:3px solid #2563eb;transition:transform .2s;}
.jc:hover{transform:translateY(-2px);}
.jc.active-job{border-top-color:#22c55e;background:linear-gradient(180deg,#f0fdf4,#fff);}
.jc.hist-job{border-top-color:#94a3b8;background:linear-gradient(180deg,#f8fafc,#fff);}
.jc.hist-job.completed{border-top-color:#2563eb;}
.jc-head{display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:8px;gap:8px;}
.jc-title{font-size:14px;font-weight:700;color:#0f172a;line-height:1.3;}
.wage-b{background:linear-gradient(135deg,#22c55e,#16a34a);color:#fff;padding:3px 9px;border-radius:9px;font-size:11px;font-weight:700;white-space:nowrap;flex-shrink:0;}
.jc-row{font-size:12px;color:#475569;margin:3px 0;}
.sk-pill{background:#eff6ff;color:#1d4ed8;padding:2px 7px;border-radius:6px;font-size:10px;font-weight:600;}
.jc-desc{font-size:11px;color:#64748b;margin:6px 0;background:#f8fafc;padding:7px 9px;border-radius:7px;line-height:1.5;}
.jc-meta{font-size:10px;color:#94a3b8;padding-top:6px;border-top:1px solid #f1f5f9;margin-top:6px;}
.source-tag{display:inline-flex;align-items:center;gap:4px;padding:3px 8px;border-radius:8px;font-size:10px;font-weight:700;margin-bottom:8px;}
.src-app{background:#eff6ff;color:#1d4ed8;}.src-wr{background:#fdf4ff;color:#7c3aed;}
.completed-box{background:#dcfce7;border:1.5px solid #86efac;border-radius:10px;padding:10px;margin-top:10px;}
.rejected-box{background:#fee2e2;border:1.5px solid #fca5a5;border-radius:10px;padding:10px;margin-top:10px;}
/* Filter/tab */
.fbar{display:flex;gap:8px;flex-wrap:wrap;background:#fff;padding:12px 14px;border-radius:10px;box-shadow:0 3px 8px rgba(0,0,0,.05);margin-bottom:14px;}
.fbar input,.fbar select{flex:1;min-width:100px;padding:8px 11px;border:1px solid #e2e8f0;border-radius:8px;font-size:12px;background:#fff;}
.fbar input:focus,.fbar select:focus{outline:none;border-color:#2563eb;}
.cb{padding:8px 13px;background:#f1f5f9;color:#475569;border:none;border-radius:8px;font-size:11px;font-weight:600;cursor:pointer;}
.tab{padding:6px 14px;border:none;border-radius:20px;background:#f1f5f9;color:#64748b;font-size:11px;font-weight:600;cursor:pointer;transition:.15s;}
.tab.active{background:#2563eb;color:#fff;}
.tw{background:#fff;border-radius:12px;box-shadow:0 4px 12px rgba(0,0,0,.07);overflow:auto;}
.dt{width:100%;border-collapse:collapse;min-width:500px;}
.dt th{background:#f8fafc;padding:8px 10px;text-align:left;font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.3px;border-bottom:2px solid #e2e8f0;white-space:nowrap;}
.dt td{padding:8px 10px;border-bottom:1px solid #f1f5f9;font-size:11px;color:#374151;vertical-align:middle;}
.dt tbody tr:hover{background:#f8fafc;}
.ec{font-size:10px;font-weight:700;color:#f59e0b;}
.btn{padding:5px 10px;border-radius:6px;border:none;cursor:pointer;font-size:11px;font-weight:600;}
.btn:hover{opacity:.85;}.bs{background:#22c55e;color:#fff;}.bd{background:#ef4444;color:#fff;}
/* Work request cards */
.wrg{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:16px;}
.wrc{background:#fff;border-radius:14px;padding:18px;box-shadow:0 4px 14px rgba(0,0,0,.07);border-left:5px solid #8b5cf6;position:relative;}
.wrc.accepted{border-color:#22c55e;background:linear-gradient(180deg,#f0fdf4,#fff);}
.wrc.rejected{border-color:#ef4444;background:linear-gradient(180deg,#fff5f5,#fff);}
.wrc.cancelled{border-color:#94a3b8;}
.wr-badge{position:absolute;top:14px;right:14px;}
.wr-title{font-size:14px;font-weight:700;color:#0f172a;margin-bottom:10px;padding-right:85px;line-height:1.4;}
.wr-sec{border-radius:9px;padding:10px;margin-bottom:8px;}
.wr-lbl{font-size:9px;font-weight:700;letter-spacing:.6px;text-transform:uppercase;margin-bottom:5px;}
.wr-row{font-size:11px;color:#374151;margin:3px 0;display:flex;align-items:center;gap:5px;flex-wrap:wrap;}
.emp-uid{background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:1px 7px;border-radius:7px;font-size:10px;font-weight:700;}
.wr-msg{background:#fafafa;border:1px solid #e2e8f0;border-radius:9px;padding:10px;margin:8px 0;font-size:12px;color:#374151;line-height:1.5;font-style:italic;}
.wr-time{font-size:10px;color:#94a3b8;margin-top:5px;}
/* BIG accept/reject buttons */
.wr-action-box{margin-top:14px;}
.wr-btn-row{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:8px;}
.btn-acc{padding:13px;background:linear-gradient(135deg,#22c55e,#16a34a);color:#fff;border:none;border-radius:10px;font-size:14px;font-weight:700;cursor:pointer;width:100%;text-align:center;box-shadow:0 4px 12px rgba(34,197,94,.35);}
.btn-acc:hover{transform:translateY(-1px);box-shadow:0 6px 16px rgba(34,197,94,.45);}
.btn-acc:disabled{opacity:.5;cursor:not-allowed;transform:none;}
.btn-rej{padding:13px;background:#fff;color:#ef4444;border:2px solid #ef4444;border-radius:10px;font-size:14px;font-weight:700;cursor:pointer;width:100%;text-align:center;}
.btn-rej:hover{background:#ef4444;color:#fff;box-shadow:0 4px 12px rgba(239,68,68,.35);}
.btn-rej:disabled{opacity:.5;cursor:not-allowed;}
.wr-result{margin-top:12px;padding:12px;border-radius:10px;text-align:center;}
.wr-result .ico{font-size:24px;display:block;margin-bottom:4px;}
.wr-result .txt{font-size:12px;font-weight:700;}
/* Profile */
.pg{display:grid;grid-template-columns:220px 1fr;gap:16px;}
.pcard{background:#fff;border-radius:14px;padding:18px;box-shadow:0 4px 12px rgba(0,0,0,.07);text-align:center;display:flex;flex-direction:column;align-items:center;gap:7px;}
.av{width:76px;height:76px;border-radius:50%;background:linear-gradient(135deg,#0f172a,#2563eb);display:flex;align-items:center;justify-content:center;font-size:28px;color:#fff;font-weight:800;position:relative;overflow:hidden;flex-shrink:0;}
.av img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;border-radius:50%;}
.pe{position:absolute;bottom:1px;right:1px;background:#38bdf8;color:#fff;width:20px;height:20px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:10px;cursor:pointer;z-index:2;}
.p-uid{background:linear-gradient(135deg,#2563eb,#1d4ed8);color:#fff;padding:3px 11px;border-radius:18px;font-size:11px;font-weight:800;}
.p-name{font-size:16px;font-weight:700;color:#0f172a;}
.p-sk{font-size:11px;color:#f59e0b;font-weight:600;}
.p-loc,.p-since{font-size:10px;color:#94a3b8;}
.p-st{padding:2px 8px;border-radius:16px;font-size:10px;font-weight:700;background:#dcfce7;color:#166534;}
.p-info{border-top:1px solid #f1f5f9;padding-top:7px;width:100%;}
.p-info div{font-size:10px;color:#475569;margin-bottom:3px;}
.p-info span{color:#0f172a;font-weight:500;}
.pfc{background:#fff;border-radius:14px;padding:18px;box-shadow:0 4px 12px rgba(0,0,0,.07);}
.tabs{display:flex;gap:5px;margin-bottom:14px;border-bottom:2px solid #f1f5f9;padding-bottom:9px;flex-wrap:wrap;}
.tp{display:none;}.tp.active{display:block;}
.fg{margin-bottom:11px;}.fg label{display:block;margin-bottom:3px;font-size:11px;font-weight:600;color:#374151;}
.fg input,.fg select{width:100%;padding:8px 11px;border:1px solid #e2e8f0;border-radius:8px;font-size:12px;background:#fff;}
.fg input:focus,.fg select:focus{outline:none;border-color:#2563eb;box-shadow:0 0 0 3px rgba(37,99,235,.1);}
.fg-r{display:flex;gap:10px;}.fg-r .fg{flex:1;}
.sb2{width:100%;padding:9px;background:#2563eb;color:#fff;border:none;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;margin-top:3px;}
.sm{margin-top:5px;text-align:center;font-size:11px;min-height:13px;}
/* Calendar */
.cal-wrap{background:#fff;border-radius:14px;padding:18px;box-shadow:0 4px 12px rgba(0,0,0,.07);width:300px;}
.cal-header{display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;}
.cal-nav{background:#f1f5f9;border:none;padding:5px 11px;border-radius:6px;cursor:pointer;font-size:12px;}
.cal-grid{display:grid;grid-template-columns:repeat(7,1fr);gap:3px;}
.cal-dl{text-align:center;font-size:9px;font-weight:700;color:#64748b;padding:3px;}
.cal-day{text-align:center;padding:6px 2px;border-radius:6px;font-size:11px;cursor:pointer;transition:.15s;}
.cal-day:hover{background:#f1f5f9;}.cal-day.avail{background:#dcfce7;color:#166534;font-weight:700;}
.cal-day.unavail{background:#fee2e2;color:#991b1b;font-weight:700;}.cal-day.today{outline:2px solid #2563eb;}
.cal-leg{display:flex;gap:10px;margin-top:10px;flex-wrap:wrap;}
.cal-leg span{font-size:10px;color:#64748b;display:flex;align-items:center;gap:4px;}
.leg-dot{width:9px;height:9px;border-radius:50%;display:inline-block;}
.earn-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:12px;margin-bottom:18px;}
.earn-card{background:#fff;padding:14px 11px;border-radius:11px;box-shadow:0 4px 12px rgba(0,0,0,.07);border-left:4px solid #22c55e;text-align:center;}
.earn-card label{font-size:9px;color:#64748b;font-weight:700;text-transform:uppercase;display:block;margin-bottom:5px;}
.earn-card .v{font-size:20px;font-weight:800;color:#0f172a;}
.er{display:flex;justify-content:space-between;align-items:center;background:#fff;border-radius:9px;padding:12px 14px;margin-bottom:9px;box-shadow:0 3px 8px rgba(0,0,0,.06);}
.er-amt{font-size:16px;font-weight:800;color:#22c55e;}
.es{text-align:center;padding:36px 14px;color:#94a3b8;font-size:12px;}
.es .ic{font-size:34px;margin-bottom:9px;display:block;}
.slots-bar{height:4px;background:#e2e8f0;border-radius:2px;margin-top:5px;overflow:hidden;}
.slots-fill{height:100%;background:#22c55e;border-radius:2px;}.full .slots-fill{background:#ef4444;}
.btn-apply{width:100%;margin-top:10px;padding:9px;background:linear-gradient(135deg,#2563eb,#1d4ed8);color:#fff;border:none;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;}
.btn-apply:hover{opacity:.9;}
.btn-done{width:100%;margin-top:10px;padding:9px;background:#f1f5f9;color:#64748b;border:none;border-radius:8px;font-size:12px;cursor:not-allowed;}
#toast{position:fixed;bottom:20px;right:20px;background:#0f172a;color:#fff;padding:12px 18px;border-radius:10px;font-size:13px;z-index:9999;display:none;max-width:320px;box-shadow:0 8px 24px rgba(0,0,0,.2);}
@media(max-width:860px){.pg{grid-template-columns:1fr;}.fg-r{flex-direction:column;}}
@media(max-width:600px){.page{flex-direction:column;}.sb{width:100%;min-height:auto;}.main{padding:12px;}}
</style>
</head>
<body>
<div id="toast"></div>
<header class="topbar">
    <div class="t-logo">Labour<span>Connect</span></div>
    <div class="t-right">
        <span class="t-name">👷 <?= $labName ?></span>
        <span class="uid-chip"><?= $labUid ?></span>
        <a href="logout.php" class="logout-a">Logout</a>
    </div>
</header>
<div class="page">
<aside class="sb">
    <div class="sb-id">
        <div class="lbl">Labour ID</div>
        <div class="val"><?= $labUid ?></div>
        <div class="nm"><?= $labName ?></div>
        <?php if ($profile['skills']): ?><div class="sk">🛠 <?= htmlspecialchars($profile['skills']) ?></div><?php endif; ?>
    </div>
    <button class="nb" id="nb-overview"     onclick="go('overview')">📊 Overview</button>
    <button class="nb" id="nb-findjobs"     onclick="go('findjobs')">🔍 Find Jobs <span class="nbadge b"><?= count($openJobs) ?></span></button>
    <button class="nb" id="nb-applications" onclick="go('applications')">📋 My Applications<?php if($pendingApps):?><span class="nbadge"><?=$pendingApps?></span><?php endif;?></button>
    <button class="nb" id="nb-requests"     onclick="go('requests')">📨 Work Requests<?php if($pendingWR):?><span class="nbadge"><?=$pendingWR?></span><?php endif;?></button>
    <button class="nb" id="nb-myjobs"       onclick="go('myjobs')">💼 My Jobs <span class="nbadge b"><?= count($myJobs) ?></span></button>
    <button class="nb" id="nb-jobhistory"   onclick="go('jobhistory')">🗂 Job History <span class="nbadge b"><?= count($jobHistory) ?></span></button>
    <button class="nb" id="nb-availability" onclick="go('availability')">📅 Availability</button>
    <button class="nb" id="nb-earnings"     onclick="go('earnings')">💰 Earnings</button>
    <button class="nb" id="nb-profile"      onclick="go('profile')">👤 Profile</button>
    <div class="sp"></div>
    <button class="nb-out" onclick="location.href='logout.php'">🚪 Logout</button>
</aside>
<main class="main">
<?php if ($flash): ?>
<div class="flash <?= $flash['type']==='success'?'fs':'fe' ?>"><?= htmlspecialchars($flash['message']) ?></div>
<?php endif; ?>

<!-- OVERVIEW -->
<section id="sec-overview" class="sec">
    <div class="sh"><h1>Overview</h1><span class="chip"><?= date('d M Y, h:i A') ?></span></div>
    <div class="sg">
        <div class="sc c"><label>Labour ID</label><div class="v" style="font-size:14px;"><?= $labUid ?></div><div class="s"><?= htmlspecialchars($profile['skills']?:'Not set') ?></div></div>
        <div class="sc"><label>Open Jobs</label><div class="v"><?= count($openJobs) ?></div><div class="s">Available</div></div>
        <div class="sc o"><label>Applications</label><div class="v"><?= count($myApps) ?></div><div class="s"><?= $pendingApps ?> pending</div></div>
        <div class="sc y"><label>Work Requests</label><div class="v"><?= count($workRequests) ?></div><div class="s"><?= $pendingWR ?> pending</div></div>
        <div class="sc g"><label>My Jobs</label><div class="v"><?= count($myJobs) ?></div><div class="s">Active</div></div>
        <div class="sc p"><label>Job History</label><div class="v"><?= count($jobHistory) ?></div><div class="s">Completed</div></div>
    </div>
    <?php $recent = array_slice($openJobs, 0, 3); ?>
    <div class="sh" style="margin-top:4px;"><h1 style="font-size:15px;">Recent Open Jobs</h1>
        <button onclick="go('findjobs')" style="background:#2563eb;color:#fff;border:none;padding:5px 12px;border-radius:14px;cursor:pointer;font-size:11px;font-weight:600;">View All →</button>
    </div>
    <?php if (!$recent): ?>
    <div class="es"><span class="ic">💼</span><p>No open jobs right now.</p></div>
    <?php else: ?>
    <div class="jg">
    <?php foreach ($recent as $j): $done=in_array((int)$j['id'],$appIds,true); ?>
        <div class="jc">
            <div class="jc-head"><div class="jc-title"><?= htmlspecialchars($j['title']) ?></div><div class="wage-b">₹<?= number_format((float)$j['wage'],0) ?>/day</div></div>
            <div class="jc-row">📍 <?= htmlspecialchars($j['location']) ?></div>
            <?php if ($j['job_skills']): ?><div class="jc-row"><span class="sk-pill">🛠 <?= htmlspecialchars($j['job_skills']) ?></span></div><?php endif; ?>
            <div class="jc-meta">By <?= htmlspecialchars($j['employer_name']) ?> (<?= htmlspecialchars($j['employer_uid']) ?>) · <?= date('d M Y',strtotime($j['created_at'])) ?></div>
            <?php if ($done): ?><button class="btn-done" disabled>✓ Applied</button><?php else: ?>
            <form method="post"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>"><input type="hidden" name="job_id" value="<?= $j['id'] ?>"><button type="submit" name="apply" class="btn-apply">Apply Now →</button></form>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    </div>
    <?php endif; ?>
</section>

<!-- FIND JOBS -->
<section id="sec-findjobs" class="sec">
    <div class="sh"><h1>Find Jobs</h1><span class="chip" id="jCnt"><?= count($openJobs) ?> open</span></div>
    <div class="fbar">
        <input type="text" id="fLoc" placeholder="📍 Location…" oninput="fJobs()">
        <select id="fSk" onchange="fJobs()"><option value="">All Skills</option>
            <?php foreach ($SKILLS as $v=>$l): ?><option value="<?= $v ?>"><?= $l ?></option><?php endforeach; ?>
        </select>
        <input type="number" id="fWg" placeholder="Min ₹/day" oninput="fJobs()" style="max-width:110px;">
        <button class="cb" onclick="clearJF()">Clear</button>
    </div>
    <?php if (!$openJobs): ?>
    <div class="es"><span class="ic">💼</span><p>No open jobs right now.</p></div>
    <?php else: ?>
    <div class="jg" id="jobGrid">
    <?php foreach ($openJobs as $j):
        $done=$in_app=in_array((int)$j['id'],$appIds,true);
        $filled=(int)$j['accepted_count']; $max=max(1,(int)$j['max_workers']);
        $pct=min(100,round($filled/$max*100)); $full=$filled>=$max;
        $diff=$j['expiry_date']?ceil((strtotime($j['expiry_date'])-time())/86400):null;
    ?>
        <div class="jc" data-loc="<?= strtolower(htmlspecialchars($j['location'])) ?>" data-sk="<?= strtolower(htmlspecialchars($j['job_skills'])) ?>" data-wg="<?= (float)$j['wage'] ?>">
            <div class="jc-head"><div class="jc-title"><?= htmlspecialchars($j['title']) ?></div><div class="wage-b">₹<?= number_format((float)$j['wage'],0) ?>/day</div></div>
            <div class="jc-row">📍 <strong><?= htmlspecialchars($j['location']) ?></strong></div>
            <?php if ($j['job_skills']): ?><div class="jc-row"><span class="sk-pill">🛠 <?= htmlspecialchars($j['job_skills']) ?></span></div><?php endif; ?>
            <?php if ($j['duration']): ?><div class="jc-row">⏱ <?= htmlspecialchars($j['duration']) ?></div><?php endif; ?>
            <?php if ($j['description']): ?><div class="jc-desc"><?= htmlspecialchars(mb_substr($j['description'],0,120,'UTF-8')) ?>…</div><?php endif; ?>
            <div class="jc-meta">🏢 <strong><?= htmlspecialchars($j['employer_name']) ?></strong> <?php if ($j['employer_company']): ?>(<?= htmlspecialchars($j['employer_company']) ?>)<?php endif; ?> <span style="color:#f59e0b;font-weight:700;"><?= htmlspecialchars($j['employer_uid']) ?></span> · 📍 <?= htmlspecialchars($j['employer_location']) ?></div>
            <div style="display:flex;justify-content:space-between;margin-top:7px;">
                <span style="font-size:10px;color:<?= $full?'#ef4444':'#475569' ?>;font-weight:<?= $full?'700':'400' ?>;"><?= $full?'🔴 Full':"👷 {$filled}/{$max}" ?></span>
                <?php if ($diff!==null): ?><span style="font-size:10px;font-weight:600;color:<?= $diff<=3?'#f97316':'#64748b' ?>;">⏰ <?= $diff ?>d left</span><?php endif; ?>
            </div>
            <div class="slots-bar<?= $full?' full':'' ?>"><div class="slots-fill" style="width:<?= $pct ?>%;"></div></div>
            <?php if ($done): ?><button class="btn-done" disabled>✓ Already Applied</button>
            <?php elseif ($full): ?><button class="btn-done" disabled>🔴 Full</button>
            <?php else: ?>
            <form method="post"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>"><input type="hidden" name="job_id" value="<?= $j['id'] ?>"><button type="submit" name="apply" class="btn-apply">Apply Now →</button></form>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    </div>
    <p id="noJobs" style="display:none;text-align:center;padding:20px;color:#94a3b8;">No jobs match.</p>
    <?php endif; ?>
</section>

<!-- MY APPLICATIONS -->
<section id="sec-applications" class="sec">
    <div class="sh"><h1>My Applications</h1><span class="chip"><?= count($myApps) ?> total</span></div>
    <div style="display:flex;gap:6px;margin-bottom:12px;flex-wrap:wrap;">
        <button class="tab active" onclick="fA('all',this)">All (<?= count($myApps) ?>)</button>
        <button class="tab" onclick="fA('pending',this)">Pending (<?= $pendingApps ?>)</button>
        <button class="tab" onclick="fA('accepted',this)">Accepted (<?= count(array_filter($myApps,fn($a)=>$a['status']==='accepted')) ?>)</button>
        <button class="tab" onclick="fA('rejected',this)">Rejected (<?= count(array_filter($myApps,fn($a)=>$a['status']==='rejected')) ?>)</button>
    </div>
    <?php if (!$myApps): ?>
    <div class="es"><span class="ic">📋</span><p>No applications yet.</p><button onclick="go('findjobs')" style="margin-top:10px;background:#2563eb;color:#fff;border:none;padding:8px 16px;border-radius:8px;cursor:pointer;font-size:12px;font-weight:600;">Browse Jobs</button></div>
    <?php else: ?>
    <div class="tw"><table class="dt" id="appTbl">
        <thead><tr><th>#</th><th>Job Title</th><th>Skill/Duration</th><th>Employer</th><th>Location</th><th>Wage</th><th>Slots</th><th>Status</th><th>Applied</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach ($myApps as $i => $ap): ?>
        <tr data-st="<?= $ap['status'] ?>">
            <td style="color:#94a3b8;"><?= $i+1 ?></td>
            <td><strong><?= htmlspecialchars($ap['job_title']) ?></strong></td>
            <td><?= $ap['job_skills']?'<span class="sk-pill">🛠 '.htmlspecialchars($ap['job_skills']).'</span>':'—' ?><?php if($ap['job_duration']):?><br><small style="color:#64748b;">⏱ <?= htmlspecialchars($ap['job_duration']) ?></small><?php endif;?></td>
            <td><strong><?= htmlspecialchars($ap['employer_name']) ?></strong><br><span class="ec"><?= htmlspecialchars($ap['employer_uid']) ?></span><br><small>📞 <?= htmlspecialchars($ap['employer_phone']) ?></small></td>
            <td>📍 <?= htmlspecialchars($ap['job_location']) ?></td>
            <td><strong style="color:#22c55e;">₹<?= number_format((float)$ap['job_wage'],0) ?></strong></td>
            <td style="text-align:center;font-weight:700;color:<?= (int)$ap['job_accepted']>=(int)$ap['job_max_workers']?'#ef4444':'#2563eb' ?>;"><?= (int)$ap['job_accepted'] ?>/<?= (int)$ap['job_max_workers'] ?></td>
            <td><?= lBadge($ap['status']) ?></td>
            <td style="font-size:10px;"><?= date('d M Y',strtotime($ap['applied_at'])) ?></td>
            <td><?php if ($ap['status']==='pending'): ?><button class="btn bd" onclick="cancelApp(<?= $ap['id'] ?>,this)">✗ Cancel</button><?php else: ?>—<?php endif; ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<!-- WORK REQUESTS -->
<section id="sec-requests" class="sec">
    <div class="sh">
        <h1>Work Requests</h1>
        <span class="chip"><?= count($workRequests) ?> total<?php if($pendingWR):?> · <span style="color:#ef4444;font-weight:700;"><?= $pendingWR ?> pending</span><?php endif;?></span>
    </div>
    <?php if (!$workRequests): ?>
    <div class="es"><span class="ic">📨</span><p style="font-weight:600;color:#475569;">No work requests yet.</p><p style="font-size:12px;margin-top:6px;max-width:320px;margin-left:auto;margin-right:auto;">When an employer sends you a direct work request, it appears here. Accept to add it to My Jobs, or Reject to move it to Job History.</p></div>
    <?php else: ?>
    <div style="display:flex;gap:6px;margin-bottom:14px;flex-wrap:wrap;">
        <button class="tab active" onclick="fWR('all',this)">All (<?= count($workRequests) ?>)</button>
        <button class="tab" onclick="fWR('pending',this)">🔔 Pending<?php if($pendingWR):?> <span style="background:#ef4444;color:#fff;border-radius:10px;padding:1px 6px;font-size:10px;margin-left:3px;"><?= $pendingWR ?></span><?php endif;?></button>
        <button class="tab" onclick="fWR('accepted',this)">✅ Accepted</button>
        <button class="tab" onclick="fWR('rejected',this)">❌ Rejected</button>
    </div>
    <div class="wrg" id="wrGrid">
    <?php foreach ($workRequests as $wr): ?>
        <div class="wrc <?= htmlspecialchars($wr['status']) ?>" id="wrc-<?= (int)$wr['id'] ?>" data-st="<?= htmlspecialchars($wr['status']) ?>">
            <div class="wr-badge" id="wrBadge-<?= (int)$wr['id'] ?>"><?= lBadge($wr['status']) ?></div>
            <div class="wr-title"><?= !empty($wr['job_title']) ? '📋 '.htmlspecialchars($wr['job_title']) : '📨 Direct Work Request' ?></div>
            <!-- Employer -->
            <div class="wr-sec" style="background:#f8fafc;border:1px solid #e2e8f0;">
                <div class="wr-lbl" style="color:#64748b;">📤 From Employer</div>
                <div class="wr-row">🏢 <strong><?= htmlspecialchars($wr['employer_name']) ?></strong> <span class="emp-uid"><?= htmlspecialchars($wr['employer_uid']) ?></span></div>
                <?php if ($wr['employer_company']): ?><div class="wr-row">🏛 <?= htmlspecialchars($wr['employer_company']) ?></div><?php endif; ?>
                <div class="wr-row">📞 <?= htmlspecialchars($wr['employer_phone']) ?></div>
                <div class="wr-row">📍 <?= htmlspecialchars($wr['employer_location']) ?></div>
            </div>
            <!-- Job details -->
            <?php if (!empty($wr['job_title'])): ?>
            <div class="wr-sec" style="background:#eff6ff;border:1px solid #bfdbfe;">
                <div class="wr-lbl" style="color:#1d4ed8;">💼 Job Details</div>
                <div class="wr-row"><strong><?= htmlspecialchars($wr['job_title']) ?></strong></div>
                <?php if ($wr['job_location']): ?><div class="wr-row">📍 <?= htmlspecialchars($wr['job_location']) ?></div><?php endif; ?>
                <?php if ((float)$wr['job_wage']>0): ?><div class="wr-row">💰 <strong style="color:#22c55e;">₹<?= number_format((float)$wr['job_wage'],0) ?>/day</strong></div><?php endif; ?>
                <?php if ($wr['job_skills']): ?><div class="wr-row"><span class="sk-pill">🛠 <?= htmlspecialchars($wr['job_skills']) ?></span></div><?php endif; ?>
                <?php if ($wr['job_duration']): ?><div class="wr-row">⏱ <?= htmlspecialchars($wr['job_duration']) ?></div><?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if (!empty(trim($wr['message']))): ?><div class="wr-msg"><?= htmlspecialchars($wr['message']) ?></div><?php endif; ?>
            <div class="wr-time">📅 Received <?= date('d M Y, h:i A',strtotime($wr['created_at'])) ?></div>
            <!-- ACTION -->
            <div class="wr-action-box" id="wrAction-<?= (int)$wr['id'] ?>">
            <?php if ($wr['status'] === 'pending'): ?>
                <p style="font-size:11px;color:#64748b;text-align:center;margin-bottom:6px;">Respond to this work request:</p>
                <div class="wr-btn-row">
                    <button class="btn-acc" id="btnAcc-<?= (int)$wr['id'] ?>" onclick="respondWR(<?= (int)$wr['id'] ?>,'accepted')">✓ Accept</button>
                    <button class="btn-rej" id="btnRej-<?= (int)$wr['id'] ?>" onclick="respondWR(<?= (int)$wr['id'] ?>,'rejected')">✗ Reject</button>
                </div>
                <p style="font-size:10px;color:#94a3b8;text-align:center;margin-top:6px;">Accept → Added to My Jobs &nbsp;|&nbsp; Reject → Moved to Job History</p>
            <?php elseif ($wr['status']==='accepted'): ?>
                <div class="wr-result" style="background:#dcfce7;border:1.5px solid #86efac;"><span class="ico">✅</span><div class="txt" style="color:#166534;">You accepted · Job added to My Jobs</div></div>
            <?php else: ?>
                <div class="wr-result" style="background:#fee2e2;border:1.5px solid #fca5a5;"><span class="ico">❌</span><div class="txt" style="color:#991b1b;">You rejected · Moved to Job History</div></div>
            <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
    </div>
    <?php endif; ?>
</section>

<!-- MY JOBS -->
<section id="sec-myjobs" class="sec">
    <div class="sh"><h1>My Jobs</h1><span class="chip"><?= count($myJobs) ?> active</span></div>
    <?php if (!$myJobs): ?>
    <div class="es"><span class="ic">💼</span>
        <p style="font-size:14px;font-weight:600;color:#475569;">No active jobs yet.</p>
        <p style="font-size:12px;margin-top:8px;max-width:360px;margin-left:auto;margin-right:auto;">Your active jobs appear here when:<br>
        • An employer <strong>accepts your application</strong><br>
        • You <strong>accept a work request</strong> from an employer</p>
        <button onclick="go('findjobs')" style="margin-top:12px;background:#2563eb;color:#fff;border:none;padding:9px 18px;border-radius:9px;cursor:pointer;font-size:12px;font-weight:600;">🔍 Browse Jobs</button>
    </div>
    <?php else: ?>
    <div class="jg">
    <?php foreach ($myJobs as $j): ?>
        <div class="jc active-job">
            <!-- Source tag -->
            <div class="source-tag <?= $j['source']==='application'?'src-app':'src-wr' ?>">
                <?= $j['source']==='application' ? '📋 Via Application' : '📨 Via Work Request' ?>
            </div>
            <div class="jc-head">
                <div class="jc-title"><?= htmlspecialchars($j['title']) ?></div>
                <div class="wage-b">₹<?= number_format((float)$j['wage'],0) ?>/day</div>
            </div>
            <div class="jc-row">📍 <strong><?= htmlspecialchars($j['location']) ?></strong></div>
            <?php if ($j['skills']): ?><div class="jc-row"><span class="sk-pill">🛠 <?= htmlspecialchars($j['skills']) ?></span></div><?php endif; ?>
            <?php if ($j['duration']): ?><div class="jc-row">⏱ Duration: <?= htmlspecialchars($j['duration']) ?></div><?php endif; ?>
            <?php if (!empty($j['description'])): ?><div class="jc-desc"><?= htmlspecialchars(mb_substr($j['description'],0,120,'UTF-8')) ?>…</div><?php endif; ?>
            <div class="jc-meta">
                🏢 <strong><?= htmlspecialchars($j['employer_name']) ?></strong>
                <span class="emp-uid" style="background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:1px 7px;border-radius:7px;font-size:10px;font-weight:700;margin-left:4px;"><?= htmlspecialchars($j['employer_uid']) ?></span>
                <?php if ($j['employer_company']): ?><br>🏛 <?= htmlspecialchars($j['employer_company']) ?><?php endif; ?>
                <br>📞 <?= htmlspecialchars($j['employer_phone']) ?>
                <br>🗓 Started: <?= date('d M Y', strtotime($j['start_date'])) ?>
            </div>
            <div style="margin-top:10px;padding:8px;background:#dcfce7;border-radius:8px;text-align:center;font-size:11px;font-weight:600;color:#166534;">
                ✅ Job In Progress — Waiting for employer to mark as done
            </div>
        </div>
    <?php endforeach; ?>
    </div>
    <?php endif; ?>
</section>

<!-- JOB HISTORY -->
<section id="sec-jobhistory" class="sec">
    <div class="sh"><h1>Job History</h1><span class="chip"><?= count($jobHistory) ?> jobs</span></div>
    <?php if (!$jobHistory): ?>
    <div class="es"><span class="ic">🗂</span><p>No job history yet.</p><p style="font-size:12px;margin-top:6px;">Completed jobs and rejected requests will appear here.</p></div>
    <?php else: ?>
    <div class="jg">
    <?php foreach ($jobHistory as $j):
        $isDone   = !empty($j['completed_at']);
        $isRej    = ($j['reason'] ?? '') === 'rejected';
    ?>
        <div class="jc hist-job <?= $isDone ? 'completed' : '' ?>">
            <!-- Source + reason tag -->
            <div style="display:flex;gap:6px;margin-bottom:8px;flex-wrap:wrap;">
                <div class="source-tag <?= $j['source']==='application'?'src-app':'src-wr' ?>">
                    <?= $j['source']==='application' ? '📋 Application' : '📨 Work Request' ?>
                </div>
                <?php if ($isDone): ?>
                <div style="background:#dbeafe;color:#1e40af;padding:2px 8px;border-radius:8px;font-size:10px;font-weight:700;">✅ Completed</div>
                <?php elseif ($isRej): ?>
                <div style="background:#fee2e2;color:#991b1b;padding:2px 8px;border-radius:8px;font-size:10px;font-weight:700;">❌ Rejected by You</div>
                <?php else: ?>
                <div style="background:#f1f5f9;color:#475569;padding:2px 8px;border-radius:8px;font-size:10px;font-weight:700;">🗑 Deleted/Expired</div>
                <?php endif; ?>
            </div>
            <div class="jc-head">
                <div class="jc-title"><?= htmlspecialchars($j['title']) ?></div>
                <?php if ((float)$j['wage'] > 0): ?>
                <div class="wage-b" style="background:<?= $isDone ? 'linear-gradient(135deg,#2563eb,#1d4ed8)' : 'linear-gradient(135deg,#94a3b8,#64748b)' ?>;">₹<?= number_format((float)$j['wage'],0) ?>/day</div>
                <?php endif; ?>
            </div>
            <div class="jc-row">📍 <?= htmlspecialchars($j['location']) ?></div>
            <?php if ($j['skills']): ?><div class="jc-row"><span class="sk-pill">🛠 <?= htmlspecialchars($j['skills']) ?></span></div><?php endif; ?>
            <?php if ($j['duration']): ?><div class="jc-row">⏱ <?= htmlspecialchars($j['duration']) ?></div><?php endif; ?>
            <div class="jc-meta">
                🏢 <strong><?= htmlspecialchars($j['employer_name']) ?></strong>
                <span style="background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:1px 6px;border-radius:6px;font-size:10px;font-weight:700;margin-left:3px;"><?= htmlspecialchars($j['employer_uid']) ?></span>
                <?php if ($j['employer_company']): ?><br>🏛 <?= htmlspecialchars($j['employer_company']) ?><?php endif; ?>
                <br>📞 <?= htmlspecialchars($j['employer_phone']) ?>
            </div>
            <!-- Completion / rejection details -->
            <?php if ($isDone): ?>
            <div class="completed-box">
                <div style="font-size:11px;font-weight:700;color:#166534;margin-bottom:4px;">✅ Job Completed</div>
                <div style="font-size:11px;color:#166534;">📅 <?= date('d M Y, h:i A', strtotime($j['completed_at'])) ?></div>
                <?php if (!empty($j['completion_note'])): ?>
                <div style="font-size:11px;color:#374151;margin-top:4px;font-style:italic;">"<?= htmlspecialchars($j['completion_note']) ?>"</div>
                <?php endif; ?>
                <?php if ((float)$j['wage'] > 0): ?>
                <div style="font-size:14px;font-weight:800;color:#166534;margin-top:6px;">💰 ₹<?= number_format((float)$j['wage'],0) ?> earned</div>
                <?php endif; ?>
            </div>
            <?php elseif ($isRej): ?>
            <div class="rejected-box">
                <div style="font-size:11px;font-weight:700;color:#991b1b;margin-bottom:4px;">❌ You Rejected This Request</div>
                <div style="font-size:11px;color:#991b1b;">📅 On <?= date('d M Y, h:i A', strtotime($j['start_date'])) ?></div>
            </div>
            <?php else: ?>
            <div style="background:#f1f5f9;border-radius:8px;padding:8px;margin-top:8px;">
                <div style="font-size:11px;color:#64748b;">🗑 Job was deleted or expired</div>
            </div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    </div>
    <?php endif; ?>
</section>

<!-- AVAILABILITY -->
<section id="sec-availability" class="sec">
    <div class="sh"><h1>Availability Calendar</h1><span class="chip" id="avCount">0 days</span></div>
    <div style="display:flex;gap:18px;flex-wrap:wrap;align-items:flex-start;">
        <div class="cal-wrap">
            <div class="cal-header"><button class="cal-nav" onclick="cM(-1)">◀</button><h2 id="calLbl" style="font-size:13px;font-weight:700;color:#0f172a;"></h2><button class="cal-nav" onclick="cM(1)">▶</button></div>
            <div class="cal-grid" id="calGrid"></div>
            <div class="cal-leg"><span><div class="leg-dot" style="background:#22c55e;"></div> Available</span><span><div class="leg-dot" style="background:#ef4444;"></div> Unavailable</span></div>
            <p style="font-size:10px;color:#94a3b8;margin-top:7px;">Click to toggle. Saves automatically.</p>
        </div>
        <div style="background:#fff;padding:16px;border-radius:13px;box-shadow:0 4px 12px rgba(0,0,0,.07);min-width:180px;">
            <h3 style="font-size:13px;font-weight:700;color:#0f172a;margin-bottom:10px;">This Month</h3>
            <div style="font-size:12px;color:#475569;margin-bottom:8px;">🟢 Available: <strong id="avG">0</strong> days</div>
            <div style="font-size:12px;color:#475569;margin-bottom:12px;">🔴 Unavailable: <strong id="avR">0</strong> days</div>
            <p style="font-size:10px;color:#64748b;margin-bottom:6px;">Overall Status:</p>
            <select id="ovSt" style="width:100%;padding:7px 9px;border:1px solid #e2e8f0;border-radius:7px;font-size:11px;background:#fff;" onchange="saveAvail()">
                <option value="available"   <?= ($profile['availability']??'available')==='available'   ?'selected':'' ?>>🟢 Available</option>
                <option value="busy"        <?= ($profile['availability']??'available')==='busy'        ?'selected':'' ?>>🟡 Busy</option>
                <option value="unavailable" <?= ($profile['availability']??'available')==='unavailable' ?'selected':'' ?>>🔴 Not Available</option>
            </select>
        </div>
    </div>
</section>

<!-- EARNINGS -->
<section id="sec-earnings" class="sec">
    <div class="sh"><h1>Earnings</h1></div>
    <div class="earn-grid">
        <div class="earn-card"><label>Total Earned</label><div class="v">₹<?= number_format($totalEarnings,0) ?></div></div>
        <div class="earn-card"><label>Active Jobs</label><div class="v"><?= count($myJobs) ?></div></div>
        <div class="earn-card"><label>Completed Jobs</label><div class="v"><?= count(array_filter($jobHistory,fn($j)=>!empty($j['completed_at']))) ?></div></div>
    </div>
    <?php $completed = array_filter($jobHistory, fn($j) => !empty($j['completed_at'])); ?>
    <?php if (!$completed): ?>
    <div class="es"><span class="ic">💰</span><p>No completed jobs yet.</p></div>
    <?php else: ?>
    <?php foreach ($completed as $e): ?>
    <div class="er">
        <div><strong style="font-size:12px;"><?= htmlspecialchars($e['title']) ?></strong>
            <div style="font-size:10px;color:#64748b;margin-top:2px;">📍 <?= htmlspecialchars($e['location']) ?> · By <?= htmlspecialchars($e['employer_name']) ?> · <?= date('d M Y',strtotime($e['completed_at'])) ?></div>
        </div>
        <div class="er-amt">₹<?= number_format((float)$e['wage'],0) ?></div>
    </div>
    <?php endforeach; ?>
    <?php endif; ?>
</section>

<!-- PROFILE -->
<section id="sec-profile" class="sec">
    <div class="sh"><h1>My Profile</h1><span class="uid-chip"><?= $labUid ?></span></div>
    <div class="pg">
        <div class="pcard">
            <div class="av" id="avBox">
                <span id="avIni"><?= strtoupper(mb_substr($labName,0,1,'UTF-8')) ?></span>
                <img id="avImg" src="" alt="" style="display:none;">
                <label for="picUp" class="pe" title="Change photo">✎</label>
                <input type="file" id="picUp" accept="image/*" hidden>
            </div>
            <div class="p-uid"><?= $labUid ?></div>
            <div class="p-name"><?= $labName ?></div>
            <?php if ($profile['skills']): ?><div class="p-sk">🛠 <?= htmlspecialchars($profile['skills']) ?></div><?php endif; ?>
            <div class="p-loc">📍 <?= htmlspecialchars($profile['location']??'') ?></div>
            <div class="p-st">● <?= ucfirst($profile['status']??'active') ?></div>
            <div class="p-since">Member since <?= date('d M Y',strtotime($profile['created_at']??'now')) ?></div>
            <div class="p-info">
                <div>📞 <span><?= htmlspecialchars($profile['phone']??'') ?></span></div>
                <div>💼 <?= count($myJobs) ?> active · <?= count($jobHistory) ?> completed</div>
                <div>💰 ₹<?= number_format($totalEarnings,0) ?> total earned</div>
                <?php if ((float)($profile['rating']??0) > 0): ?><div>⭐ <span><?= number_format((float)$profile['rating'],1) ?>/5 (<?= (int)$profile['ratings_count'] ?> reviews)</span></div><?php endif; ?>
            </div>
        </div>
        <div class="pfc">
            <div class="tabs">
                <button class="tab active" onclick="oT('t-b',this)">Basic Info</button>
                <button class="tab" onclick="oT('t-s',this)">Skill</button>
                <button class="tab" onclick="oT('t-p',this)">Security</button>
            </div>
            <div id="t-b" class="tp active">
                <div class="fg"><label>Full Name</label><input type="text" id="pNm" value="<?= $labName ?>"></div>
                <div class="fg-r"><div class="fg"><label>Phone</label><input type="text" id="pPh" value="<?= htmlspecialchars($profile['phone']??'') ?>" maxlength="10"></div><div class="fg"><label>Location</label><input type="text" id="pLo" value="<?= htmlspecialchars($profile['location']??'') ?>"></div></div>
                <button class="sb2" onclick="sP('basic')">💾 Save Changes</button><div class="sm" id="sm-b"></div>
            </div>
            <div id="t-s" class="tp">
                <div class="fg"><label>Primary Skill</label>
                    <select id="pSk"><?php foreach ($SKILLS as $v=>$l): ?><option value="<?= $v ?>" <?= ($profile['skills']??'')===$v?'selected':'' ?>><?= $l ?></option><?php endforeach; ?></select></div>
                <button class="sb2" onclick="sP('skill')">💾 Save Skill</button><div class="sm" id="sm-s"></div>
            </div>
            <div id="t-p" class="tp">
                <p style="font-size:11px;color:#64748b;margin-bottom:10px;">Change your login password.</p>
                <div class="fg"><label>Current Password</label><input type="password" id="pOP"></div>
                <div class="fg"><label>New Password (min 6)</label><input type="password" id="pNP"></div>
                <div class="fg"><label>Confirm New</label><input type="password" id="pCP"></div>
                <button class="sb2" onclick="sPwd()">🔒 Update Password</button><div class="sm" id="sm-p"></div>
            </div>
        </div>
    </div>
</section>
</main>
</div>

<script>
const OPEN_TAB = <?= json_encode($openTab) ?>;

function go(id){
    document.querySelectorAll('.sec').forEach(s=>s.classList.remove('active'));
    document.querySelectorAll('.nb').forEach(b=>b.classList.remove('active'));
    document.getElementById('sec-'+id)?.classList.add('active');
    document.getElementById('nb-'+id)?.classList.add('active');
    if(id==='availability') rCal();
}
document.addEventListener('DOMContentLoaded',function(){
    go(OPEN_TAB);
    var p=localStorage.getItem('labPic');
    if(p){var i=document.getElementById('avImg'),n=document.getElementById('avIni');if(i){i.src=p;i.style.display='block';}if(n)n.style.display='none';}
});
function oT(id,btn){
    document.querySelectorAll('.tp').forEach(function(p){p.classList.remove('active');});
    document.querySelectorAll('.tab').forEach(function(b){b.classList.remove('active');});
    document.getElementById(id)?.classList.add('active'); if(btn)btn.classList.add('active');
}
function toast(msg,ok){
    ok=ok===undefined?true:ok;
    var t=document.getElementById('toast'); t.textContent=msg;
    t.style.background=ok?'#166534':'#991b1b'; t.style.display='block';
    clearTimeout(t._t); t._t=setTimeout(function(){t.style.display='none';},3500);
}
document.getElementById('picUp')?.addEventListener('change',function(){
    var f=document.getElementById('picUp').files[0]; if(!f||!f.type.startsWith('image'))return;
    var r=new FileReader(); r.onload=function(){var i=document.getElementById('avImg'),n=document.getElementById('avIni');i.src=r.result;i.style.display='block';if(n)n.style.display='none';localStorage.setItem('labPic',r.result);}; r.readAsDataURL(f);
});

function api(data){
    var fd=new FormData();
    Object.keys(data).forEach(function(k){if(data[k]!==null&&data[k]!==undefined)fd.append(k,data[k]);});
    return fetch('dashboard_labour.php',{method:'POST',body:fd}).then(function(r){if(!r.ok)throw new Error('HTTP '+r.status);return r.json();});
}

function sP(tab){
    var el=document.getElementById(tab==='basic'?'sm-b':tab==='skill'?'sm-s':'sm-p');
    var d={};
    if(tab==='basic') d={ajax_action:'update_profile',name:document.getElementById('pNm').value.trim(),phone:document.getElementById('pPh').value.trim(),location:document.getElementById('pLo').value.trim()};
    if(tab==='skill') d={ajax_action:'update_skill',skill:document.getElementById('pSk').value};
    api(d).then(function(r){el.textContent=r.message;el.style.color=r.success?'#166534':'#991b1b';if(r.success)toast(r.message);}).catch(function(){el.textContent='Network error.';el.style.color='#991b1b';});
}
function sPwd(){
    var op=document.getElementById('pOP').value,np=document.getElementById('pNP').value,cp=document.getElementById('pCP').value,el=document.getElementById('sm-p');
    if(np.length<6){el.textContent='Min 6 chars.';el.style.color='#991b1b';return;}
    if(np!==cp){el.textContent='Passwords do not match.';el.style.color='#991b1b';return;}
    api({ajax_action:'change_password',old_password:op,new_password:np}).then(function(r){el.textContent=r.message;el.style.color=r.success?'#166534':'#991b1b';if(r.success){['pOP','pNP','pCP'].forEach(function(id){document.getElementById(id).value='';});toast(r.message);}}).catch(function(){el.textContent='Error.';el.style.color='#991b1b';});
}

function cancelApp(id,btn){
    if(!confirm('Cancel this application?'))return;
    btn.disabled=true; btn.textContent='…';
    api({ajax_action:'cancel_application',app_id:id}).then(function(d){
        toast(d.message,d.success);
        if(d.success){var row=btn.closest('tr');if(row){var c=[...row.querySelectorAll('td')];row.dataset.st='cancelled';if(c[7])c[7].innerHTML='<span style="background:#f1f5f9;color:#475569;padding:3px 10px;border-radius:18px;font-size:11px;font-weight:700;">Cancelled</span>';if(c[9])c[9].textContent='—';}}
        else{btn.disabled=false;btn.textContent='✗ Cancel';}
    }).catch(function(){toast('Network error',false);btn.disabled=false;btn.textContent='✗ Cancel';});
}

function fA(s,btn){
    document.querySelectorAll('.tab').forEach(function(b){b.classList.remove('active');}); if(btn)btn.classList.add('active');
    document.querySelectorAll('#appTbl tbody tr').forEach(function(r){r.style.display=(s==='all'||r.dataset.st===s)?'':'none';});
}
function fJobs(){
    var lo=(document.getElementById('fLoc')?.value||'').toLowerCase();
    var sk=(document.getElementById('fSk')?.value||'').toLowerCase();
    var wg=parseFloat(document.getElementById('fWg')?.value)||0;
    var v=0;
    document.querySelectorAll('#jobGrid .jc').forEach(function(c){
        var m=(!lo||c.dataset.loc.includes(lo))&&(!sk||c.dataset.sk.includes(sk))&&(!wg||parseFloat(c.dataset.wg)>=wg);
        c.style.display=m?'':'none'; if(m)v++;
    });
    var nm=document.getElementById('noJobs'); if(nm)nm.style.display=v===0?'block':'none';
    var ch=document.getElementById('jCnt'); if(ch)ch.textContent=v+' job'+(v!==1?'s':'')+' shown';
}
function clearJF(){
    ['fLoc','fWg'].forEach(function(i){var e=document.getElementById(i);if(e)e.value='';});
    document.getElementById('fSk').value='';
    document.querySelectorAll('#jobGrid .jc').forEach(function(c){c.style.display='';});
    var nm=document.getElementById('noJobs'); if(nm)nm.style.display='none';
    var ch=document.getElementById('jCnt'); if(ch)ch.textContent='<?= count($openJobs) ?> open';
}
function fWR(s,btn){
    document.querySelectorAll('.tab').forEach(function(b){b.classList.remove('active');}); if(btn)btn.classList.add('active');
    document.querySelectorAll('#wrGrid .wrc').forEach(function(c){c.style.display=(s==='all'||c.dataset.st===s)?'':'none';});
}

/* ================================================================
   RESPOND TO WORK REQUEST — ACCEPT OR REJECT
   Accept → job appears in My Jobs section (no page reload needed,
            but page reload on next visit will show it from DB)
   Reject → job appears in Job History
   ================================================================ */
function respondWR(wrId, status) {
    var msg = status==='accepted'
        ? 'Accept this work request? The job will be added to My Jobs.'
        : 'Reject this work request? It will move to Job History.';
    if(!confirm(msg)) return;

    var acc = document.getElementById('btnAcc-'+wrId);
    var rej = document.getElementById('btnRej-'+wrId);
    if(acc){acc.disabled=true; acc.textContent='…';}
    if(rej){rej.disabled=true; rej.textContent='…';}

    api({ajax_action:'respond_request', wr_id:wrId, status:status})
        .then(function(d){
            if(!d.success){
                toast(d.message||'Something went wrong.',false);
                if(acc){acc.disabled=false; acc.textContent='✓ Accept';}
                if(rej){rej.disabled=false; rej.textContent='✗ Reject';}
                return;
            }
            toast(d.message, true);
            var card      = document.getElementById('wrc-'+wrId);
            var actionBox = document.getElementById('wrAction-'+wrId);
            var badge     = document.getElementById('wrBadge-'+wrId);
            var isAcc     = (status==='accepted');
            if(card){ card.className='wrc '+(isAcc?'accepted':'rejected'); card.dataset.st=status; }
            if(badge){
                var bg=isAcc?'#dcfce7':'#fee2e2', fg=isAcc?'#166534':'#991b1b', lbl=isAcc?'Accepted':'Rejected';
                badge.innerHTML='<span style="background:'+bg+';color:'+fg+';padding:3px 10px;border-radius:20px;font-size:11px;font-weight:700;display:inline-block;">'+lbl+'</span>';
            }
            if(actionBox){
                var icon=isAcc?'✅':'❌';
                var txt=isAcc?'You accepted · Job added to My Jobs':'You rejected · Moved to Job History';
                var bc=isAcc?'#dcfce7':'#fee2e2', bdr=isAcc?'#86efac':'#fca5a5', tc=isAcc?'#166534':'#991b1b';
                actionBox.innerHTML='<div class="wr-result" style="background:'+bc+';border:1.5px solid '+bdr+';">'+'<span class="ico">'+icon+'</span>'+'<div class="txt" style="color:'+tc+';">'+txt+'</div></div>';
            }
            /* Reload after short delay so My Jobs / Job History sections update */
            setTimeout(function(){location.href='dashboard_labour.php?tab='+(isAcc?'myjobs':'jobhistory');}, 1200);
        })
        .catch(function(err){
            toast('Network error. Please try again.',false);
            if(acc){acc.disabled=false; acc.textContent='✓ Accept';}
            if(rej){rej.disabled=false; rej.textContent='✗ Reject';}
            console.error('respondWR error:',err);
        });
}

/* Availability calendar */
var calDate = new Date();
var availability = JSON.parse(localStorage.getItem('lc_cal')||'{}');
function rCal(){
    var g=document.getElementById('calGrid'),lb=document.getElementById('calLbl');
    var yr=calDate.getFullYear(),mo=calDate.getMonth();
    lb.textContent=calDate.toLocaleDateString('en-IN',{month:'long',year:'numeric'});
    g.innerHTML='';
    ['Su','Mo','Tu','We','Th','Fr','Sa'].forEach(function(d){var e=document.createElement('div');e.textContent=d;e.className='cal-dl';g.appendChild(e);});
    var first=new Date(yr,mo,1).getDay(),tot=new Date(yr,mo+1,0).getDate(),av=0,un=0;
    for(var i=0;i<first;i++) g.appendChild(document.createElement('div'));
    for(var day=1;day<=tot;day++){
        var key=yr+'-'+(mo+1)+'-'+day;
        var cell=document.createElement('div'); cell.textContent=day; cell.className='cal-day';
        if(availability[key]==='a'){cell.classList.add('avail');av++;}
        if(availability[key]==='u'){cell.classList.add('unavail');un++;}
        var now=new Date();
        if(day===now.getDate()&&mo===now.getMonth()&&yr===now.getFullYear()) cell.classList.add('today');
        (function(k,c){cell.onclick=function(){tDay(k,c);};})(key,cell);
        g.appendChild(cell);
    }
    var ac=document.getElementById('avCount'),ag=document.getElementById('avG'),ar=document.getElementById('avR');
    if(ac)ac.textContent=av+' available days'; if(ag)ag.textContent=av; if(ar)ar.textContent=un;
}
function tDay(k,cell){
    var cur=availability[k];
    if(!cur){availability[k]='a';cell.className='cal-day avail';}
    else if(cur==='a'){availability[k]='u';cell.className='cal-day unavail';}
    else{delete availability[k];cell.className='cal-day';}
    localStorage.setItem('lc_cal',JSON.stringify(availability));
    rCal(); saveAvail();
}
function cM(d){calDate.setMonth(calDate.getMonth()+d);rCal();}
function saveAvail(){
    var ov=document.getElementById('ovSt')?.value||'available';
    api({ajax_action:'save_availability',availability_json:JSON.stringify(availability),overall_status:ov}).catch(function(){});
}
</script>
</body>
</html>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Labour Dashboard – LabourConnect</title>
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
body{font-family:'Segoe UI',system-ui,sans-serif;background:#f1f5f9;display:flex;flex-direction:column;min-height:100vh;}
.topbar{display:flex;justify-content:space-between;align-items:center;background:linear-gradient(135deg,#0f172a,#1e293b);padding:0 20px;height:60px;position:sticky;top:0;z-index:100;box-shadow:0 3px 12px rgba(0,0,0,.3);}
.t-logo{font-size:18px;font-weight:800;color:#fff;}.t-logo span{color:#38bdf8;}
.t-right{display:flex;align-items:center;gap:10px;}
.t-name{font-size:13px;color:#cbd5e1;}
.uid-chip{background:linear-gradient(135deg,#2563eb,#1d4ed8);color:#fff;padding:4px 12px;border-radius:20px;font-size:12px;font-weight:700;}
.logout-a{background:#ef4444;color:#fff;border:none;padding:6px 14px;border-radius:7px;cursor:pointer;font-size:12px;font-weight:600;text-decoration:none;}
.page{display:flex;flex:1;}
.sb{width:220px;min-width:220px;background:linear-gradient(180deg,#0f172a,#1e293b);padding:14px 8px;display:flex;flex-direction:column;gap:2px;min-height:calc(100vh - 60px);}
.sb-id{text-align:center;background:rgba(255,255,255,.07);border-radius:10px;padding:12px;margin-bottom:10px;border:1px solid rgba(255,255,255,.08);}
.sb-id .lbl{font-size:9px;color:#64748b;font-weight:700;text-transform:uppercase;letter-spacing:1px;}
.sb-id .val{font-size:15px;font-weight:800;color:#38bdf8;margin-top:3px;}
.sb-id .nm{font-size:11px;color:#94a3b8;margin-top:2px;}
.sb-id .sk{font-size:10px;color:#f59e0b;margin-top:1px;}
.nb{display:flex;align-items:center;gap:8px;width:100%;padding:8px 11px;background:transparent;border:none;border-radius:8px;color:#94a3b8;font-size:12px;font-weight:500;cursor:pointer;text-align:left;transition:.2s;}
.nb:hover,.nb.active{background:rgba(255,255,255,.1);color:#fff;}
.nb.active{color:#38bdf8;font-weight:700;}
.nbadge{margin-left:auto;padding:1px 6px;border-radius:8px;font-size:10px;font-weight:700;background:#ef4444;color:#fff;}
.nbadge.b{background:#2563eb;}.nbadge.g{background:#22c55e;}
.sb-div{font-size:9px;color:#334155;font-weight:700;letter-spacing:1px;text-transform:uppercase;padding:8px 11px 2px;}
.sp{flex:1;}
.nb-out{display:flex;align-items:center;gap:8px;width:100%;padding:8px 11px;background:rgba(239,68,68,.13);border:none;border-radius:8px;color:#fca5a5;font-size:12px;font-weight:600;cursor:pointer;margin-top:6px;}
.nb-out:hover{background:rgba(239,68,68,.26);}
.main{flex:1;padding:20px;overflow-y:auto;}
.sec{display:none;}.sec.active{display:block;}
.sh{display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:8px;}
.sh h1{font-size:19px;font-weight:700;color:#0f172a;}
.chip{background:#e2e8f0;color:#475569;padding:3px 10px;border-radius:18px;font-size:11px;font-weight:700;}
.flash{padding:10px 14px;border-radius:8px;margin-bottom:14px;font-size:13px;font-weight:500;}
.fs{background:#dcfce7;color:#166534;border-left:4px solid #22c55e;}
.fe{background:#fee2e2;color:#991b1b;border-left:4px solid #ef4444;}
.sg{display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:11px;margin-bottom:18px;}
.sc{background:#fff;padding:14px 11px;border-radius:12px;box-shadow:0 4px 12px rgba(0,0,0,.07);border-left:4px solid #2563eb;}
.sc.g{border-color:#22c55e;}.sc.o{border-color:#f97316;}.sc.y{border-color:#f59e0b;}.sc.c{border-color:#38bdf8;}.sc.p{border-color:#8b5cf6;}
.sc label{font-size:10px;color:#64748b;font-weight:700;text-transform:uppercase;letter-spacing:.4px;display:block;margin-bottom:5px;}
.sc .v{font-size:22px;font-weight:800;color:#0f172a;}.sc .s{font-size:10px;color:#94a3b8;margin-top:2px;}
.jg{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:14px;}
.jc{background:#fff;border-radius:14px;padding:16px;box-shadow:0 4px 14px rgba(0,0,0,.07);border-top:3px solid #2563eb;transition:transform .2s;}
.jc:hover{transform:translateY(-2px);}
.jc-head{display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:9px;gap:8px;}
.jc-title{font-size:14px;font-weight:700;color:#0f172a;line-height:1.3;}
.wage-b{background:linear-gradient(135deg,#22c55e,#16a34a);color:#fff;padding:4px 9px;border-radius:9px;font-size:12px;font-weight:700;white-space:nowrap;flex-shrink:0;}
.jc-row{font-size:12px;color:#475569;margin:3px 0;}
.sk-p{background:#eff6ff;color:#1d4ed8;padding:2px 7px;border-radius:6px;font-size:11px;font-weight:600;}
.jc-desc{font-size:11px;color:#64748b;margin:7px 0;line-height:1.5;background:#f8fafc;padding:7px 9px;border-radius:7px;}
.jc-meta{font-size:11px;color:#94a3b8;padding-top:7px;border-top:1px solid #f1f5f9;margin-top:7px;}
.slots-bar{height:5px;background:#e2e8f0;border-radius:3px;margin-top:5px;overflow:hidden;}
.slots-fill{height:100%;background:#22c55e;border-radius:3px;}
.full .slots-fill{background:#ef4444;}
.btn-apply{width:100%;margin-top:10px;padding:9px;background:linear-gradient(135deg,#2563eb,#1d4ed8);color:#fff;border:none;border-radius:9px;font-size:13px;font-weight:700;cursor:pointer;}
.btn-apply:hover{opacity:.9;}
.btn-done{width:100%;margin-top:10px;padding:9px;background:#f1f5f9;color:#64748b;border:none;border-radius:9px;font-size:12px;cursor:not-allowed;}
.fbar{display:flex;gap:7px;flex-wrap:wrap;background:#fff;padding:10px 13px;border-radius:10px;box-shadow:0 3px 8px rgba(0,0,0,.05);margin-bottom:13px;}
.fbar input,.fbar select{flex:1;min-width:90px;padding:7px 10px;border:1px solid #e2e8f0;border-radius:7px;font-size:12px;background:#fff;}
.fbar input:focus,.fbar select:focus{outline:none;border-color:#2563eb;}
.cb{padding:7px 12px;background:#f1f5f9;color:#475569;border:none;border-radius:7px;font-size:11px;font-weight:600;cursor:pointer;}
.tw{background:#fff;border-radius:12px;box-shadow:0 4px 12px rgba(0,0,0,.07);overflow:auto;}
.dt{width:100%;border-collapse:collapse;min-width:480px;}
.dt th{background:#f8fafc;padding:9px 11px;text-align:left;font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.3px;border-bottom:2px solid #e2e8f0;white-space:nowrap;}
.dt td{padding:9px 11px;border-bottom:1px solid #f1f5f9;font-size:12px;color:#374151;vertical-align:middle;}
.dt tbody tr:hover{background:#f8fafc;}
.ec{font-size:11px;font-weight:700;color:#f59e0b;}
.btn{padding:5px 10px;border-radius:6px;border:none;cursor:pointer;font-size:11px;font-weight:600;}
.btn:hover{opacity:.85;}.bs{background:#22c55e;color:#fff;}.bd{background:#ef4444;color:#fff;}
.tab{padding:6px 13px;border:none;border-radius:20px;background:#f1f5f9;color:#64748b;font-size:11px;font-weight:600;cursor:pointer;transition:.15s;}
.tab.active{background:#2563eb;color:#fff;}
/* Work request cards */
.wrg{display:grid;grid-template-columns:repeat(auto-fill,minmax(305px,1fr));gap:15px;}
.wrc{background:#fff;border-radius:15px;padding:17px;box-shadow:0 4px 14px rgba(0,0,0,.08);border-left:5px solid #8b5cf6;position:relative;}
.wrc.accepted{border-color:#22c55e;}.wrc.rejected{border-color:#ef4444;}.wrc.cancelled{border-color:#94a3b8;}
.wr-badge{position:absolute;top:14px;right:14px;}
.wr-title{font-size:14px;font-weight:700;color:#0f172a;margin-bottom:10px;padding-right:85px;line-height:1.4;}
.wr-sec{border-radius:9px;padding:10px;margin-bottom:8px;}
.wr-sec-lbl{font-size:9px;font-weight:700;letter-spacing:.6px;text-transform:uppercase;margin-bottom:5px;}
.wr-row{font-size:12px;color:#374151;margin:3px 0;display:flex;align-items:center;gap:5px;flex-wrap:wrap;}
.wr-uid{background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:2px 7px;border-radius:7px;font-size:10px;font-weight:700;}
.wr-msg{background:#fafafa;border:1px solid #e2e8f0;border-radius:9px;padding:10px;margin:7px 0;font-size:12px;color:#374151;line-height:1.6;font-style:italic;}
.wr-time{font-size:10px;color:#94a3b8;margin-top:4px;}
/* BIG Accept / Reject buttons */
.wr-btns{display:grid;grid-template-columns:1fr 1fr;gap:9px;margin-top:13px;}
.btn-acc{padding:13px 8px;background:linear-gradient(135deg,#22c55e,#16a34a);color:#fff;border:none;border-radius:10px;font-size:14px;font-weight:700;cursor:pointer;width:100%;display:flex;align-items:center;justify-content:center;gap:7px;box-shadow:0 4px 12px rgba(34,197,94,.35);transition:all .2s;}
.btn-acc:hover{transform:translateY(-1px);box-shadow:0 6px 18px rgba(34,197,94,.5);}
.btn-acc:disabled{opacity:.45;cursor:not-allowed;transform:none;}
.btn-rej{padding:13px 8px;background:#fff;color:#ef4444;border:2px solid #ef4444;border-radius:10px;font-size:14px;font-weight:700;cursor:pointer;width:100%;display:flex;align-items:center;justify-content:center;gap:7px;transition:all .2s;}
.btn-rej:hover{background:#ef4444;color:#fff;box-shadow:0 4px 12px rgba(239,68,68,.35);}
.btn-rej:disabled{opacity:.45;cursor:not-allowed;}
.wr-result{margin-top:12px;padding:12px;border-radius:9px;text-align:center;}
.wr-ra{background:#dcfce7;border:1.5px solid #86efac;}.wr-rr{background:#fee2e2;border:1.5px solid #fca5a5;}
.wr-ri{font-size:24px;display:block;margin-bottom:5px;}.wr-rt{font-size:13px;font-weight:700;}
/* My Jobs cards */
.mjg{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:14px;}
.mjc{background:#fff;border-radius:14px;padding:16px;box-shadow:0 4px 14px rgba(0,0,0,.07);border-top:4px solid #22c55e;position:relative;}
.mjc-src{position:absolute;top:14px;right:14px;font-size:10px;font-weight:700;padding:2px 8px;border-radius:8px;background:#eff6ff;color:#1d4ed8;}
.mjc-title{font-size:15px;font-weight:700;color:#0f172a;margin-bottom:9px;padding-right:85px;}
.mjc-row{font-size:12px;color:#475569;margin:3px 0;display:flex;align-items:center;gap:5px;}
.mjc-wage{font-size:18px;font-weight:800;color:#22c55e;margin:7px 0;}
.mjc-emp{background:#f8fafc;border-radius:8px;padding:9px;margin-top:8px;}
.mjc-emp-lbl{font-size:9px;font-weight:700;letter-spacing:.5px;color:#64748b;text-transform:uppercase;margin-bottom:4px;}
/* Job History cards */
.hjg{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:14px;}
.hjc{background:#fff;border-radius:14px;padding:16px;box-shadow:0 4px 14px rgba(0,0,0,.07);border-top:4px solid #94a3b8;}
.hjc.completed{border-color:#3b82f6;}
.hjc-title{font-size:14px;font-weight:700;color:#374151;margin-bottom:9px;padding-right:105px;}
.hjc-row{font-size:12px;color:#64748b;margin:3px 0;}
.hjc-note{background:#f8fafc;border-radius:7px;padding:8px 10px;font-size:11px;color:#475569;margin-top:7px;font-style:italic;}
/* Profile */
.pg{display:grid;grid-template-columns:225px 1fr;gap:16px;}
.pcard{background:#fff;border-radius:14px;padding:18px;box-shadow:0 4px 12px rgba(0,0,0,.07);text-align:center;display:flex;flex-direction:column;align-items:center;gap:7px;}
.av{width:78px;height:78px;border-radius:50%;background:linear-gradient(135deg,#0f172a,#2563eb);display:flex;align-items:center;justify-content:center;font-size:28px;color:#fff;font-weight:800;position:relative;overflow:hidden;flex-shrink:0;}
.av img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;border-radius:50%;}
.pe{position:absolute;bottom:1px;right:1px;background:#38bdf8;color:#fff;width:21px;height:21px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:10px;cursor:pointer;z-index:2;}
.p-uid{background:linear-gradient(135deg,#2563eb,#1d4ed8);color:#fff;padding:4px 11px;border-radius:18px;font-size:12px;font-weight:800;}
.p-name{font-size:16px;font-weight:700;color:#0f172a;}
.p-sk{font-size:12px;color:#f59e0b;font-weight:600;}
.p-loc,.p-since{font-size:10px;color:#94a3b8;}
.p-st{padding:3px 9px;border-radius:18px;font-size:11px;font-weight:700;background:#dcfce7;color:#166534;}
.p-info{border-top:1px solid #f1f5f9;padding-top:8px;width:100%;}
.p-info div{font-size:11px;color:#475569;margin-bottom:4px;}
.p-info span{color:#0f172a;font-weight:500;}
.pfc{background:#fff;border-radius:14px;padding:18px;box-shadow:0 4px 12px rgba(0,0,0,.07);}
.tabs{display:flex;gap:6px;margin-bottom:14px;border-bottom:2px solid #f1f5f9;padding-bottom:9px;}
.tp{display:none;}.tp.active{display:block;}
.fg{margin-bottom:11px;}.fg label{display:block;margin-bottom:4px;font-size:12px;font-weight:600;color:#374151;}
.fg input,.fg select{width:100%;padding:9px 11px;border:1px solid #e2e8f0;border-radius:8px;font-size:13px;background:#fff;}
.fg input:focus,.fg select:focus{outline:none;border-color:#2563eb;box-shadow:0 0 0 3px rgba(37,99,235,.1);}
.fg-r{display:flex;gap:11px;}.fg-r .fg{flex:1;}
.sb2{width:100%;padding:9px;background:#2563eb;color:#fff;border:none;border-radius:8px;font-size:13px;font-weight:700;cursor:pointer;margin-top:3px;}
.sm{margin-top:5px;text-align:center;font-size:12px;min-height:14px;}
/* Calendar */
.cal-wrap{background:#fff;border-radius:14px;padding:18px;box-shadow:0 4px 12px rgba(0,0,0,.07);width:305px;}
.cal-header{display:flex;justify-content:space-between;align-items:center;margin-bottom:11px;}
.cal-nav{background:#f1f5f9;border:none;padding:5px 10px;border-radius:7px;cursor:pointer;}
.cal-grid{display:grid;grid-template-columns:repeat(7,1fr);gap:2px;}
.cal-dl{text-align:center;font-size:10px;font-weight:700;color:#64748b;padding:3px;}
.cal-day{text-align:center;padding:5px 2px;border-radius:6px;font-size:12px;cursor:pointer;transition:.15s;}
.cal-day:hover{background:#f1f5f9;}.cal-day.avail{background:#dcfce7;color:#166534;font-weight:700;}
.cal-day.unavail{background:#fee2e2;color:#991b1b;font-weight:700;}.cal-day.today{outline:2px solid #2563eb;}
.cal-leg{display:flex;gap:11px;margin-top:9px;flex-wrap:wrap;}
.cal-leg span{font-size:11px;color:#64748b;display:flex;align-items:center;gap:4px;}
.leg-dot{width:9px;height:9px;border-radius:50%;}
/* Earnings */
.earn-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(110px,1fr));gap:11px;margin-bottom:18px;}
.earn-card{background:#fff;padding:13px 11px;border-radius:12px;box-shadow:0 4px 12px rgba(0,0,0,.07);border-left:4px solid #22c55e;text-align:center;}
.earn-card label{font-size:10px;color:#64748b;font-weight:700;text-transform:uppercase;display:block;margin-bottom:5px;}
.earn-card .v{font-size:19px;font-weight:800;color:#0f172a;}
.er{display:flex;justify-content:space-between;align-items:center;background:#fff;border-radius:10px;padding:12px 14px;margin-bottom:8px;box-shadow:0 3px 8px rgba(0,0,0,.06);}
.er-amt{font-size:16px;font-weight:800;color:#22c55e;}
.es{text-align:center;padding:38px 14px;color:#94a3b8;}
.es .ic{font-size:32px;margin-bottom:9px;display:block;}
#toast{position:fixed;bottom:20px;right:20px;background:#0f172a;color:#fff;padding:12px 17px;border-radius:10px;font-size:13px;z-index:9999;display:none;max-width:300px;box-shadow:0 8px 24px rgba(0,0,0,.2);}
@media(max-width:860px){.pg{grid-template-columns:1fr;}.fg-r{flex-direction:column;}}
@media(max-width:600px){.page{flex-direction:column;}.sb{width:100%;min-height:auto;}.main{padding:12px;}}
</style>
</head>
<body>
<div id="toast"></div>

<header class="topbar">
    <div class="t-logo">Labour<span>Connect</span></div>
    <div class="t-right">
        <span class="t-name">👷 <?= $labName ?></span>
        <span class="uid-chip"><?= $labUid ?></span>
        <a href="logout.php" class="logout-a">Logout</a>
    </div>
</header>

<div class="page">
<aside class="sb">
    <div class="sb-id">
        <div class="lbl">Labour ID</div>
        <div class="val"><?= $labUid ?></div>
        <div class="nm"><?= $labName ?></div>
        <?php if ($profile['skills']): ?><div class="sk">🛠 <?= htmlspecialchars($profile['skills']) ?></div><?php endif; ?>
    </div>
    <button class="nb" id="nb-overview" onclick="go('overview')">📊 Overview</button>
    <div class="sb-div">FIND WORK</div>
    <button class="nb" id="nb-jobs" onclick="go('jobs')">💼 Find Jobs <span class="nbadge b"><?= count($openJobs) ?></span></button>
    <button class="nb" id="nb-applications" onclick="go('applications')">📋 Applications<?php if ($pendingApps): ?> <span class="nbadge"><?= $pendingApps ?></span><?php endif; ?></button>
    <button class="nb" id="nb-requests" onclick="go('requests')">📨 Work Requests<?php if ($pendingWR): ?> <span class="nbadge"><?= $pendingWR ?></span><?php endif; ?></button>
    <div class="sb-div">MY WORK</div>
    <button class="nb" id="nb-myjobs" onclick="go('myjobs')">⚡ My Jobs<?php if (count($myJobs)): ?> <span class="nbadge g"><?= count($myJobs) ?></span><?php endif; ?></button>
    <button class="nb" id="nb-jobhistory" onclick="go('jobhistory')">🗂 Job History<?php if (count($jobHistory)): ?> <span class="nbadge b"><?= count($jobHistory) ?></span><?php endif; ?></button>
    <button class="nb" id="nb-earnings" onclick="go('earnings')">💰 Earnings</button>
    <div class="sb-div">ACCOUNT</div>
    <button class="nb" id="nb-availability" onclick="go('availability')">📅 Availability</button>
    <button class="nb" id="nb-profile" onclick="go('profile')">👤 Profile</button>
    <div class="sp"></div>
    <button class="nb-out" onclick="location.href='logout.php'">🚪 Logout</button>
</aside>

<main class="main">
<?php if ($flash): ?>
<div class="flash <?= $flash['type']==='success'?'fs':'fe' ?>"><?= htmlspecialchars($flash['message']) ?></div>
<?php endif; ?>

<!-- OVERVIEW -->
<section id="sec-overview" class="sec">
    <div class="sh"><h1>Overview</h1><span class="chip"><?= date('d M Y, h:i A') ?></span></div>
    <div class="sg">
        <div class="sc c"><label>Labour ID</label><div class="v" style="font-size:14px;"><?= $labUid ?></div><div class="s"><?= htmlspecialchars($profile['skills']?:'No skill set') ?></div></div>
        <div class="sc"><label>Open Jobs</label><div class="v"><?= count($openJobs) ?></div><div class="s">Available</div></div>
        <div class="sc o"><label>Pending Apps</label><div class="v"><?= $pendingApps ?></div><div class="s">Awaiting response</div></div>
        <div class="sc p"><label>Work Requests</label><div class="v"><?= count($workRequests) ?></div><div class="s"><?= $pendingWR ?> pending</div></div>
        <div class="sc g"><label>My Active Jobs</label><div class="v"><?= count($myJobs) ?></div><div class="s">Currently active</div></div>
        <div class="sc y"><label>Total Earned</label><div class="v" style="font-size:14px;">₹<?= number_format($totalEarnings,0) ?></div><div class="s"><?= $acceptedApps ?> jobs</div></div>
    </div>
    <div class="sh" style="margin-top:4px;"><h1 style="font-size:15px;">Recent Open Jobs</h1>
        <button onclick="go('jobs')" style="background:#2563eb;color:#fff;border:none;padding:6px 13px;border-radius:15px;cursor:pointer;font-size:11px;font-weight:600;">View All →</button></div>
    <?php if (empty($openJobs)): ?>
    <div class="es"><span class="ic">💼</span><p>No open jobs right now.</p></div>
    <?php else: ?><div class="jg">
    <?php foreach (array_slice($openJobs,0,3) as $j): $done=in_array((int)$j['id'],$appIds,true); ?>
        <div class="jc"><div class="jc-head"><div class="jc-title"><?= htmlspecialchars($j['title']) ?></div><div class="wage-b">₹<?= number_format((float)$j['wage'],0) ?>/day</div></div>
        <div class="jc-row">📍 <?= htmlspecialchars($j['location']) ?></div>
        <?php if ($j['job_skills']): ?><div class="jc-row"><span class="sk-p">🛠 <?= htmlspecialchars($j['job_skills']) ?></span></div><?php endif; ?>
        <div class="jc-meta">By <?= htmlspecialchars($j['employer_name']) ?> · <?= date('d M Y',strtotime($j['created_at'])) ?></div>
        <?php if ($done): ?><button class="btn-done" disabled>✓ Applied</button><?php else: ?>
        <form method="post"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>"><input type="hidden" name="job_id" value="<?= $j['id'] ?>"><button type="submit" name="apply" class="btn-apply">Apply Now →</button></form>
        <?php endif; ?></div>
    <?php endforeach; ?></div><?php endif; ?>
</section>

<!-- FIND JOBS -->
<section id="sec-jobs" class="sec">
    <div class="sh"><h1>Find Jobs</h1><span class="chip" id="jCnt"><?= count($openJobs) ?> open</span></div>
    <div class="fbar">
        <input type="text" id="fLoc" placeholder="📍 Location…" oninput="fJobs()">
        <select id="fSk" onchange="fJobs()"><option value="">All Skills</option>
            <?php foreach ($SKILLS as $v=>$l): ?><option value="<?= $v ?>"><?= $l ?></option><?php endforeach; ?>
        </select>
        <input type="number" id="fWg" placeholder="Min ₹/day" oninput="fJobs()" style="max-width:100px;">
        <button class="cb" onclick="clearJF()">Clear</button>
    </div>
    <?php if (empty($openJobs)): ?><div class="es"><span class="ic">💼</span><p>No open jobs right now.</p></div>
    <?php else: ?><div class="jg" id="jobGrid">
    <?php foreach ($openJobs as $j):
        $done=in_array((int)$j['id'],$appIds,true);
        $filled=(int)$j['accepted_count'];$max=max(1,(int)$j['max_workers']);
        $pct=min(100,round($filled/$max*100));$full=$filled>=$max;
        $diff=$j['expiry_date']?ceil((strtotime($j['expiry_date'])-time())/86400):null;
    ?>
        <div class="jc" data-loc="<?= strtolower(htmlspecialchars($j['location'])) ?>" data-sk="<?= strtolower(htmlspecialchars($j['job_skills'])) ?>" data-wg="<?= (float)$j['wage'] ?>">
            <div class="jc-head"><div class="jc-title"><?= htmlspecialchars($j['title']) ?></div><div class="wage-b">₹<?= number_format((float)$j['wage'],0) ?>/day</div></div>
            <div class="jc-row">📍 <strong><?= htmlspecialchars($j['location']) ?></strong></div>
            <?php if ($j['job_skills']): ?><div class="jc-row"><span class="sk-p">🛠 <?= htmlspecialchars($j['job_skills']) ?></span></div><?php endif; ?>
            <?php if ($j['duration']): ?><div class="jc-row">⏱ <?= htmlspecialchars($j['duration']) ?></div><?php endif; ?>
            <?php if ($j['description']): ?><div class="jc-desc"><?= htmlspecialchars(mb_substr($j['description'],0,110,'UTF-8')) ?><?= mb_strlen($j['description'],'UTF-8')>110?'…':'' ?></div><?php endif; ?>
            <div class="jc-meta">🏢 <strong><?= htmlspecialchars($j['employer_name']) ?></strong> <span style="color:#f59e0b;font-weight:700;"><?= htmlspecialchars($j['employer_uid']) ?></span><?php if ($j['employer_company']): ?> · <?= htmlspecialchars($j['employer_company']) ?><?php endif; ?></div>
            <div style="display:flex;justify-content:space-between;margin-top:6px;">
                <span style="font-size:11px;color:<?= $full?'#ef4444':'#475569' ?>;font-weight:<?= $full?'700':'400' ?>;"><?= $full?'🔴 Full':"👷 {$filled}/{$max}" ?></span>
                <?php if ($diff!==null): ?><span style="font-size:11px;font-weight:600;color:<?= $diff<=3?'#f97316':'#64748b' ?>;">⏰ <?= $diff ?>d left</span><?php endif; ?>
            </div>
            <div class="slots-bar<?= $full?' full':'' ?>"><div class="slots-fill" style="width:<?= $pct ?>%;"></div></div>
            <div style="font-size:10px;color:#94a3b8;margin-top:4px;">Posted <?= date('d M Y',strtotime($j['created_at'])) ?></div>
            <?php if ($done): ?><button class="btn-done" disabled>✓ Already Applied</button>
            <?php elseif ($full): ?><button class="btn-done" disabled>🔴 Slots Full</button>
            <?php else: ?><form method="post"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>"><input type="hidden" name="job_id" value="<?= $j['id'] ?>"><button type="submit" name="apply" class="btn-apply">Apply Now →</button></form><?php endif; ?>
        </div>
    <?php endforeach; ?></div>
    <p id="noJobs" style="display:none;text-align:center;padding:20px;color:#94a3b8;">No jobs match your filter.</p>
    <?php endif; ?>
</section>

<!-- MY APPLICATIONS -->
<section id="sec-applications" class="sec">
    <div class="sh"><h1>My Applications</h1><span class="chip"><?= count($allApps) ?> total</span></div>
    <p style="font-size:11px;color:#64748b;background:#eff6ff;padding:8px 12px;border-radius:8px;margin-bottom:12px;">💡 <strong>Accepted</strong> applications are shown in <strong>My Jobs</strong>. Cancel pending applications here before the employer responds.</p>
    <div style="display:flex;gap:6px;margin-bottom:12px;flex-wrap:wrap;">
        <button class="tab active" onclick="fApps('all',this)">All (<?= count($allApps) ?>)</button>
        <button class="tab" onclick="fApps('pending',this)">Pending (<?= $pendingApps ?>)</button>
        <button class="tab" onclick="fApps('accepted',this)">Accepted (<?= $acceptedApps ?>)</button>
        <button class="tab" onclick="fApps('rejected',this)">Rejected (<?= count(array_filter($allApps,fn($a)=>$a['status']==='rejected')) ?>)</button>
    </div>
    <?php if (empty($allApps)): ?><div class="es"><span class="ic">📋</span><p>No applications yet.</p><button onclick="go('jobs')" style="margin-top:9px;background:#2563eb;color:#fff;border:none;padding:8px 15px;border-radius:8px;cursor:pointer;font-size:12px;font-weight:600;">Browse Jobs</button></div>
    <?php else: ?><div class="tw"><table class="dt" id="appTbl">
        <thead><tr><th>#</th><th>Job Title</th><th>Skill</th><th>Employer</th><th>Location</th><th>Wage</th><th>Slots</th><th>Status</th><th>Applied</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach ($allApps as $i=>$ap): ?>
        <tr data-st="<?= $ap['status'] ?>">
            <td style="color:#94a3b8;"><?= $i+1 ?></td>
            <td><strong><?= htmlspecialchars($ap['job_title']) ?></strong><?php if ($ap['job_duration']): ?><br><small style="color:#64748b;">⏱ <?= htmlspecialchars($ap['job_duration']) ?></small><?php endif; ?></td>
            <td><?= $ap['job_skills']?'<span class="sk-p">'.htmlspecialchars($ap['job_skills']).'</span>':'—' ?></td>
            <td><strong><?= htmlspecialchars($ap['emp_name']) ?></strong><br><span class="ec"><?= htmlspecialchars($ap['emp_uid']) ?></span><?php if ($ap['emp_company']): ?><br><small style="color:#2563eb;">🏢 <?= htmlspecialchars($ap['emp_company']) ?></small><?php endif; ?></td>
            <td>📍 <?= htmlspecialchars($ap['job_location']) ?></td>
            <td><strong style="color:#22c55e;">₹<?= number_format((float)$ap['job_wage'],0) ?></strong></td>
            <td style="text-align:center;font-weight:700;color:<?= (int)$ap['job_filled']>=(int)$ap['job_max']?'#ef4444':'#2563eb' ?>;"><?= (int)$ap['job_filled'] ?>/<?= (int)$ap['job_max'] ?></td>
            <td><?= lBadge($ap['status']) ?><?php if ($ap['status']==='accepted'): ?><br><small style="color:#166534;font-size:10px;">→ In My Jobs</small><?php endif; ?></td>
            <td style="font-size:10px;"><?= date('d M Y',strtotime($ap['applied_at'])) ?></td>
            <td><?php if ($ap['status']==='pending'): ?><button class="btn bd" id="cancelBtn-<?= $ap['id'] ?>" onclick="cancelApp(<?= $ap['id'] ?>,this)">✗ Cancel</button><?php else: ?><span style="color:#94a3b8;font-size:10px;">—</span><?php endif; ?></td>
        </tr>
        <?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>

<!-- WORK REQUESTS -->
<section id="sec-requests" class="sec">
    <div class="sh"><h1>Work Requests from Employers</h1><span class="chip"><?= count($workRequests) ?> total<?= $pendingWR?" · {$pendingWR} pending":'' ?></span></div>
    <p style="font-size:11px;color:#64748b;background:#fdf4ff;border:1px solid #e9d5ff;padding:9px 12px;border-radius:8px;margin-bottom:14px;">
        📨 <strong>Accept</strong> → Job is added to your <strong>My Jobs</strong> module &nbsp;|&nbsp;
        <strong>Reject</strong> → Moved to your <strong>Job History</strong> module
    </p>
    <?php if (empty($workRequests)): ?>
    <div class="es"><span class="ic">📨</span><p style="font-size:14px;font-weight:600;color:#475569;">No work requests yet.</p><p style="font-size:12px;margin-top:6px;">When an employer sends you a direct work request, it will appear here with Accept and Reject buttons.</p></div>
    <?php else: ?>
    <div style="display:flex;gap:6px;margin-bottom:13px;flex-wrap:wrap;">
        <button class="tab active" onclick="fWR('all',this)">All (<?= count($workRequests) ?>)</button>
        <button class="tab" onclick="fWR('pending',this)">🔔 Pending (<?= $pendingWR ?>)</button>
        <button class="tab" onclick="fWR('accepted',this)">✅ Accepted</button>
        <button class="tab" onclick="fWR('rejected',this)">❌ Rejected</button>
    </div>
    <div class="wrg" id="wrGrid">
    <?php foreach ($workRequests as $wr): ?>
        <div class="wrc <?= htmlspecialchars($wr['status']) ?>" id="wrc-<?= (int)$wr['id'] ?>" data-st="<?= htmlspecialchars($wr['status']) ?>">
            <div class="wr-badge" id="wrBadge-<?= (int)$wr['id'] ?>"><?= lBadge($wr['status']) ?></div>
            <div class="wr-title"><?= !empty($wr['job_title'])?'📋 '.htmlspecialchars($wr['job_title']):'📨 Direct Work Request' ?></div>
            <div class="wr-sec" style="background:#f8fafc;border:1px solid #e2e8f0;">
                <div class="wr-sec-lbl" style="color:#64748b;">📤 From Employer</div>
                <div class="wr-row">🏢 <strong><?= htmlspecialchars($wr['emp_name']) ?></strong> <span class="wr-uid"><?= htmlspecialchars($wr['emp_uid']) ?></span></div>
                <?php if ($wr['emp_company']): ?><div class="wr-row">🏛 <?= htmlspecialchars($wr['emp_company']) ?></div><?php endif; ?>
                <div class="wr-row">📞 <?= htmlspecialchars($wr['emp_phone']) ?></div>
                <div class="wr-row">📍 <?= htmlspecialchars($wr['emp_location']) ?></div>
            </div>
            <?php if (!empty($wr['job_title'])): ?>
            <div class="wr-sec" style="background:#eff6ff;border:1px solid #bfdbfe;">
                <div class="wr-sec-lbl" style="color:#1d4ed8;">💼 Job Details</div>
                <div class="wr-row"><strong><?= htmlspecialchars($wr['job_title']) ?></strong></div>
                <?php if ($wr['job_location']): ?><div class="wr-row">📍 <?= htmlspecialchars($wr['job_location']) ?></div><?php endif; ?>
                <?php if ((float)$wr['job_wage']>0): ?><div class="wr-row">💰 <strong style="color:#22c55e;font-size:13px;">₹<?= number_format((float)$wr['job_wage'],0) ?>/day</strong></div><?php endif; ?>
                <?php if ($wr['job_skills']): ?><div class="wr-row"><span class="sk-p">🛠 <?= htmlspecialchars($wr['job_skills']) ?></span></div><?php endif; ?>
                <?php if ($wr['job_duration']): ?><div class="wr-row">⏱ <?= htmlspecialchars($wr['job_duration']) ?></div><?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if (!empty(trim($wr['message']))): ?><div class="wr-msg"><?= htmlspecialchars($wr['message']) ?></div><?php endif; ?>
            <div class="wr-time">📅 Received <?= date('d M Y, h:i A',strtotime($wr['created_at'])) ?></div>
            <div id="wrAction-<?= (int)$wr['id'] ?>">
            <?php if ($wr['status']==='pending'): ?>
                <div class="wr-btns">
                    <button class="btn-acc" id="btnA-<?= (int)$wr['id'] ?>" onclick="respondWR(<?= (int)$wr['id'] ?>,'accepted')">✓ Accept</button>
                    <button class="btn-rej" id="btnR-<?= (int)$wr['id'] ?>" onclick="respondWR(<?= (int)$wr['id'] ?>,'rejected')">✗ Reject</button>
                </div>
            <?php elseif ($wr['status']==='accepted'): ?>
                <div class="wr-result wr-ra"><span class="wr-ri">✅</span><div class="wr-rt" style="color:#166534;">Accepted — See My Jobs</div></div>
            <?php else: ?>
                <div class="wr-result wr-rr"><span class="wr-ri">❌</span><div class="wr-rt" style="color:#991b1b;">Rejected — See Job History</div></div>
            <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
    </div><?php endif; ?>
</section>

<!-- MY JOBS -->
<section id="sec-myjobs" class="sec">
    <div class="sh"><h1>My Jobs</h1><span class="chip"><?= count($myJobs) ?> active</span></div>
    <p style="font-size:11px;color:#64748b;background:#f0fdf4;border:1px solid #86efac;padding:9px 12px;border-radius:8px;margin-bottom:14px;">⚡ Jobs appear here when your <strong>application is accepted by employer</strong> OR when you <strong>accept a work request</strong>. Once the employer marks the job as done, it moves to <strong>Job History</strong>.</p>
    <?php if (empty($myJobs)): ?>
    <div class="es"><span class="ic">⚡</span><p style="font-size:14px;font-weight:600;color:#475569;">No active jobs right now.</p><p style="font-size:12px;margin-top:6px;">Apply for jobs or accept work requests to see them here.</p>
        <div style="display:flex;gap:9px;justify-content:center;margin-top:13px;">
            <button onclick="go('jobs')" style="background:#2563eb;color:#fff;border:none;padding:8px 14px;border-radius:8px;cursor:pointer;font-size:12px;font-weight:600;">💼 Find Jobs</button>
            <button onclick="go('requests')" style="background:#8b5cf6;color:#fff;border:none;padding:8px 14px;border-radius:8px;cursor:pointer;font-size:12px;font-weight:600;">📨 Work Requests</button>
        </div>
    </div>
    <?php else: ?><div class="mjg">
    <?php foreach ($myJobs as $mj): ?>
        <div class="mjc">
            <div class="mjc-src"><?= $mj['source']==='work_request'?'📨 Work Request':'📋 Application' ?></div>
            <div class="mjc-title"><?= htmlspecialchars($mj['title']) ?></div>
            <?php if (!empty($mj['skills'])): ?><div class="mjc-row"><span class="sk-p">🛠 <?= htmlspecialchars($mj['skills']) ?></span></div><?php endif; ?>
            <div class="mjc-row">📍 <strong><?= htmlspecialchars($mj['location']) ?></strong></div>
            <?php if (!empty($mj['duration'])): ?><div class="mjc-row">⏱ <?= htmlspecialchars($mj['duration']) ?></div><?php endif; ?>
            <div class="mjc-wage">₹<?= number_format((float)$mj['wage'],0) ?><span style="font-size:12px;font-weight:500;color:#64748b;">/day</span></div>
            <?php if (!empty($mj['description'])): ?><div class="jc-desc"><?= htmlspecialchars(mb_substr($mj['description'],0,100,'UTF-8')) ?><?= mb_strlen($mj['description'],'UTF-8')>100?'…':'' ?></div><?php endif; ?>
            <div class="mjc-emp">
                <div class="mjc-emp-lbl">Employer</div>
                <div style="font-size:13px;font-weight:700;color:#0f172a;"><?= htmlspecialchars($mj['emp_name']) ?> <span class="ec"><?= htmlspecialchars($mj['emp_uid']) ?></span></div>
                <?php if ($mj['emp_company']): ?><div style="font-size:11px;color:#2563eb;">🏢 <?= htmlspecialchars($mj['emp_company']) ?></div><?php endif; ?>
                <div style="font-size:11px;color:#475569;">📞 <?= htmlspecialchars($mj['emp_phone']) ?></div>
            </div>
            <div style="font-size:10px;color:#94a3b8;margin-top:7px;">Started <?= date('d M Y',strtotime($mj['start_date'])) ?></div>
            <div style="margin-top:9px;padding:7px 10px;background:#dcfce7;border-radius:7px;text-align:center;font-size:11px;font-weight:700;color:#166534;">🟢 Active</div>
        </div>
    <?php endforeach; ?>
    </div><?php endif; ?>
</section>

<!-- JOB HISTORY -->
<section id="sec-jobhistory" class="sec">
    <div class="sh"><h1>Job History</h1><span class="chip"><?= count($jobHistory) ?> record<?= count($jobHistory)!==1?'s':'' ?></span></div>
    <p style="font-size:11px;color:#64748b;background:#f8fafc;border:1px solid #e2e8f0;padding:9px 12px;border-radius:8px;margin-bottom:14px;">🗂 Shows <strong>completed jobs</strong> (employer marked as done) and <strong>rejected/cancelled</strong> work requests.</p>
    <?php if (empty($jobHistory)): ?>
    <div class="es"><span class="ic">🗂</span><p style="font-size:14px;font-weight:600;color:#475569;">No history yet.</p><p style="font-size:12px;margin-top:6px;">Completed and ended jobs will appear here.</p></div>
    <?php else: ?><div class="hjg">
    <?php foreach ($jobHistory as $hj): $isComp=($hj['reason']==='completed'); ?>
        <div class="hjc <?= $isComp?'completed':'' ?>">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:8px;gap:8px;">
                <div class="hjc-title"><?= htmlspecialchars($hj['title']) ?></div>
                <?= lBadge($hj['reason']) ?>
            </div>
            <?php if (!empty($hj['skills'])): ?><div class="hjc-row"><span class="sk-p">🛠 <?= htmlspecialchars($hj['skills']) ?></span></div><?php endif; ?>
            <div class="hjc-row">📍 <?= htmlspecialchars($hj['location']) ?></div>
            <?php if ((float)$hj['wage']>0): ?><div class="hjc-row">💰 <strong style="color:#22c55e;">₹<?= number_format((float)$hj['wage'],0) ?>/day</strong></div><?php endif; ?>
            <?php if (!empty($hj['duration'])): ?><div class="hjc-row">⏱ <?= htmlspecialchars($hj['duration']) ?></div><?php endif; ?>
            <div style="background:#f8fafc;border-radius:7px;padding:7px 9px;margin:7px 0;font-size:11px;color:#475569;">
                🏢 <strong style="color:#0f172a;"><?= htmlspecialchars($hj['emp_name']) ?></strong>
                <span class="ec" style="margin-left:3px;"><?= htmlspecialchars($hj['emp_uid']) ?></span>
                <?php if ($hj['emp_company']): ?> · <?= htmlspecialchars($hj['emp_company']) ?><?php endif; ?>
                <br>📞 <?= htmlspecialchars($hj['emp_phone']) ?>
            </div>
            <?php if (!empty($hj['note'])): ?><div class="hjc-note">📝 <?= htmlspecialchars(mb_substr($hj['note'],0,120,'UTF-8')) ?></div><?php endif; ?>
            <div style="font-size:10px;color:#94a3b8;margin-top:5px;"><?= $isComp?'✅ Completed':'📅 Ended' ?>: <?= date('d M Y',strtotime($hj['ended_at']??'now')) ?></div>
        </div>
    <?php endforeach; ?>
    </div><?php endif; ?>
</section>

<!-- AVAILABILITY -->
<section id="sec-availability" class="sec">
    <div class="sh"><h1>Availability Calendar</h1><span class="chip" id="avCount">0 available days</span></div>
    <div style="display:flex;gap:16px;flex-wrap:wrap;align-items:flex-start;">
        <div class="cal-wrap">
            <div class="cal-header"><button class="cal-nav" onclick="cM(-1)">◀</button><h2 id="calLbl" style="font-size:13px;font-weight:700;color:#0f172a;"></h2><button class="cal-nav" onclick="cM(1)">▶</button></div>
            <div class="cal-grid" id="calGrid"></div>
            <div class="cal-leg"><span><div class="leg-dot" style="background:#22c55e;"></div> Available</span><span><div class="leg-dot" style="background:#ef4444;"></div> Unavailable</span></div>
            <p style="font-size:11px;color:#94a3b8;margin-top:6px;">Click a date to toggle. Saves automatically.</p>
        </div>
        <div style="background:#fff;padding:15px;border-radius:13px;box-shadow:0 4px 12px rgba(0,0,0,.07);min-width:185px;">
            <h3 style="font-size:13px;font-weight:700;color:#0f172a;margin-bottom:9px;">This Month</h3>
            <div style="font-size:12px;color:#475569;margin-bottom:5px;">🟢 Available: <strong id="avG">0</strong> days</div>
            <div style="font-size:12px;color:#475569;">🔴 Unavailable: <strong id="avR">0</strong> days</div>
            <div style="margin-top:13px;border-top:1px solid #f1f5f9;padding-top:10px;">
                <p style="font-size:11px;color:#64748b;margin-bottom:5px;">Overall Status:</p>
                <select id="ovSt" style="width:100%;padding:7px 10px;border:1px solid #e2e8f0;border-radius:7px;font-size:12px;background:#fff;" onchange="saveAvail()">
                    <option value="available"   <?= ($profile['availability']??'available')==='available'?'selected':'' ?>>🟢 Available</option>
                    <option value="busy"        <?= ($profile['availability']??'available')==='busy'?'selected':'' ?>>🟡 Busy</option>
                    <option value="unavailable" <?= ($profile['availability']??'available')==='unavailable'?'selected':'' ?>>🔴 Not Available</option>
                </select>
            </div>
        </div>
    </div>
</section>

<!-- EARNINGS -->
<section id="sec-earnings" class="sec">
    <div class="sh"><h1>Earnings</h1><span class="chip"><?= $acceptedApps ?> jobs</span></div>
    <div class="earn-grid">
        <div class="earn-card"><label>Total</label><div class="v">₹<?= number_format($totalEarnings,0) ?></div></div>
        <div class="earn-card"><label>Accepted Jobs</label><div class="v"><?= $acceptedApps ?></div></div>
        <div class="earn-card"><label>Avg/Day</label><div class="v">₹<?= number_format($avgWage,0) ?></div></div>
    </div>
    <?php if (empty($earnings)): ?><div class="es"><span class="ic">💰</span><p>No earnings yet.</p></div>
    <?php else: ?><?php foreach ($earnings as $e): ?>
    <div class="er"><div><strong style="font-size:12px;"><?= htmlspecialchars($e['job_title']) ?></strong><div style="font-size:11px;color:#64748b;margin-top:2px;">📍 <?= htmlspecialchars($e['job_location']) ?> · By <?= htmlspecialchars($e['emp_name']) ?> · <?= date('d M Y',strtotime($e['applied_at'])) ?></div></div><div class="er-amt">₹<?= number_format((float)$e['wage'],0) ?></div></div>
    <?php endforeach; ?><?php endif; ?>
</section>

<!-- PROFILE -->
<section id="sec-profile" class="sec">
    <div class="sh"><h1>My Profile</h1><span class="uid-chip"><?= $labUid ?></span></div>
    <div class="pg">
        <div class="pcard">
            <div class="av" id="avBox"><span id="avIni"><?= strtoupper(mb_substr($labName,0,1,'UTF-8')) ?></span><img id="avImg" src="" alt="" style="display:none;"><label for="picUp" class="pe">✎</label><input type="file" id="picUp" accept="image/*" hidden></div>
            <div class="p-uid"><?= $labUid ?></div><div class="p-name"><?= $labName ?></div>
            <?php if ($profile['skills']): ?><div class="p-sk">🛠 <?= htmlspecialchars($profile['skills']) ?></div><?php endif; ?>
            <div class="p-loc">📍 <?= htmlspecialchars($profile['location']??'') ?></div>
            <div class="p-st">● <?= ucfirst($profile['status']??'active') ?></div>
            <div class="p-since">Member since <?= date('d M Y',strtotime($profile['created_at']??'now')) ?></div>
            <div class="p-info"><div>📞 <span><?= htmlspecialchars($profile['phone']??'') ?></span></div><div>📋 <?= count($allApps) ?> apps · <?= $acceptedApps ?> accepted</div><div>⚡ <?= count($myJobs) ?> active jobs</div><div>💰 ₹<?= number_format($totalEarnings,0) ?> earned</div><?php if ((float)($profile['rating']??0)>0): ?><div>⭐ <span><?= number_format((float)$profile['rating'],1) ?>/5</span></div><?php endif; ?></div>
        </div>
        <div class="pfc">
            <div class="tabs"><button class="tab active" onclick="oT('tb',this)">Basic</button><button class="tab" onclick="oT('ts',this)">Skill</button><button class="tab" onclick="oT('tp2',this)">Security</button></div>
            <div id="tb" class="tp active">
                <div class="fg"><label>Full Name</label><input type="text" id="pNm" value="<?= $labName ?>"></div>
                <div class="fg-r"><div class="fg"><label>Phone</label><input type="text" id="pPh" value="<?= htmlspecialchars($profile['phone']??'') ?>" maxlength="10"></div><div class="fg"><label>Location</label><input type="text" id="pLo" value="<?= htmlspecialchars($profile['location']??'') ?>"></div></div>
                <button class="sb2" onclick="sP('basic')">💾 Save</button><div class="sm" id="sm-b"></div>
            </div>
            <div id="ts" class="tp">
                <div class="fg"><label>Primary Skill</label><select id="pSk"><?php foreach ($SKILLS as $v=>$l): ?><option value="<?= $v ?>" <?= ($profile['skills']??'')===$v?'selected':'' ?>><?= $l ?></option><?php endforeach; ?></select></div>
                <button class="sb2" onclick="sP('skill')">💾 Save Skill</button><div class="sm" id="sm-s"></div>
            </div>
            <div id="tp2" class="tp">
                <p style="font-size:12px;color:#64748b;margin-bottom:10px;">Change your login password.</p>
                <div class="fg"><label>Current Password</label><input type="password" id="pOP"></div>
                <div class="fg"><label>New Password (min 6)</label><input type="password" id="pNP"></div>
                <div class="fg"><label>Confirm</label><input type="password" id="pCP"></div>
                <button class="sb2" onclick="sPwd()">🔒 Update</button><div class="sm" id="sm-p"></div>
            </div>
        </div>
    </div>
</section>
</main>
</div>