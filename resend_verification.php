<?php
/**
 * resend_verification.php — resend the email-verification link.
 * POST JSON { role: 'Student'|'Teacher'|'Admin', email: '...' }
 */
header('Content-Type: application/json');
require_once __DIR__ . '/auth_tokens.php';
require_once __DIR__ . '/notify_lib.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/email_templates.php';
require_once __DIR__ . '/mail_config.php';

$input = json_decode(file_get_contents('php://input'), true);
if (!$input) {
    $input = $_POST;
}

$role = isset($input['role']) ? trim((string) $input['role']) : '';
$email = isset($input['email']) ? trim((string) $input['email']) : '';

$cfg = mmUserTableForRole($role);
if (!$cfg || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
    exit;
}

$mysqli = motoMasterGetDbConnection();
mmEnsureUserAuthColumns($mysqli, $cfg['table']);

$idCol = $cfg['id'];
$stmt = $mysqli->prepare("SELECT `{$idCol}` AS uid, first_name, last_name, email, email_verified FROM `{$cfg['table']}` WHERE email = ? LIMIT 1");
$stmt->bind_param('s', $email);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

// Generic response — do not reveal whether the account exists.
if (!$user) {
    echo json_encode(['success' => true, 'message' => 'If an unverified account exists for that email, a new verification link has been sent.']);
    $mysqli->close();
    exit;
}

if ((int) $user['email_verified'] === 1) {
    echo json_encode(['success' => true, 'message' => 'This email is already verified. You can sign in.']);
    $mysqli->close();
    exit;
}

$token = mmCreateAuthToken($mysqli, 'verify_email', $role, (int) $user['uid'], $user['email'], 86400);
$verifyUrl = APP_BASE_URL . '/verify_email.php?token=' . urlencode($token);
$name = trim($user['first_name'] . ' ' . $user['last_name']);

$t = mmEmailVerifyTemplate($name, $verifyUrl);
mmSendEmail($user['email'], $t['subject'], $t['html'], $t['text']);

$mysqli->close();
echo json_encode(['success' => true, 'message' => 'Verification email sent. Please check your inbox (and spam folder).']);
