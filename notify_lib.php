<?php
/**
 * notify_lib.php
 * Shared helpers for real-time notifications, messaging, and activity logging.
 * Used by sse.php, registration, login, teacher comments, and cron tasks.
 */
require_once __DIR__ . '/db.php';

if (!function_exists('mmEnsureNotificationsTable')) {
    function mmEnsureNotificationsTable(mysqli $mysqli): void
    {
        $mysqli->query("CREATE TABLE IF NOT EXISTS notifications (
            notification_id INT AUTO_INCREMENT PRIMARY KEY,
            type VARCHAR(50) NOT NULL,
            title VARCHAR(255) NOT NULL,
            message TEXT NOT NULL,
            badge_text VARCHAR(50) NOT NULL DEFAULT 'Notice',
            badge_class VARCHAR(50) NOT NULL DEFAULT 'badge-info',
            icon VARCHAR(80) NOT NULL DEFAULT 'fa-solid fa-bell',
            icon_bg VARCHAR(25) NOT NULL DEFAULT 'rgba(232,34,42,0.1)',
            icon_color VARCHAR(25) NOT NULL DEFAULT '#e8222a',
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            recipient_role VARCHAR(50) NOT NULL DEFAULT 'All Admins',
            delivery_channel VARCHAR(50) NOT NULL DEFAULT 'In-App + SSE',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_notif_type (type),
            INDEX idx_notif_read (is_read),
            INDEX idx_notif_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
}

if (!function_exists('mmEnsureMessagesTable')) {
    function mmEnsureMessagesTable(mysqli $mysqli): void
    {
        $mysqli->query("CREATE TABLE IF NOT EXISTS messages (
            message_id INT AUTO_INCREMENT PRIMARY KEY,
            sender_role VARCHAR(20) NOT NULL,
            sender_id INT NOT NULL,
            sender_name VARCHAR(150) NOT NULL,
            recipient_role VARCHAR(20) NOT NULL,
            recipient_id INT NOT NULL DEFAULT 0,
            recipient_name VARCHAR(150) NULL,
            subject VARCHAR(200) NOT NULL DEFAULT '',
            message_text TEXT NOT NULL,
            category VARCHAR(20) NOT NULL DEFAULT 'message',
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            read_at DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_recipient (recipient_role, recipient_id, is_read, created_at),
            INDEX idx_sender (sender_role, sender_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
}

if (!function_exists('mmEnsureActivityLogsTable')) {
    function mmEnsureActivityLogsTable(mysqli $mysqli): void
    {
        $mysqli->query("CREATE TABLE IF NOT EXISTS activity_logs (
            log_id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NULL,
            user_type VARCHAR(20) DEFAULT 'User',
            action VARCHAR(100) NOT NULL,
            module VARCHAR(150) NULL,
            status VARCHAR(30) NULL,
            details TEXT NULL,
            ip_address VARCHAR(45) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_user_log (user_id),
            INDEX idx_created_log (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Add structured module/status columns to pre-existing tables.
        $res = $mysqli->query("SHOW COLUMNS FROM activity_logs LIKE 'module'");
        if ($res && $res->num_rows === 0) {
            $mysqli->query("ALTER TABLE activity_logs ADD COLUMN module VARCHAR(150) NULL AFTER action");
        }
        if ($res instanceof mysqli_result) { $res->free(); }
        $res = $mysqli->query("SHOW COLUMNS FROM activity_logs LIKE 'status'");
        if ($res && $res->num_rows === 0) {
            $mysqli->query("ALTER TABLE activity_logs ADD COLUMN status VARCHAR(30) NULL AFTER module");
        }
        if ($res instanceof mysqli_result) { $res->free(); }
    }
}

/**
 * Send an in-app notification to the admin notification feed (adminnotif.html).
 */
function mmNotifyAdmins(
    mysqli $mysqli,
    string $type,
    string $title,
    string $message,
    string $badgeText = 'Info',
    string $badgeClass = 'badge-green',
    string $icon = 'fa-solid fa-bell',
    string $iconBg = '#eff6ff',
    string $iconColor = '#2563eb'
): void {
    mmEnsureNotificationsTable($mysqli);
    $stmt = $mysqli->prepare(
        "INSERT INTO notifications (type, title, message, badge_text, badge_class, icon, icon_bg, icon_color, is_read, recipient_role, delivery_channel, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 'All Admins', 'In-App + SSE', NOW())"
    );
    if (!$stmt) {
        return;
    }
    $stmt->bind_param('ssssssss', $type, $title, $message, $badgeText, $badgeClass, $icon, $iconBg, $iconColor);
    $stmt->execute();
    $stmt->close();
}

/**
 * Send a direct/broadcast message to a user role (student/teacher/admin bell inbox).
 */
function mmNotifyUser(
    mysqli $mysqli,
    string $recipientRole,
    int $recipientId,
    string $recipientName,
    string $senderRole,
    int $senderId,
    string $senderName,
    string $subject,
    string $messageText,
    string $category = 'update'
): void {
    mmEnsureMessagesTable($mysqli);
    $stmt = $mysqli->prepare(
        'INSERT INTO messages (sender_role, sender_id, sender_name, recipient_role, recipient_id, recipient_name, subject, message_text, category, is_read, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, NOW())'
    );
    if (!$stmt) {
        return;
    }
    $stmt->bind_param('sississss', $senderRole, $senderId, $senderName, $recipientRole, $recipientId, $recipientName, $subject, $messageText, $category);
    $stmt->execute();
    $stmt->close();
}

/**
 * Record an entry in the audit trail.
 * $module: module/feature involved (e.g. 'Engine Module', 'Authentication').
 * $status: transaction status where applicable (e.g. 'Success', 'Completed').
 */
function mmLogActivity(
    mysqli $mysqli,
    ?int $userId,
    string $userType,
    string $action,
    string $details = '',
    ?string $module = null,
    ?string $status = null
): void {
    mmEnsureActivityLogsTable($mysqli);
    $ip = $_SERVER['REMOTE_ADDR'] ?? (php_sapi_name() === 'cli' ? '127.0.0.1' : '127.0.0.1');
    $stmt = $mysqli->prepare(
        'INSERT INTO activity_logs (user_id, user_type, action, module, status, details, ip_address, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())'
    );
    if (!$stmt) {
        return;
    }
    $stmt->bind_param('issssss', $userId, $userType, $action, $module, $status, $details, $ip);
    $stmt->execute();
    $stmt->close();
}

/**
 * Throttled admin alert for failed login attempts (max 1 per email per hour).
 */
function mmNotifyFailedLogin(mysqli $mysqli, string $roleLabel, string $email): void
{
    mmEnsureNotificationsTable($mysqli);

    $check = $mysqli->prepare(
        "SELECT COUNT(*) AS c FROM notifications
         WHERE type = 'alert' AND title = 'Failed Login Attempt'
           AND message LIKE ?
           AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)"
    );
    if ($check) {
        $like = '%' . $email . '%';
        $check->bind_param('s', $like);
        $check->execute();
        $row = $check->get_result()->fetch_assoc();
        $check->close();
        if ($row && (int) $row['c'] > 0) {
            return; // already alerted recently
        }
    }

    mmNotifyAdmins(
        $mysqli,
        'alert',
        'Failed Login Attempt',
        "Failed {$roleLabel} login attempt for {$email}.",
        'Critical',
        'badge-red',
        'fa-solid fa-triangle-exclamation',
        '#fef2f2',
        '#dc2626'
    );
}
