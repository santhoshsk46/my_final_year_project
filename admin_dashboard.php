<?php
/* ================================================================
   LabourConnect · admin_dashboard.php  (FINAL COMPLETE)
   Sections: Dashboard · Labourers · Employers · Jobs ·
             Applications · Messages · Reports
   Changes:
   ✅ Labourers — search by LAB-0001 OR name/phone/skill
   ✅ Employers — search by EMP-0001 OR name/phone/company
   ✅ Find User module REMOVED
   ✅ Reports module — filter by job/employer/labour/date range
   ✅ ob_end_clean() before HTML to prevent double-output
   ================================================================ */
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE)
    session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict']);

require_once __DIR__ . '/db.php';

/* Auth */
if (empty($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    ob_end_clean(); header('Location: home.html'); exit;
}

$adminName = htmlspecialchars($_SESSION['user_name'] ?? 'Admin');
$db = getDB();

/* ================================================================
   AJAX — POST → JSON + exit
   ================================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $act = $_POST['action'];

    /* User status */
    if ($act === 'user_status') {
        $id = (int)($_POST['id'] ?? 0);
        $s  = $_POST['status'] ?? '';
        if (!$id || !in_array($s, ['active','suspended'], true)) jsonError('Invalid request.');
        $q = $db->prepare('UPDATE users SET status=? WHERE id=?');
        $q->bind_param('si', $s, $id); $q->execute();
        jsonSuccess(['msg' => "User #$id → $s"]);
    }

    /* User delete */
    if ($act === 'user_delete') {
        $id = (int)($_POST['id'] ?? 0);
        if (!$id) jsonError('Invalid request.');
        $q = $db->prepare('DELETE FROM users WHERE id=?');
        $q->bind_param('i', $id); $q->execute();
        jsonSuccess(['msg' => "User #$id deleted."]);
    }

    /* Job status */
    if ($act === 'job_status') {
        $id = (int)($_POST['id'] ?? 0);
        $s  = $_POST['status'] ?? '';
        if (!$id || !in_array($s, ['open','closed','cancelled'], true)) jsonError('Invalid request.');
        $q = $db->prepare('UPDATE jobs SET status=? WHERE id=?');
        $q->bind_param('si', $s, $id); $q->execute();
        jsonSuccess(['msg' => "Job #$id → $s"]);
    }

    /* Job delete */
    if ($act === 'job_delete') {
        $id = (int)($_POST['id'] ?? 0);
        if (!$id) jsonError('Invalid request.');
        $q = $db->prepare('DELETE FROM jobs WHERE id=?');
        $q->bind_param('i', $id); $q->execute();
        jsonSuccess(['msg' => "Job #$id deleted."]);
    }

    /* App status */
    if ($act === 'app_status') {
        $id = (int)($_POST['id'] ?? 0);
        $s  = $_POST['status'] ?? '';
        if (!$id || !in_array($s, ['pending','accepted','rejected'], true)) jsonError('Invalid request.');
        $q = $db->prepare('UPDATE applications SET status=? WHERE id=?');
        $q->bind_param('si', $s, $id); $q->execute();
        jsonSuccess(['msg' => "Application #$id → $s"]);
    }

    /* Message delete */
    if ($act === 'msg_delete') {
        $id = (int)($_POST['id'] ?? 0);
        if (!$id) jsonError('Invalid request.');
        $q = $db->prepare('DELETE FROM contact_messages WHERE id=?');
        $q->bind_param('i', $id); $q->execute();
        jsonSuccess(['msg' => "Message #$id deleted."]);
    }

    /* Report generation */
    if ($act === 'generate_report') {
        $type    = trim($_POST['report_type']  ?? '');
        $filter  = trim($_POST['filter_value'] ?? '');
        $from    = trim($_POST['date_from']    ?? '');
        $to      = trim($_POST['date_to']      ?? '');

        /* Build base query */
        $where = ['1=1'];
        $params = [];
        $types  = '';

        /* Date range */
        if ($from) { $where[] = 'a.applied_at >= ?'; $params[] = $from . ' 00:00:00'; $types .= 's'; }
        if ($to)   { $where[] = 'a.applied_at <= ?'; $params[] = $to   . ' 23:59:59'; $types .= 's'; }

        /* Filter by type */
        if ($type === 'job' && $filter) {
            $where[] = 'j.id = ?'; $params[] = (int)$filter; $types .= 'i';
        } elseif ($type === 'employer' && $filter) {
            $where[] = 'ue.user_id = ?'; $params[] = $filter; $types .= 's';
        } elseif ($type === 'labour' && $filter) {
            $where[] = 'ul.user_id = ?'; $params[] = $filter; $types .= 's';
        }

        $wSql = implode(' AND ', $where);
        $sql  = "SELECT a.id, a.status, a.applied_at,
                        j.id AS job_id, j.title AS job_title, j.location AS job_location,
                        j.wage AS job_wage, j.skills AS job_skills,
                        ul.user_id AS labour_uid, ul.name AS labour_name, ul.phone AS labour_phone,
                        ue.user_id AS emp_uid,    ue.name AS emp_name,    ue.phone AS emp_phone,
                        COALESCE(ue.company,'') AS emp_company
                 FROM applications a
                 JOIN jobs  j  ON j.id  = a.job_id
                 JOIN users ul ON ul.id = a.labour_id
                 JOIN users ue ON ue.id = j.employer_id
                 WHERE {$wSql}
                 ORDER BY a.applied_at DESC
                 LIMIT 500";

        $q = $db->prepare($sql);
        if ($params) {
            $q->bind_param($types, ...$params);
        }
        $q->execute();
        $rows = $q->get_result()->fetch_all(MYSQLI_ASSOC);
        $q->close();

        /* Summary stats for this report */
        $total    = count($rows);
        $accepted = count(array_filter($rows, fn($r) => $r['status'] === 'accepted'));
        $pending  = count(array_filter($rows, fn($r) => $r['status'] === 'pending'));
        $rejected = count(array_filter($rows, fn($r) => $r['status'] === 'rejected'));
        $totalWage= array_sum(array_column(array_filter($rows, fn($r)=>$r['status']==='accepted'), 'job_wage'));

        jsonSuccess([
            'rows'      => $rows,
            'summary'   => compact('total','accepted','pending','rejected','totalWage'),
        ]);
    }

    jsonError('Unknown action.', 400);
}

/* ================================================================
   PAGE RENDER
   ================================================================ */
if (ob_get_level() > 0) ob_end_clean();
header('Content-Type: text/html; charset=utf-8', true);

/* Helpers */
function qAll(string $sql): array {
    global $db; $r = $db->query($sql); return $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
}
function qCount(string $sql): int {
    global $db; $r = $db->query($sql); return $r ? (int)$r->fetch_row()[0] : 0;
}
function sBadge(string $s): string {
    $m = ['active'=>['#dcfce7','#166534'],'open'=>['#dcfce7','#166534'],'accepted'=>['#dcfce7','#166534'],
          'pending'=>['#fef3c7','#92400e'],'suspended'=>['#fee2e2','#991b1b'],
          'cancelled'=>['#f1f5f9','#475569'],'closed'=>['#f1f5f9','#475569'],'rejected'=>['#fee2e2','#991b1b']];
    [$bg,$fg] = $m[strtolower($s)] ?? ['#f1f5f9','#475569'];
    return "<span style='background:{$bg};color:{$fg};padding:3px 11px;border-radius:20px;font-size:11px;font-weight:700;display:inline-block;'>".ucfirst($s)."</span>";
}

