<?php
/**
 * auth_tokens.php — email verification, password reset, and temporary
 * credential tokens, plus per-user auth flags (email_verified,
 * must_change_password) and the account access guard.
 */
require_once __DIR__ . '/db.php';

/* ------------------------------------------------------------------ */
/* Schema helpers                                                      */
/* ------------------------------------------------------------------ */

if (!function_exists('mmEnsureAuthTokensTable')) {
    function mmEnsureAuthTokensTable(mysqli $mysqli): void
    {
        $mysqli->query("CREATE TABLE IF NOT EXISTS auth_tokens (
            token_id INT AUTO_INCREMENT PRIMARY KEY,
            purpose VARCHAR(30) NOT NULL,
            user_type VARCHAR(20) NOT NULL,
            user_id INT NOT NULL,
            email VARCHAR(190) NOT NULL,
            token_hash CHAR(64) NOT NULL,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_token_hash (token_hash),
            INDEX idx_token_purpose (purpose, user_type, user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
}

/**
 * Map a session role to its user table + id column.
 */
function mmUserTableForRole(string $role): ?array
{
    $map = [
        'Student' => ['table' => 'students', 'id' => 'student_id'],
        'Teacher' => ['table' => 'instructors', 'id' => 'instructor_id'],
        'Admin'   => ['table' => 'admin', 'id' => 'admin_id'],
    ];
    return $map[$role] ?? null;
}

/**
 * Ensure a user table has email_verified + must_change_password columns.
 * Existing rows are grandfathered as verified with a normal password so
 * the new rules only apply to accounts created after this change.
 */
function mmEnsureUserAuthColumns(mysqli $mysqli, string $table): void
{
    static $done = [];
    if (isset($done[$table])) {
        return;
    }
    $done[$table] = true;

    $res = $mysqli->query("SHOW COLUMNS FROM `{$table}` LIKE 'email_verified'");
    $hasVerified = $res && $res->num_rows > 0;
    if ($res instanceof mysqli_result) {
        $res->free();
    }
    if (!$hasVerified) {
        $mysqli->query("ALTER TABLE `{$table}` ADD COLUMN email_verified TINYINT(1) NOT NULL DEFAULT 0");
        // Grandfather existing accounts — they predate email verification.
        $mysqli->query("UPDATE `{$table}` SET email_verified = 1 WHERE email_verified = 0");
    }

    $res = $mysqli->query("SHOW COLUMNS FROM `{$table}` LIKE 'must_change_password'");
    $hasMust = $res && $res->num_rows > 0;
    if ($res instanceof mysqli_result) {
        $res->free();
    }
    if (!$hasMust) {
        $mysqli->query("ALTER TABLE `{$table}` ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0");
    }
}

/* ------------------------------------------------------------------ */
/* Token lifecycle                                                     */
/* ------------------------------------------------------------------ */

/**
 * Create a single-use auth token. Returns the RAW token (only the hash
 * is stored). $ttlSeconds: lifetime of the link.
 */
function mmCreateAuthToken(
    mysqli $mysqli,
    string $purpose,      // 'verify_email' | 'reset_password'
    string $userType,     // 'Student' | 'Teacher' | 'Admin'
    int $userId,
    string $email,
    int $ttlSeconds = 86400
): string {
    mmEnsureAuthTokensTable($mysqli);

    // Invalidate any previous unused tokens of the same purpose/user.
    $inv = $mysqli->prepare(
        'UPDATE auth_tokens SET used_at = NOW()
         WHERE purpose = ? AND user_type = ? AND user_id = ? AND used_at IS NULL'
    );
    if ($inv) {
        $inv->bind_param('ssi', $purpose, $userType, $userId);
        $inv->execute();
        $inv->close();
    }

    $raw = bin2hex(random_bytes(32));
    $hash = hash('sha256', $raw);

    // Compute expiry with MySQL NOW() so PHP/MySQL timezone differences
    // can never make a fresh token appear already expired.
    $ttl = (int) $ttlSeconds;
    $ins = $mysqli->prepare(
        "INSERT INTO auth_tokens (purpose, user_type, user_id, email, token_hash, expires_at, created_at)
         VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL {$ttl} SECOND), NOW())"
    );
    if ($ins) {
        $ins->bind_param('ssiss', $purpose, $userType, $userId, $email, $hash);
        $ins->execute();
        $ins->close();
    }

    return $raw;
}

/**
 * Validate a raw token. On success returns the token row and marks it used
 * (single-use). Returns null when invalid/expired/already used.
 */
function mmConsumeAuthToken(mysqli $mysqli, string $purpose, string $rawToken): ?array
{
    mmEnsureAuthTokensTable($mysqli);
    $hash = hash('sha256', trim($rawToken));

    $stmt = $mysqli->prepare(
        'SELECT token_id, user_type, user_id, email FROM auth_tokens
         WHERE purpose = ? AND token_hash = ? AND used_at IS NULL AND expires_at > NOW()
         LIMIT 1'
    );
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('ss', $purpose, $hash);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return null;
    }

    // Single-use: burn the token immediately.
    $burn = $mysqli->prepare('UPDATE auth_tokens SET used_at = NOW() WHERE token_id = ?');
    if ($burn) {
        $id = (int) $row['token_id'];
        $burn->bind_param('i', $id);
        $burn->execute();
        $burn->close();
    }

    return $row;
}

