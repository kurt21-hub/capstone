<?php
/**
 * change_password.php — password change for authenticated users.
 * Required for accounts flagged must_change_password (admin-issued temp
 * passwords); also usable for voluntary changes.
 *
 * POST JSON { current_password, new_password }
 */
header('Content-Type: application/json');
require_once __DIR__ . '/auth_session.php';
require_once __DIR__ . '/notify_lib.php';
require_once __DIR__ . '/auth_tokens.php';

motoMasterStartSession();
$user = motoMasterGetCurrentUserContext();
if (!$user) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Authentication required']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
if (!$input) {
    $input = $_POST;
}
$current = isset($input['current_password']) ? (string) $input['current_password'] : '';
$new = isset($input['new_password']) ? (string) $input['new_password'] : '';

if ($current === '' || strlen($new) < 8) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Current password required; new password must be at least 8 characters.']);
    exit;
}

$mysqli = motoMasterGetDbConnection();
$cfg = mmUserTableForRole($user['role']);
if (!$cfg) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Unsupported role']);
    exit;
}
mmEnsureUserAuthColumns($mysqli, $cfg['table']);

$idCol = $cfg['id'];
$stmt = $mysqli->prepare("SELECT password, must_change_password FROM `{$cfg['table']}` WHERE `{$idCol}` = ? LIMIT 1");
$stmt->bind_param('i', $user['user_id']);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$row || !password_verify($current, $row['password'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Current password is incorrect.']);
    $mysqli->close();
    exit;
}

$hash = password_hash($new, PASSWORD_DEFAULT);
$upd = $mysqli->prepare("UPDATE `{$cfg['table']}` SET password = ?, must_change_password = 0 WHERE `{$idCol}` = ?");
$upd->bind_param('si', $hash, $user['user_id']);
$ok = $upd->execute();
$upd->close();

if (!$ok) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to update password.']);
    $mysqli->close();
    exit;
}

mmLogActivity($mysqli, (int) $user['user_id'], $user['role'], 'Password Changed', 'User changed their password' . ((int) ($row['must_change_password'] ?? 0) ? ' (temporary password reset)' : '') . '.', 'Security', 'Success');

$mysqli->close();
echo json_encode(['success' => true, 'message' => 'Password updated successfully.']);
