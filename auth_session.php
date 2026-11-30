<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth_tokens.php';

function motoMasterStartSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

function motoMasterJsonFail(string $message, int $statusCode = 401): void
{
    http_response_code($statusCode);
    echo json_encode(['success' => false, 'message' => $message]);
    exit;
}

function motoMasterGetCurrentUserContext(): ?array
{
    motoMasterStartSession();

    if (empty($_SESSION['role'])) {
        return null;
    }

    switch ($_SESSION['role']) {
        case 'Student':
            if (empty($_SESSION['student_id'])) {
                return null;
            }

            return [
                'role' => 'Student',
                'user_id' => (int) $_SESSION['student_id'],
                'name' => $_SESSION['student_name'] ?? '',
                'email' => $_SESSION['student_email'] ?? '',
            ];

        case 'Teacher':
            if (empty($_SESSION['teacher_id'])) {
                return null;
            }

            return [
                'role' => 'Teacher',
                'user_id' => (int) $_SESSION['teacher_id'],
                'name' => $_SESSION['teacher_name'] ?? '',
                'email' => $_SESSION['teacher_email'] ?? '',
            ];

        case 'Admin':
            if (empty($_SESSION['admin_id'])) {
                return null;
            }

            return [
                'role' => 'Admin',
                'user_id' => (int) $_SESSION['admin_id'],
                'name' => $_SESSION['admin_name'] ?? '',
                'email' => $_SESSION['admin_email'] ?? '',
            ];
    }

    return null;
}

/**
 * Hard-block accounts that must verify their email or change a temporary
 * password before using main functionalities. Emits JSON 403 and exits.
 */
function motoMasterEnforceSessionAccess(): void
{
    $user = motoMasterGetCurrentUserContext();
    if (!$user) {
        return;
    }

    $mysqli = motoMasterGetDbConnection();
    $reason = mmAccountBlockReason($mysqli, (string) $user['role'], (int) $user['user_id']);
    $mysqli->close();

    if ($reason === null) {
        return;
    }

    http_response_code(403);
    echo json_encode([
        'success' => false,
        'code' => $reason,
        'message' => $reason === 'password_change_required'
            ? 'You must change your temporary password before continuing.'
            : 'Please verify your email address before continuing.'
    ]);
    exit;
}

function motoMasterRequireAuthenticatedUser(): array
{
    $user = motoMasterGetCurrentUserContext();

    if (!$user) {
        motoMasterJsonFail('Authentication required', 401);
    }

    motoMasterEnforceSessionAccess();

    return $user;
}

function motoMasterRequireStudentId(): int
{
    motoMasterStartSession();

    if (empty($_SESSION['role']) || $_SESSION['role'] !== 'Student' || empty($_SESSION['student_id'])) {
        motoMasterJsonFail('Authentication required', 401);
    }

    motoMasterEnforceSessionAccess();

    return (int) $_SESSION['student_id'];
}

function motoMasterRequireTeacherSession(): array
{
    motoMasterStartSession();

    if (empty($_SESSION['role']) || $_SESSION['role'] !== 'Teacher') {
        motoMasterJsonFail('Authentication required', 401);
    }

    motoMasterEnforceSessionAccess();

    return $_SESSION;
}

function motoMasterRequireAdminSession(): array
{
    motoMasterStartSession();

    if (empty($_SESSION['role']) || $_SESSION['role'] !== 'Admin') {
        motoMasterJsonFail('Authentication required', 401);
    }

    motoMasterEnforceSessionAccess();

    return $_SESSION;
}

/**
 * Ensure the given user table has a profile_photo column.
 * Returns true when the column exists after the call.
 */
function motoMasterEnsureProfilePhotoColumn(mysqli $mysqli, string $table): bool
{
    $tableEscaped = $mysqli->real_escape_string($table);
    $result = $mysqli->query("SHOW COLUMNS FROM {$tableEscaped} LIKE 'profile_photo'");
    $exists = $result && $result->num_rows > 0;
    if ($result instanceof mysqli_result) {
        $result->free();
    }
    if ($exists) {
        return true;
    }
    return (bool) $mysqli->query(
        "ALTER TABLE {$tableEscaped} ADD COLUMN profile_photo VARCHAR(255) NULL DEFAULT NULL"
    );
}