/* ------------------------------------------------------------------ */
/* Account access guard (hard block)                                   */
/* ------------------------------------------------------------------ */

/**
 * Returns a block reason string when the account may not use main features:
 *   'password_change_required' | 'email_not_verified' | null (allowed)
 */
function mmAccountBlockReason(mysqli $mysqli, string $role, int $userId): ?string
{
    $cfg = mmUserTableForRole($role);
    if (!$cfg) {
        return null;
    }
    mmEnsureUserAuthColumns($mysqli, $cfg['table']);

    $idCol = $cfg['id'];
    $sql = "SELECT email_verified, must_change_password FROM `{$cfg['table']}` WHERE `{$idCol}` = ? LIMIT 1";
    $stmt = $mysqli->prepare($sql);
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return null;
    }
    if ((int) $row['must_change_password'] === 1) {
        return 'password_change_required';
    }
    if ((int) $row['email_verified'] === 0) {
        return 'email_not_verified';
    }
    return null;
}

/**
 * Emit a JSON 403 and exit when the session account is blocked.
 * Call right after authenticating a session in inline-auth endpoints.
 */
function mmDenyIfBlocked(mysqli $mysqli): void
{
    if (empty($_SESSION['role'])) {
        return;
    }
    $role = (string) $_SESSION['role'];
    $idMap = ['Student' => 'student_id', 'Teacher' => 'teacher_id', 'Admin' => 'admin_id'];
    if (!isset($idMap[$role]) || empty($_SESSION[$idMap[$role]])) {
        return;
    }
    $reason = mmAccountBlockReason($mysqli, $role, (int) $_SESSION[$idMap[$role]]);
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

/**
 * Mark a user's email as verified.
 */
function mmMarkEmailVerified(mysqli $mysqli, string $userType, int $userId): bool
{
    $cfg = mmUserTableForRole($userType);
    if (!$cfg) {
        return false;
    }
    mmEnsureUserAuthColumns($mysqli, $cfg['table']);
    $sql = "UPDATE `{$cfg['table']}` SET email_verified = 1 WHERE `{$cfg['id']}` = ?";
    $stmt = $mysqli->prepare($sql);
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('i', $userId);
    $ok = $stmt->execute();
    $stmt->close();
    return (bool) $ok;
}

/**
 * Generate a secure temporary password (shown to admin/user once, never stored plain).
 */
function mmGenerateTempPassword(): string
{
    return 'MM-' . bin2hex(random_bytes(4)); // e.g. MM-9f3ab21c
}
