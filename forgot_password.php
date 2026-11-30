<?php
/**
 * forgot_password.php — secure password reset via emailed token.
 *
 * POST { action: 'request', role, email }  → emails a single-use reset link (1h expiry)
 * POST { action: 'reset',   token, password } → consumes token, sets new password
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

$action = isset($input['action']) ? trim((string) $input['action']) : '';
$role = isset($input['role']) ? trim((string) $input['role']) : '';
$email = isset($input['email']) ? trim((string) $input['email']) : '';
$token = isset($input['token']) ? trim((string) $input['token']) : '';
$password = isset($input['password']) ? (string) $input['password'] : '';

$cfg = mmUserTableForRole($role);
if (!$cfg) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid role']);
    exit;
}

$mysqli = motoMasterGetDbConnection();
mmEnsureUserAuthColumns($mysqli, $cfg['table']);
$idCol = $cfg['id'];

/* ------------------------- request reset link ------------------------- */
if ($action === 'request') {
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Please provide a valid email']);
        exit;
    }

    $stmt = $mysqli->prepare("SELECT `{$idCol}` AS uid, first_name, last_name, email FROM `{$cfg['table']}` WHERE email = ? LIMIT 1");
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // Generic response — do not reveal whether the account exists.
    $generic = ['success' => true, 'message' => 'If an account exists for that email, a password reset link has been sent.'];

    if ($user) {
        $raw = mmCreateAuthToken($mysqli, 'reset_password', $role, (int) $user['uid'], $user['email'], 3600);
        $resetUrl = APP_BASE_URL . '/reset_password.html?token=' . urlencode($raw) . '&role=' . urlencode($role);
        $name = trim($user['first_name'] . ' ' . $user['last_name']);
        $t = mmEmailResetTemplate($name, $resetUrl);
        mmSendEmail($user['email'], $t['subject'], $t['html'], $t['text']);
        mmLogActivity($mysqli, (int) $user['uid'], $role, 'Password Reset Requested', 'Password reset link emailed to ' . $user['email'] . '.', 'Security', 'Pending');
    }

    echo json_encode($generic);
    $mysqli->close();
    exit;
}

/* ------------------------- consume reset token ------------------------ */
if ($action === 'reset') {
    if ($token === '' || strlen($password) < 8) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'A valid token and a password of at least 8 characters are required.']);
        $mysqli->close();
        exit;
    }

    $row = mmConsumeAuthToken($mysqli, 'reset_password', $token);
    if (!$row || $row['user_type'] !== $role) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'This reset link is invalid, expired, or has already been used.']);
        $mysqli->close();
        exit;
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $uid = (int) $row['user_id'];
    $upd = $mysqli->prepare("UPDATE `{$cfg['table']}` SET password = ?, must_change_password = 0 WHERE `{$idCol}` = ?");
    $upd->bind_param('si', $hash, $uid);
    $ok = $upd->execute();
    $upd->close();

    if (!$ok) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Could not update password.']);
        $mysqli->close();
        exit;
    }

    mmLogActivity($mysqli, $uid, $role, 'Password Reset Completed', 'Password reset completed via emailed token.', 'Security', 'Success');

    echo json_encode(['success' => true, 'message' => 'Password updated. You can now sign in.']);
    $mysqli->close();
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'message' => 'Invalid action']);
$mysqli->close();