/* Stats */
$stats = [
    'labour'   => qCount("SELECT COUNT(*) FROM users WHERE role='labour'"),
    'employer' => qCount("SELECT COUNT(*) FROM users WHERE role='employer'"),
    'suspended'=> qCount("SELECT COUNT(*) FROM users WHERE status='suspended'"),
    'jobs'     => qCount("SELECT COUNT(*) FROM jobs"),
    'open_jobs'=> qCount("SELECT COUNT(*) FROM jobs WHERE status='open'"),
    'apps'     => qCount("SELECT COUNT(*) FROM applications"),
    'accepted' => qCount("SELECT COUNT(*) FROM applications WHERE status='accepted'"),
    'pending'  => qCount("SELECT COUNT(*) FROM applications WHERE status='pending'"),
    'messages' => qCount("SELECT COUNT(*) FROM contact_messages"),
    'wr'       => qCount("SELECT COUNT(*) FROM work_requests WHERE status='pending'"),
];

/* Tables */
$labourers = qAll(
    "SELECT id, user_id, name, phone, location,
            COALESCE(skills,'') AS skills,
            COALESCE(rating,0) AS rating, status, created_at
     FROM users WHERE role='labour' ORDER BY id DESC"
);
$employers = qAll(
    "SELECT id, user_id, name, phone, location,
            COALESCE(company,'') AS company, status, created_at
     FROM users WHERE role='employer' ORDER BY id DESC"
);
$jobs = qAll(
    "SELECT j.id, j.title, j.location, j.wage, j.skills, j.status, j.created_at,
            COALESCE(j.max_workers,1) AS max_workers,
            u.name AS emp_name, u.user_id AS emp_uid,
            (SELECT COUNT(*) FROM applications a WHERE a.job_id=j.id) AS app_count,
            (SELECT COUNT(*) FROM applications a WHERE a.job_id=j.id AND a.status='accepted') AS accepted_count
     FROM jobs j JOIN users u ON u.id=j.employer_id
     ORDER BY j.id DESC"
);
$applications = qAll(
    "SELECT a.id, a.status, a.applied_at,
            j.title AS job_title, j.wage AS job_wage, j.location AS job_location,
            j.skills AS job_skills,
            ul.name AS labour_name, ul.user_id AS labour_uid, ul.phone AS labour_phone,
            ue.name AS emp_name,   ue.user_id AS emp_uid
     FROM applications a
     JOIN jobs  j  ON j.id  = a.job_id
     JOIN users ul ON ul.id = a.labour_id
     JOIN users ue ON ue.id = j.employer_id
     ORDER BY a.id DESC"
);
$messages = qAll("SELECT id,name,email,message,created_at FROM contact_messages ORDER BY id DESC");

