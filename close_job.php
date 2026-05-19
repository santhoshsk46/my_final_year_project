<?php
declare(strict_types=1);
define('_HTML_PAGE_', true);
require_once __DIR__ . '/config.php';
requireRole('employer');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('dashboard_employer.php');

$jobId = (int)($_POST['job_id'] ?? 0);
$db    = getDB();
$uid   = getUserId();

$s = $db->prepare('UPDATE jobs SET status="closed" WHERE id=? AND employer_id=?');
$s->bind_param('ii', $jobId, $uid);
$s->execute();
$s->close(); $db->close();
$_SESSION['flash'] = ['type'=>'success','message'=>'Job closed.'];
redirect('dashboard_employer.php');