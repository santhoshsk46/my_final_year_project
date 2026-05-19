<?php
/* ============================================================
   LabourConnect – contact.php  (FIXED)
   FIX: Store raw message in DB (no htmlspecialchars before INSERT)
        Escape only on OUTPUT — prevents double-encoding when admin reads it
   ============================================================ */
declare(strict_types=1);
require_once __DIR__ . '/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed.', 405);

$name    = trim($_POST['name']    ?? '');
$email   = trim($_POST['email']   ?? '');
// FIX: store raw text, NOT htmlspecialchars'd — escape on output
$message = trim($_POST['message'] ?? '');

if (mb_strlen($name) < 2 || mb_strlen($name) > 100)    jsonError('Name must be 2–100 characters.');
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 200) jsonError('Please enter a valid email address.');
if (mb_strlen($message) < 10 || mb_strlen($message) > 2000) jsonError('Message must be 10–2000 characters.');

$db   = getDB();
$stmt = $db->prepare('INSERT INTO contact_messages (name, email, message) VALUES (?, ?, ?)');
if (!$stmt) jsonError('Server error.', 500);
$stmt->bind_param('sss', $name, $email, $message);
if (!$stmt->execute()) jsonError('Could not save message. Please try again.', 500);
$stmt->close();
jsonSuccess(['message' => "Your message has been received. We'll get back to you soon."]);