/* For report dropdowns */
$jobList = qAll("SELECT id, title FROM jobs ORDER BY title");
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Admin Dashboard – LabourConnect</title>
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
body{font-family:'Segoe UI',system-ui,sans-serif;background:#f1f5f9;display:flex;min-height:100vh;}

/* ---- Sidebar ---- */
.sb{width:230px;min-width:230px;background:linear-gradient(180deg,#0f172a,#1e293b);padding:0;display:flex;flex-direction:column;height:100vh;position:fixed;left:0;top:0;z-index:50;}
.sb-logo{padding:22px 20px 16px;font-size:20px;font-weight:800;color:#fff;border-bottom:1px solid rgba(255,255,255,.08);}
.sb-logo span{color:#38bdf8;}
.sb-nav{flex:1;padding:12px 8px;display:flex;flex-direction:column;gap:2px;overflow-y:auto;}
.sb-sec{font-size:9px;font-weight:700;color:#475569;text-transform:uppercase;letter-spacing:1px;padding:10px 12px 4px;}
.nb{display:flex;align-items:center;gap:9px;padding:10px 12px;border:none;background:transparent;border-radius:8px;color:#94a3b8;font-size:13px;font-weight:500;cursor:pointer;text-align:left;width:100%;transition:.2s;}
.nb:hover,.nb.active{background:rgba(255,255,255,.1);color:#fff;}
.nb.active{color:#38bdf8;font-weight:700;}
.nb-badge{margin-left:auto;padding:2px 7px;border-radius:9px;font-size:10px;font-weight:700;background:#ef4444;color:#fff;}
.nb-badge.b{background:#2563eb;} .nb-badge.g{background:#22c55e;}
.sb-bottom{padding:12px 8px;border-top:1px solid rgba(255,255,255,.08);}
.nb-logout{display:flex;align-items:center;gap:9px;padding:10px 12px;border:none;background:rgba(239,68,68,.15);border-radius:8px;color:#fca5a5;font-size:13px;font-weight:600;cursor:pointer;text-align:left;width:100%;}
.nb-logout:hover{background:rgba(239,68,68,.3);}

/* ---- Main ---- */
.main-wrap{margin-left:230px;display:flex;flex-direction:column;flex:1;min-height:100vh;}
.topbar{display:flex;justify-content:space-between;align-items:center;background:#fff;padding:0 24px;height:60px;border-bottom:1px solid #e2e8f0;position:sticky;top:0;z-index:40;box-shadow:0 2px 8px rgba(0,0,0,.06);}
.topbar-title{font-size:17px;font-weight:700;color:#0f172a;}
.topbar-right{display:flex;align-items:center;gap:12px;}
.topbar-admin{font-size:13px;color:#475569;font-weight:500;}
.topbar-logout{background:#ef4444;color:#fff;border:none;padding:7px 16px;border-radius:8px;cursor:pointer;font-size:12px;font-weight:600;text-decoration:none;}
.main-content{padding:24px;flex:1;}

/* ---- Sections ---- */
.sec{display:none;} .sec.show{display:block;}
.sh{display:flex;justify-content:space-between;align-items:center;margin-bottom:18px;flex-wrap:wrap;gap:8px;}
.sh h1{font-size:20px;font-weight:700;color:#0f172a;}
.chip{background:#e2e8f0;color:#475569;padding:3px 11px;border-radius:18px;font-size:12px;font-weight:700;}

/* ---- Stat cards ---- */
.sg{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:14px;margin-bottom:24px;}
.sc{background:#fff;padding:18px 14px;border-radius:14px;box-shadow:0 4px 14px rgba(0,0,0,.07);border-left:4px solid #2563eb;}
.sc.g{border-color:#22c55e;} .sc.o{border-color:#f97316;} .sc.r{border-color:#ef4444;} .sc.y{border-color:#f59e0b;} .sc.c{border-color:#38bdf8;}
.sc label{font-size:10px;color:#64748b;font-weight:700;text-transform:uppercase;letter-spacing:.4px;display:block;margin-bottom:6px;}
.sc .v{font-size:28px;font-weight:800;color:#0f172a;} .sc .s{font-size:10px;color:#94a3b8;margin-top:2px;}

/* ---- Search / filter bar ---- */
.fbar{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;}
.fbar input,.fbar select{padding:9px 13px;border:1px solid #e2e8f0;border-radius:9px;font-size:13px;background:#fff;outline:none;}
.fbar input:focus,.fbar select:focus{border-color:#2563eb;box-shadow:0 0 0 3px rgba(37,99,235,.1);}
.fbar input{flex:1;min-width:140px;}
.cb{padding:9px 14px;background:#f1f5f9;color:#475569;border:none;border-radius:9px;font-size:12px;font-weight:600;cursor:pointer;}

/* ---- Tables ---- */
.tw{background:#fff;border-radius:14px;box-shadow:0 4px 14px rgba(0,0,0,.07);overflow:auto;}
.dt{width:100%;border-collapse:collapse;min-width:600px;}
.dt th{background:#f8fafc;padding:11px 14px;text-align:left;font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.4px;border-bottom:2px solid #e2e8f0;white-space:nowrap;}
.dt td{padding:11px 14px;border-bottom:1px solid #f1f5f9;font-size:13px;color:#374151;vertical-align:middle;}
.dt tbody tr:hover{background:#f8fafc;}
.uid{font-weight:700;font-size:11px;color:#2563eb;}
.sk{background:#eff6ff;color:#1d4ed8;padding:2px 8px;border-radius:6px;font-size:11px;font-weight:600;}

/* ---- Buttons ---- */
.btn{padding:6px 12px;border-radius:7px;border:none;cursor:pointer;font-size:11px;font-weight:600;transition:opacity .2s;}
.btn:hover{opacity:.85;}
.bs{background:#22c55e;color:#fff;} .bd{background:#ef4444;color:#fff;} .bw{background:#f59e0b;color:#fff;} .bb{background:#2563eb;color:#fff;}
.ag{display:flex;gap:5px;flex-wrap:wrap;}

/* ---- Reports ---- */
.rpt-form{background:#fff;border-radius:14px;padding:22px;box-shadow:0 4px 14px rgba(0,0,0,.07);margin-bottom:20px;}
.rpt-form h2{font-size:16px;font-weight:700;color:#0f172a;margin-bottom:16px;}
.rpt-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin-bottom:14px;}
.rpt-fg{display:flex;flex-direction:column;gap:4px;}
.rpt-fg label{font-size:11px;font-weight:700;color:#475569;text-transform:uppercase;letter-spacing:.4px;}
.rpt-fg select,.rpt-fg input{padding:9px 12px;border:1px solid #e2e8f0;border-radius:9px;font-size:13px;background:#fff;outline:none;}
.rpt-fg select:focus,.rpt-fg input:focus{border-color:#2563eb;}
.rpt-btn{padding:11px 28px;background:linear-gradient(135deg,#2563eb,#1d4ed8);color:#fff;border:none;border-radius:9px;font-size:14px;font-weight:700;cursor:pointer;}
.rpt-btn:hover{opacity:.9;}
.rpt-summary{display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:12px;margin-bottom:16px;}
.rpt-sc{background:#fff;padding:14px;border-radius:12px;box-shadow:0 3px 10px rgba(0,0,0,.07);text-align:center;border-top:3px solid #2563eb;}
.rpt-sc.g{border-color:#22c55e;} .rpt-sc.o{border-color:#f97316;} .rpt-sc.r{border-color:#ef4444;}
.rpt-sc label{font-size:10px;color:#64748b;font-weight:700;text-transform:uppercase;display:block;margin-bottom:4px;}
.rpt-sc .v{font-size:22px;font-weight:800;color:#0f172a;}
#rptResult{display:none;}
.rpt-actions{display:flex;gap:10px;margin-bottom:14px;}

/* ---- Empty ---- */
.es{text-align:center;padding:40px;color:#94a3b8;font-size:14px;}

/* ---- Toast ---- */
#toast{position:fixed;bottom:22px;right:22px;padding:13px 20px;border-radius:11px;color:#fff;font-size:13px;font-weight:500;z-index:9999;display:none;max-width:320px;box-shadow:0 10px 28px rgba(0,0,0,.22);}

/* ---- Spinner ---- */
.spin{width:13px;height:13px;border:2px solid rgba(255,255,255,.4);border-top-color:#fff;border-radius:50%;animation:spin .6s linear infinite;display:inline-block;vertical-align:middle;}
@keyframes spin{to{transform:rotate(360deg);}}

/* ---- Print ---- */
@media print{.sb,.topbar,.rpt-form,.rpt-actions,button{display:none!important;}.main-wrap{margin:0!important;}.tw{box-shadow:none;}}
@media(max-width:900px){.sb{width:200px;}.main-wrap{margin-left:200px;}}
@media(max-width:640px){.sb{display:none;}.main-wrap{margin-left:0;}}
</style>
</head>
<body>
<div id="toast"></div>

<!-- SIDEBAR -->
<aside class="sb">
    <div class="sb-logo">Labour<span>Admin</span></div>
    <div class="sb-nav">
        <div class="sb-sec">Overview</div>
        <button class="nb active" id="nb-dash"  onclick="go('dash')">📊 Dashboard</button>

        <div class="sb-sec">Manage</div>
        <button class="nb" id="nb-lab"   onclick="go('lab')">👷 Labourers
            <span class="nb-badge b"><?= $stats['labour'] ?></span>
        </button>
        <button class="nb" id="nb-emp"   onclick="go('emp')">🏢 Employers
            <span class="nb-badge b"><?= $stats['employer'] ?></span>
        </button>
        <button class="nb" id="nb-jobs"  onclick="go('jobs')">💼 Jobs
            <span class="nb-badge g"><?= $stats['open_jobs'] ?> open</span>
        </button>
        <button class="nb" id="nb-apps"  onclick="go('apps')">📋 Applications
            <?php if ($stats['pending']): ?>
            <span class="nb-badge"><?= $stats['pending'] ?></span>
            <?php endif; ?>
        </button>
        <button class="nb" id="nb-msgs"  onclick="go('msgs')">✉️ Messages
            <?php if ($stats['messages']): ?>
            <span class="nb-badge"><?= $stats['messages'] ?></span>
            <?php endif; ?>
        </button>

        <div class="sb-sec">Analytics</div>
        <button class="nb" id="nb-rpt"   onclick="go('rpt')">📈 Reports</button>
    </div>
    <div class="sb-bottom">
        <button class="nb-logout" onclick="location.href='logout.php'">🚪 Logout</button>
    </div>
</aside>

<!-- MAIN -->
<div class="main-wrap">
<div class="topbar">
    <span class="topbar-title" id="pageTitle">Dashboard Overview</span>
    <div class="topbar-right">
        <span class="topbar-admin">👤 <?= $adminName ?></span>
        <a href="logout.php" class="topbar-logout">Logout</a>
    </div>
</div>
<div class="main-content">

<!-- ================================================================
     DASHBOARD
     ================================================================ -->
<section id="s-dash" class="sec show">
    <div class="sh"><h1>Overview</h1><span class="chip"><?= date('d M Y, h:i A') ?></span></div>
    <div class="sg">
        <div class="sc g"><label>Labourers</label><div class="v"><?= $stats['labour'] ?></div><div class="s">Registered</div></div>
        <div class="sc g"><label>Employers</label><div class="v"><?= $stats['employer'] ?></div><div class="s">Registered</div></div>
        <div class="sc r"><label>Suspended</label><div class="v"><?= $stats['suspended'] ?></div><div class="s">Users</div></div>
        <div class="sc"><label>Total Jobs</label><div class="v"><?= $stats['jobs'] ?></div><div class="s"><?= $stats['open_jobs'] ?> open</div></div>
        <div class="sc o"><label>Pending Apps</label><div class="v"><?= $stats['pending'] ?></div><div class="s">Awaiting action</div></div>
        <div class="sc g"><label>Accepted Apps</label><div class="v"><?= $stats['accepted'] ?></div><div class="s">Total accepted</div></div>
        <div class="sc c"><label>Work Requests</label><div class="v"><?= $stats['wr'] ?></div><div class="s">Pending</div></div>
        <div class="sc y"><label>Messages</label><div class="v"><?= $stats['messages'] ?></div><div class="s">Contact</div></div>
    </div>

    <!-- Recent Labourers -->
    <div class="sh" style="margin-top:4px;"><h1 style="font-size:16px;">Recent Labourers</h1>
        <button onclick="go('lab')" style="background:#2563eb;color:#fff;border:none;padding:6px 14px;border-radius:16px;cursor:pointer;font-size:11px;font-weight:600;">View All →</button>
    </div>
    <?php if (!$labourers): ?>
    <div class="es">No labourers yet.</div>
    <?php else: ?>
    <div class="tw"><table class="dt">
        <thead><tr><th>Labour ID</th><th>Name</th><th>Phone</th><th>Skill</th><th>Status</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($labourers,0,5) as $u): ?>
        <tr id="dlr-<?= $u['id'] ?>">
            <td class="uid"><?= htmlspecialchars($u['user_id']) ?></td>
            <td><strong><?= htmlspecialchars($u['name']) ?></strong></td>
            <td>📞 <?= htmlspecialchars($u['phone']) ?></td>
            <td><?= $u['skills'] ? '<span class="sk">'.htmlspecialchars($u['skills']).'</span>' : '—' ?></td>
            <td id="dls-<?= $u['id'] ?>"><?= sBadge($u['status']) ?></td>
            <td class="ag">
                <?php if ($u['status']==='active'): ?>
                <button class="btn bw" onclick="uStat(<?= $u['id'] ?>,'suspended',this,'dls-<?= $u['id'] ?>')">Suspend</button>
                <?php else: ?>
                <button class="btn bs" onclick="uStat(<?= $u['id'] ?>,'active',this,'dls-<?= $u['id'] ?>')">Activate</button>
                <?php endif; ?>
                <button class="btn bd" onclick="uDel(<?= $u['id'] ?>,'dlr-<?= $u['id'] ?>')">Delete</button>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>

    <!-- Recent Employers -->
    <div class="sh" style="margin-top:22px;"><h1 style="font-size:16px;">Recent Employers</h1>
        <button onclick="go('emp')" style="background:#2563eb;color:#fff;border:none;padding:6px 14px;border-radius:16px;cursor:pointer;font-size:11px;font-weight:600;">View All →</button>
    </div>
    <?php if (!$employers): ?>
    <div class="es">No employers yet.</div>
    <?php else: ?>
    <div class="tw"><table class="dt">
        <thead><tr><th>Employer ID</th><th>Name</th><th>Company</th><th>Status</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($employers,0,5) as $u): ?>
        <tr id="der-<?= $u['id'] ?>">
            <td class="uid"><?= htmlspecialchars($u['user_id']) ?></td>
            <td><strong><?= htmlspecialchars($u['name']) ?></strong></td>
            <td><?= $u['company'] ? htmlspecialchars($u['company']) : '—' ?></td>
            <td id="des-<?= $u['id'] ?>"><?= sBadge($u['status']) ?></td>
            <td class="ag">
                <?php if ($u['status']==='active'): ?>
                <button class="btn bw" onclick="uStat(<?= $u['id'] ?>,'suspended',this,'des-<?= $u['id'] ?>')">Suspend</button>
                <?php else: ?>
                <button class="btn bs" onclick="uStat(<?= $u['id'] ?>,'active',this,'des-<?= $u['id'] ?>')">Activate</button>
                <?php endif; ?>
                <button class="btn bd" onclick="uDel(<?= $u['id'] ?>,'der-<?= $u['id'] ?>')">Delete</button>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<!-- ================================================================
     LABOURERS — search by Labour ID (LAB-0001) or name/phone/skill
     ================================================================ -->
<section id="s-lab" class="sec">
    <div class="sh"><h1>Manage Labourers</h1><span class="chip"><?= count($labourers) ?> total</span></div>

    <!-- Search bar with Labour ID field -->
    <div class="fbar">
        <input type="text" id="labUID"
               placeholder="🔍 Search by Labour ID (LAB-0001)…"
               maxlength="12"
               oninput="this.value=this.value.toUpperCase();filterLabourers()"
               style="max-width:260px;font-weight:600;">
        <input type="text" id="labQ"
               placeholder="🔍 Search by name, phone, skill, location…"
               oninput="filterLabourers()">
        <select id="labStatus" onchange="filterLabourers()">
            <option value="">All Status</option>
            <option value="active">Active</option>
            <option value="suspended">Suspended</option>
        </select>
        <button class="cb" onclick="clearLabFilter()">Clear</button>
    </div>
    <p style="font-size:11px;color:#94a3b8;margin-bottom:12px;" id="labCount"><?= count($labourers) ?> labourers shown</p>

    <?php if (!$labourers): ?>
    <div class="es">👷 No labourers registered yet.</div>
    <?php else: ?>
    <div class="tw"><table id="lt" class="dt">
        <thead><tr><th>Labour ID</th><th>Name</th><th>Phone</th><th>Location</th><th>Skill</th><th>Rating</th><th>Status</th><th>Registered</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach ($labourers as $u): ?>
        <tr id="lr-<?= $u['id'] ?>"
            data-uid="<?= strtoupper(htmlspecialchars($u['user_id'])) ?>"
            data-q="<?= strtolower(htmlspecialchars($u['name'].' '.$u['phone'].' '.($u['skills']??'').' '.$u['location'])) ?>"
            data-status="<?= $u['status'] ?>">
            <td class="uid"><?= htmlspecialchars($u['user_id']) ?></td>
            <td><strong><?= htmlspecialchars($u['name']) ?></strong></td>
            <td>📞 <?= htmlspecialchars($u['phone']) ?></td>
            <td>📍 <?= htmlspecialchars($u['location']) ?></td>
            <td><?= $u['skills'] ? '<span class="sk">'.htmlspecialchars($u['skills']).'</span>' : '—' ?></td>
            <td><?= (float)$u['rating'] > 0 ? '<span style="color:#f59e0b;">★</span> '.number_format((float)$u['rating'],1) : '—' ?></td>
            <td id="ls-<?= $u['id'] ?>"><?= sBadge($u['status']) ?></td>
            <td style="font-size:11px;"><?= date('d M Y', strtotime($u['created_at'])) ?></td>
            <td class="ag">
                <?php if ($u['status']==='active'): ?>
                <button class="btn bw" onclick="uStat(<?= $u['id'] ?>,'suspended',this,'ls-<?= $u['id'] ?>')">Suspend</button>
                <?php else: ?>
                <button class="btn bs" onclick="uStat(<?= $u['id'] ?>,'active',this,'ls-<?= $u['id'] ?>')">Activate</button>
                <?php endif; ?>
                <button class="btn bd" onclick="uDel(<?= $u['id'] ?>,'lr-<?= $u['id'] ?>')">Delete</button>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<!-- ================================================================
     EMPLOYERS — search by Employer ID (EMP-0001) or name/phone/company
     ================================================================ -->
<section id="s-emp" class="sec">
    <div class="sh"><h1>Manage Employers</h1><span class="chip"><?= count($employers) ?> total</span></div>

    <!-- Search bar with Employer ID field -->
    <div class="fbar">
        <input type="text" id="empUID"
               placeholder="🔍 Search by Employer ID (EMP-0001)…"
               maxlength="12"
               oninput="this.value=this.value.toUpperCase();filterEmployers()"
               style="max-width:260px;font-weight:600;">
        <input type="text" id="empQ"
               placeholder="🔍 Search by name, phone, company, location…"
               oninput="filterEmployers()">
        <select id="empStatus" onchange="filterEmployers()">
            <option value="">All Status</option>
            <option value="active">Active</option>
            <option value="suspended">Suspended</option>
        </select>
        <button class="cb" onclick="clearEmpFilter()">Clear</button>
    </div>
    <p style="font-size:11px;color:#94a3b8;margin-bottom:12px;" id="empCount"><?= count($employers) ?> employers shown</p>

    <?php if (!$employers): ?>
    <div class="es">🏢 No employers registered yet.</div>
    <?php else: ?>
    <div class="tw"><table id="et" class="dt">
        <thead><tr><th>Employer ID</th><th>Name</th><th>Phone</th><th>Company</th><th>Location</th><th>Status</th><th>Registered</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach ($employers as $u): ?>
        <tr id="er-<?= $u['id'] ?>"
            data-uid="<?= strtoupper(htmlspecialchars($u['user_id'])) ?>"
            data-q="<?= strtolower(htmlspecialchars($u['name'].' '.$u['phone'].' '.($u['company']??'').' '.$u['location'])) ?>"
            data-status="<?= $u['status'] ?>">
            <td class="uid"><?= htmlspecialchars($u['user_id']) ?></td>
            <td><strong><?= htmlspecialchars($u['name']) ?></strong></td>
            <td>📞 <?= htmlspecialchars($u['phone']) ?></td>
            <td><?= $u['company'] ? htmlspecialchars($u['company']) : '—' ?></td>
            <td>📍 <?= htmlspecialchars($u['location']) ?></td>
            <td id="es-<?= $u['id'] ?>"><?= sBadge($u['status']) ?></td>
            <td style="font-size:11px;"><?= date('d M Y', strtotime($u['created_at'])) ?></td>
            <td class="ag">
                <?php if ($u['status']==='active'): ?>
                <button class="btn bw" onclick="uStat(<?= $u['id'] ?>,'suspended',this,'es-<?= $u['id'] ?>')">Suspend</button>
                <?php else: ?>
                <button class="btn bs" onclick="uStat(<?= $u['id'] ?>,'active',this,'es-<?= $u['id'] ?>')">Activate</button>
                <?php endif; ?>
                <button class="btn bd" onclick="uDel(<?= $u['id'] ?>,'er-<?= $u['id'] ?>')">Delete</button>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<!-- ================================================================
     JOBS
     ================================================================ -->
<section id="s-jobs" class="sec">
    <div class="sh"><h1>Manage Job Posts</h1><span class="chip"><?= count($jobs) ?> total · <?= $stats['open_jobs'] ?> open</span></div>
    <div class="fbar">
        <input type="text" placeholder="🔍 Search by title, employer ID, location, skill…" oninput="fTbl('jt',this.value)">
        <select onchange="fTbl('jt',this.value)" style="max-width:140px;">
            <option value="">All Status</option>
            <option value="open">Open</option>
            <option value="closed">Closed</option>
            <option value="cancelled">Cancelled</option>
        </select>
    </div>
    <?php if (!$jobs): ?>
    <div class="es">💼 No jobs posted yet.</div>
    <?php else: ?>
    <div class="tw"><table id="jt" class="dt">
        <thead><tr><th>#</th><th>Title</th><th>Employer</th><th>Location</th><th>Wage</th><th>Skill</th><th>Filled/Max</th><th>Apps</th><th>Status</th><th>Posted</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach ($jobs as $j): ?>
        <tr id="jr-<?= $j['id'] ?>">
            <td style="color:#94a3b8;font-size:11px;">#<?= $j['id'] ?></td>
            <td><strong><?= htmlspecialchars($j['title']) ?></strong></td>
            <td><?= htmlspecialchars($j['emp_name']) ?><br><span class="uid"><?= htmlspecialchars($j['emp_uid']) ?></span></td>
            <td>📍 <?= htmlspecialchars($j['location']) ?></td>
            <td><strong>₹<?= number_format((float)$j['wage'],0) ?></strong></td>
            <td><?= $j['skills'] ? '<span class="sk">'.htmlspecialchars($j['skills']).'</span>' : '—' ?></td>
            <td style="text-align:center;font-weight:700;color:<?= (int)$j['accepted_count']>=(int)$j['max_workers']?'#ef4444':'#2563eb' ?>;"><?= (int)$j['accepted_count'] ?>/<?= (int)$j['max_workers'] ?></td>
            <td><?= (int)$j['app_count'] ?></td>
            <td id="js-<?= $j['id'] ?>"><?= sBadge($j['status']) ?></td>
            <td style="font-size:11px;"><?= date('d M Y', strtotime($j['created_at'])) ?></td>
            <td class="ag">
                <?php if ($j['status']==='open'): ?>
                <button class="btn bw" onclick="jStat(<?= $j['id'] ?>,'closed',this)">Close</button>
                <?php else: ?>
                <button class="btn bs" onclick="jStat(<?= $j['id'] ?>,'open',this)">Open</button>
                <?php endif; ?>
                <button class="btn bd" onclick="jDel(<?= $j['id'] ?>,'jr-<?= $j['id'] ?>')">Delete</button>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<!-- ================================================================
     APPLICATIONS
     ================================================================ -->
<section id="s-apps" class="sec">
    <div class="sh"><h1>All Applications</h1><span class="chip"><?= count($applications) ?> total · <?= $stats['pending'] ?> pending</span></div>
    <div style="display:flex;gap:6px;margin-bottom:12px;flex-wrap:wrap;">
        <button class="btn bb" onclick="fApps('all',this)">All (<?= count($applications) ?>)</button>
        <button class="btn" style="background:#fef3c7;color:#92400e;" onclick="fApps('pending',this)">Pending (<?= $stats['pending'] ?>)</button>
        <button class="btn bs" onclick="fApps('accepted',this)">Accepted (<?= $stats['accepted'] ?>)</button>
        <button class="btn bd" onclick="fApps('rejected',this)">Rejected</button>
    </div>
    <div class="fbar">
        <input type="text" placeholder="🔍 Search by job, labourer, employer, skill…" oninput="fTbl('at',this.value)">
    </div>
    <?php if (!$applications): ?>
    <div class="es">📋 No applications yet.</div>
    <?php else: ?>
    <div class="tw"><table id="at" class="dt">
        <thead><tr><th>#</th><th>Job</th><th>Labourer</th><th>Employer</th><th>Skill</th><th>Wage</th><th>Status</th><th>Applied</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach ($applications as $a): ?>
        <tr id="ar-<?= $a['id'] ?>" data-ast="<?= $a['status'] ?>">
            <td style="color:#94a3b8;font-size:11px;"><?= $a['id'] ?></td>
            <td><strong><?= htmlspecialchars($a['job_title']) ?></strong><br><small style="color:#64748b;">📍 <?= htmlspecialchars($a['job_location']) ?></small></td>
            <td><?= htmlspecialchars($a['labour_name']) ?><br><span class="uid"><?= htmlspecialchars($a['labour_uid']) ?></span><br><small>📞 <?= htmlspecialchars($a['labour_phone']) ?></small></td>
            <td><?= htmlspecialchars($a['emp_name']) ?><br><span class="uid"><?= htmlspecialchars($a['emp_uid']) ?></span></td>
            <td><?= $a['job_skills'] ? '<span class="sk">'.htmlspecialchars($a['job_skills']).'</span>' : '—' ?></td>
            <td><strong>₹<?= number_format((float)$a['job_wage'],0) ?></strong></td>
            <td id="as-<?= $a['id'] ?>"><?= sBadge($a['status']) ?></td>
            <td style="font-size:11px;"><?= date('d M Y', strtotime($a['applied_at'])) ?></td>
            <td class="ag">
                <?php if ($a['status']==='pending'): ?>
                <button class="btn bs" onclick="aStat(<?= $a['id'] ?>,'accepted',this)">Accept</button>
                <button class="btn bd" onclick="aStat(<?= $a['id'] ?>,'rejected',this)">Reject</button>
                <?php elseif ($a['status']==='accepted'): ?>
                <button class="btn bw" onclick="aStat(<?= $a['id'] ?>,'rejected',this)">Revoke</button>
                <?php else: ?>
                <button class="btn bs" onclick="aStat(<?= $a['id'] ?>,'accepted',this)">Accept</button>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<!-- ================================================================
     MESSAGES
     ================================================================ -->
<section id="s-msgs" class="sec">
    <div class="sh"><h1>Contact Messages</h1><span class="chip"><?= count($messages) ?> total</span></div>
    <?php if (!$messages): ?>
    <div class="es">✉️ No messages yet.</div>
    <?php else: ?>
    <div class="tw"><table class="dt">
        <thead><tr><th>#</th><th>Name</th><th>Email</th><th>Message</th><th>Date</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach ($messages as $m): ?>
        <tr id="mr-<?= $m['id'] ?>">
            <td style="color:#94a3b8;font-size:11px;"><?= $m['id'] ?></td>
            <td><strong><?= htmlspecialchars($m['name']) ?></strong></td>
            <td><?= htmlspecialchars($m['email']) ?></td>
            <td style="max-width:280px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="<?= htmlspecialchars($m['message']) ?>"><?= htmlspecialchars(mb_substr($m['message'],0,80,'UTF-8')) ?>…</td>
            <td style="font-size:11px;"><?= date('d M Y', strtotime($m['created_at'])) ?></td>
            <td><button class="btn bd" onclick="mDel(<?= $m['id'] ?>,'mr-<?= $m['id'] ?>')">Delete</button></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<!-- ================================================================
     REPORTS
     ================================================================ -->
<section id="s-rpt" class="sec">
    <div class="sh"><h1>Reports</h1><span class="chip">Generate custom reports</span></div>

    <div class="rpt-form">
        <h2>📊 Report Filters</h2>
        <div class="rpt-grid">
            <!-- Report Type -->
            <div class="rpt-fg">
                <label>Report Type</label>
                <select id="rptType" onchange="toggleRptFilter()">
                    <option value="all">All Applications</option>
                    <option value="job">By Job</option>
                    <option value="employer">By Employer ID</option>
                    <option value="labour">By Labour ID</option>
                    <option value="day">Today</option>
                    <option value="week">This Week</option>
                    <option value="month">This Month</option>
                    <option value="custom">Custom Date Range</option>
                </select>
            </div>

            <!-- Dynamic filter value -->
            <div class="rpt-fg" id="rptFilterBox" style="display:none;">
                <label id="rptFilterLbl">Value</label>
                <select id="rptFilterJob" style="display:none;">
                    <option value="">— Select Job —</option>
                    <?php foreach ($jobList as $jl): ?>
                    <option value="<?= $jl['id'] ?>">#<?= $jl['id'] ?> – <?= htmlspecialchars($jl['title']) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="text" id="rptFilterText" placeholder="e.g. EMP-0001 or LAB-0001" style="display:none;" oninput="this.value=this.value.toUpperCase()">
            </div>

            <!-- Date From -->
            <div class="rpt-fg" id="rptFromBox">
                <label>From Date</label>
                <input type="date" id="rptFrom">
            </div>

            <!-- Date To -->
            <div class="rpt-fg" id="rptToBox">
                <label>To Date</label>
                <input type="date" id="rptTo" value="<?= date('Y-m-d') ?>">
            </div>
        </div>
        <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
            <button class="rpt-btn" onclick="genReport()">📊 Generate Report</button>
            <button class="cb" onclick="resetReport()">Reset</button>
            <span id="rptLoading" style="display:none;font-size:13px;color:#64748b;"><span class="spin"></span> Generating…</span>
        </div>
    </div>

    <!-- Result -->
    <div id="rptResult">
        <!-- Summary cards -->
        <div class="rpt-summary" id="rptSummary"></div>
        <!-- Export buttons -->
        <div class="rpt-actions">
            <button class="btn bb" onclick="window.print()">🖨 Print Report</button>
            <button class="btn bs" onclick="exportCSV()">⬇ Export CSV</button>
        </div>
        <!-- Table -->
        <div class="tw"><table id="rptTbl" class="dt">
            <thead><tr>
                <th>App #</th><th>Labour ID</th><th>Labour Name</th><th>Phone</th>
                <th>Employer ID</th><th>Employer</th><th>Job</th><th>Skill</th>
                <th>Location</th><th>Wage/Day</th><th>Status</th><th>Applied On</th>
            </tr></thead>
            <tbody id="rptTbody"></tbody>
        </table></div>
        <p id="rptEmpty" style="display:none;text-align:center;padding:30px;color:#94a3b8;">No records found for the selected filter.</p>
    </div>
</section>

</div><!-- /main-content -->
</div><!-- /main-wrap -->

<script>
/* ================================================================
   NAVIGATION
   ================================================================ */
const TITLES = {dash:'Dashboard Overview',lab:'Manage Labourers',emp:'Manage Employers',jobs:'Manage Job Posts',apps:'All Applications',msgs:'Contact Messages',rpt:'Reports'};
function go(id) {
    document.querySelectorAll('.sec').forEach(s=>s.classList.remove('show'));
    document.querySelectorAll('.nb').forEach(b=>b.classList.remove('active'));
    document.getElementById('s-'+id)?.classList.add('show');
    document.getElementById('nb-'+id)?.classList.add('active');
    document.getElementById('pageTitle').textContent = TITLES[id] || '';
}

/* ================================================================
   HELPERS
   ================================================================ */
function api(data) {
    const fd = new FormData();
    Object.entries(data).forEach(([k,v]) => fd.append(k,v));
    return fetch('admin_dashboard.php',{method:'POST',body:fd}).then(r=>r.json());
}
function toast(msg, ok=true) {
    const t=document.getElementById('toast'); t.textContent=msg;
    t.style.background=ok?'#166534':'#991b1b'; t.style.display='block';
    clearTimeout(t._t); t._t=setTimeout(()=>t.style.display='none',3500);
}
function busy(btn,on) {
    if(on){btn._h=btn.innerHTML;btn.innerHTML='<span class="spin"></span>';btn.disabled=true;}
    else{btn.innerHTML=btn._h;btn.disabled=false;}
}
function mkBadge(s) {
    const m={active:['#dcfce7','#166534'],open:['#dcfce7','#166534'],accepted:['#dcfce7','#166534'],pending:['#fef3c7','#92400e'],suspended:['#fee2e2','#991b1b'],cancelled:['#f1f5f9','#475569'],closed:['#f1f5f9','#475569'],rejected:['#fee2e2','#991b1b']};
    const [bg,fg]=m[s]||['#f1f5f9','#475569'];
    return `<span style="background:${bg};color:${fg};padding:3px 10px;border-radius:18px;font-size:11px;font-weight:700;display:inline-block;">${s.charAt(0).toUpperCase()+s.slice(1)}</span>`;
}
function esc(s){const d=document.createElement('div');d.textContent=s??'';return d.innerHTML;}

/* Generic table keyword filter */
function fTbl(tblId, val) {
    const q = val.toLowerCase();
    document.querySelectorAll('#'+tblId+' tbody tr').forEach(r=>{
        r.style.display = r.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
}

/* ================================================================
   LABOURER FILTER — by LAB ID + keyword + status
   ================================================================ */
function filterLabourers() {
    const uid    = (document.getElementById('labUID')?.value||'').trim();
    const q      = (document.getElementById('labQ')?.value||'').toLowerCase().trim();
    const status = (document.getElementById('labStatus')?.value||'');
    let visible  = 0;
    document.querySelectorAll('#lt tbody tr').forEach(row => {
        const matchUID    = !uid    || row.dataset.uid.includes(uid);
        const matchQ      = !q      || row.dataset.q.includes(q);
        const matchStatus = !status || row.dataset.status === status;
        const show        = matchUID && matchQ && matchStatus;
        row.style.display = show ? '' : 'none';
        if (show) visible++;
    });
    const c = document.getElementById('labCount');
    if (c) c.textContent = visible + ' labourer' + (visible !== 1 ? 's' : '') + ' shown';
}
function clearLabFilter() {
    ['labUID','labQ'].forEach(i=>{const e=document.getElementById(i);if(e)e.value='';});
    document.getElementById('labStatus').value='';
    filterLabourers();
}

/* ================================================================
   EMPLOYER FILTER — by EMP ID + keyword + status
   ================================================================ */
function filterEmployers() {
    const uid    = (document.getElementById('empUID')?.value||'').trim();
    const q      = (document.getElementById('empQ')?.value||'').toLowerCase().trim();
    const status = (document.getElementById('empStatus')?.value||'');
    let visible  = 0;
    document.querySelectorAll('#et tbody tr').forEach(row => {
        const matchUID    = !uid    || row.dataset.uid.includes(uid);
        const matchQ      = !q      || row.dataset.q.includes(q);
        const matchStatus = !status || row.dataset.status === status;
        const show        = matchUID && matchQ && matchStatus;
        row.style.display = show ? '' : 'none';
        if (show) visible++;
    });
    const c = document.getElementById('empCount');
    if (c) c.textContent = visible + ' employer' + (visible !== 1 ? 's' : '') + ' shown';
}
function clearEmpFilter() {
    ['empUID','empQ'].forEach(i=>{const e=document.getElementById(i);if(e)e.value='';});
    document.getElementById('empStatus').value='';
    filterEmployers();
}

/* Applications status filter */
function fApps(status, btn) {
    document.querySelectorAll('#at tbody tr').forEach(r=>{
        r.style.display = (status==='all' || r.dataset.ast===status) ? '' : 'none';
    });
}

/* ================================================================
   USER ACTIONS
   ================================================================ */
function uStat(id, status, btn, badgeId) {
    busy(btn, true);
    api({action:'user_status', id, status}).then(d=>{
        busy(btn, false);
        if (d.success) {
            toast('✅ '+d.msg);
            document.querySelectorAll('[id$="s-'+id+'"]').forEach(c=>c.innerHTML=mkBadge(status));
            if (badgeId) document.getElementById(badgeId).innerHTML = mkBadge(status);
        } else toast('❌ '+(d.message||'Error'), false);
    }).catch(()=>{busy(btn,false);toast('❌ Network error',false);});
}
function uDel(id, rowId) {
    if (!confirm('Permanently delete this user and ALL their data?\nThis cannot be undone.')) return;
    api({action:'user_delete', id}).then(d=>{
        if (d.success) { toast('🗑 '+d.msg); document.getElementById(rowId)?.remove(); }
        else toast('❌ '+(d.message||'Error'), false);
    }).catch(()=>toast('❌ Network error', false));
}

/* ================================================================
   JOB ACTIONS
   ================================================================ */
function jStat(id, status, btn) {
    busy(btn, true);
    api({action:'job_status', id, status}).then(d=>{
        busy(btn, false);
        if (d.success) { toast('✅ '+d.msg); const c=document.getElementById('js-'+id); if(c)c.innerHTML=mkBadge(status); }
        else toast('❌ '+(d.message||'Error'), false);
    }).catch(()=>{busy(btn,false);toast('❌ Network error',false);});
}
function jDel(id, rowId) {
    if (!confirm('Delete this job and all its applications?')) return;
    api({action:'job_delete', id}).then(d=>{
        if (d.success) { toast('🗑 '+d.msg); document.getElementById(rowId)?.remove(); }
        else toast('❌ '+(d.message||'Error'), false);
    }).catch(()=>toast('❌ Network error', false));
}

/* ================================================================
   APPLICATION ACTIONS
   ================================================================ */
function aStat(id, status, btn) {
    busy(btn, true);
    api({action:'app_status', id, status}).then(d=>{
        busy(btn, false);
        if (d.success) { toast('✅ '+d.msg); const c=document.getElementById('as-'+id); if(c)c.innerHTML=mkBadge(status); }
        else toast('❌ '+(d.message||'Error'), false);
    }).catch(()=>{busy(btn,false);toast('❌ Network error',false);});
}

/* ================================================================
   MESSAGE ACTIONS
   ================================================================ */
function mDel(id, rowId) {
    if (!confirm('Delete this message?')) return;
    api({action:'msg_delete', id}).then(d=>{
        if (d.success) { toast('🗑 '+d.msg); document.getElementById(rowId)?.remove(); }
        else toast('❌ '+(d.message||'Error'), false);
    }).catch(()=>toast('❌ Network error', false));
}

/* ================================================================
   REPORTS
   ================================================================ */
let _reportRows = [];

function toggleRptFilter() {
    const type = document.getElementById('rptType').value;
    const box  = document.getElementById('rptFilterBox');
    const lbl  = document.getElementById('rptFilterLbl');
    const sel  = document.getElementById('rptFilterJob');
    const txt  = document.getElementById('rptFilterText');
    const from = document.getElementById('rptFromBox');
    const to   = document.getElementById('rptToBox');

    box.style.display  = ['job','employer','labour'].includes(type) ? '' : 'none';
    from.style.display = ['day','week','month'].includes(type) ? 'none' : '';
    to.style.display   = ['day','week','month'].includes(type) ? 'none' : '';

    if (type === 'job')      { lbl.textContent='Select Job'; sel.style.display=''; txt.style.display='none'; }
    else if (type==='employer') { lbl.textContent='Employer ID (EMP-0001)'; sel.style.display='none'; txt.style.display=''; txt.placeholder='e.g. EMP-0001'; }
    else if (type==='labour')   { lbl.textContent='Labour ID (LAB-0001)';   sel.style.display='none'; txt.style.display=''; txt.placeholder='e.g. LAB-0001'; }

    /* Auto set dates for preset ranges */
    const now = new Date();
    const fmt  = d => d.toISOString().split('T')[0];
    if (type === 'day') {
        document.getElementById('rptFrom').value = fmt(now);
        document.getElementById('rptTo').value   = fmt(now);
    } else if (type === 'week') {
        const mon = new Date(now); mon.setDate(now.getDate() - now.getDay() + 1);
        document.getElementById('rptFrom').value = fmt(mon);
        document.getElementById('rptTo').value   = fmt(now);
    } else if (type === 'month') {
        document.getElementById('rptFrom').value = fmt(new Date(now.getFullYear(), now.getMonth(), 1));
        document.getElementById('rptTo').value   = fmt(now);
    }
}

function genReport() {
    const type = document.getElementById('rptType').value;
    const from = document.getElementById('rptFrom').value;
    const to   = document.getElementById('rptTo').value;
    let filterVal = '';
    if (type === 'job')      filterVal = document.getElementById('rptFilterJob').value;
    else if (['employer','labour'].includes(type)) filterVal = document.getElementById('rptFilterText').value.trim();

    document.getElementById('rptLoading').style.display = '';
    document.getElementById('rptResult').style.display  = 'none';

    const payload = {action:'generate_report', report_type:type, filter_value:filterVal, date_from:from, date_to:to};
    if (['day','week','month'].includes(type)) { payload.date_from = from; payload.date_to = to; }

    api(payload).then(d => {
        document.getElementById('rptLoading').style.display = 'none';
        if (!d.success) { toast('❌ '+(d.message||'Error'), false); return; }

        _reportRows = d.rows;
        const s = d.summary;

        /* Summary cards */
        document.getElementById('rptSummary').innerHTML = `
            <div class="rpt-sc"><label>Total</label><div class="v">${s.total}</div></div>
            <div class="rpt-sc g"><label>Accepted</label><div class="v">${s.accepted}</div></div>
            <div class="rpt-sc" style="border-color:#f59e0b;"><label>Pending</label><div class="v">${s.pending}</div></div>
            <div class="rpt-sc r"><label>Rejected</label><div class="v">${s.rejected}</div></div>
            <div class="rpt-sc" style="border-color:#22c55e;"><label>Total Wage</label><div class="v" style="font-size:16px;">₹${parseInt(s.totalWage).toLocaleString('en-IN')}</div></div>`;

        /* Table rows */
        const tbody = document.getElementById('rptTbody');
        if (!d.rows.length) {
            tbody.innerHTML = '';
            document.getElementById('rptEmpty').style.display = 'block';
        } else {
            document.getElementById('rptEmpty').style.display = 'none';
            tbody.innerHTML = d.rows.map(r => `
                <tr>
                    <td style="color:#94a3b8;font-size:11px;">#${r.id}</td>
                    <td class="uid">${esc(r.labour_uid)}</td>
                    <td><strong>${esc(r.labour_name)}</strong></td>
                    <td>📞 ${esc(r.labour_phone)}</td>
                    <td class="uid">${esc(r.emp_uid)}</td>
                    <td>${esc(r.emp_name)}${r.emp_company?'<br><small style="color:#2563eb;">🏢 '+esc(r.emp_company)+'</small>':''}</td>
                    <td><strong>${esc(r.job_title)}</strong><br><small style="color:#64748b;">📍 ${esc(r.job_location)}</small></td>
                    <td>${r.job_skills?'<span class="sk">'+esc(r.job_skills)+'</span>':'—'}</td>
                    <td>📍 ${esc(r.job_location)}</td>
                    <td><strong>₹${parseInt(r.job_wage).toLocaleString('en-IN')}</strong></td>
                    <td>${mkBadge(r.status)}</td>
                    <td style="font-size:11px;">${new Date(r.applied_at).toLocaleDateString('en-IN',{day:'2-digit',month:'short',year:'numeric'})}</td>
                </tr>`).join('');
        }

        document.getElementById('rptResult').style.display = 'block';
        toast('✅ Report generated — '+d.rows.length+' record'+(d.rows.length!==1?'s':''), true);
    }).catch(()=>{document.getElementById('rptLoading').style.display='none';toast('❌ Network error',false);});
}

function resetReport() {
    document.getElementById('rptType').value = 'all';
    document.getElementById('rptFrom').value = '';
    document.getElementById('rptTo').value   = '<?= date('Y-m-d') ?>';
    document.getElementById('rptResult').style.display = 'none';
    document.getElementById('rptFilterBox').style.display = 'none';
    document.getElementById('rptFromBox').style.display  = '';
    document.getElementById('rptToBox').style.display    = '';
    _reportRows = [];
}

function exportCSV() {
    if (!_reportRows.length) { toast('No data to export.', false); return; }
    const headers = ['App#','Labour ID','Labour Name','Phone','Employer ID','Employer','Company','Job Title','Skill','Location','Wage','Status','Applied On'];
    const rows = _reportRows.map(r => [
        r.id, r.labour_uid, r.labour_name, r.labour_phone,
        r.emp_uid, r.emp_name, r.emp_company||'',
        r.job_title, r.job_skills||'', r.job_location,
        r.job_wage, r.status,
        new Date(r.applied_at).toLocaleDateString('en-IN')
    ].map(v => '"'+String(v).replace(/"/g,'""')+'"').join(','));
    const csv = [headers.join(','), ...rows].join('\r\n');
    const a = document.createElement('a');
    a.href = 'data:text/csv;charset=utf-8,' + encodeURIComponent(csv);
    a.download = 'labourconnect_report_<?= date('Ymd') ?>.csv';
    a.click();
    toast('✅ CSV downloaded!');
}

/* Init date */
document.getElementById('rptTo').value = '<?= date('Y-m-d') ?>';
</script>
</body>
</html>