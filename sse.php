<?php
/**
 * sse.php — Server-Sent Events stream for real-time notifications.
 *
 * Authenticated users receive a lightweight "update" event whenever new
 * relevant rows appear:
 *   - Admin        -> notifications table (admin broadcast feed)
 *   - Student/Teacher -> messages table (direct/broadcast inbox)
 *
 * Clients refetch their data on each event, so the UI updates without
 * any manual page refresh. The stream self-terminates after ~4.5 minutes;
 * the browser's EventSource reconnects automatically.
 */
require_once __DIR__ . '/auth_session.php';
require_once __DIR__ . '/db.php';

motoMasterStartSession();
$user = motoMasterGetCurrentUserContext();

if (!$user) {
    http_response_code(401);
    exit;
}

// Block accounts that still need email verification or a password change.
motoMasterEnforceSessionAccess();

$role = (string) $user['role'];
$userId = (int) $user['user_id'];

// Release the session lock so normal page requests are not blocked
// while this long-lived stream is open.
session_write_close();

$mysqli = motoMasterGetDbConnection();

$maxSeconds = 270;
$pollIntervalUs = 2000000; // 2 seconds
$heartbeatEvery = 8;       // ~16s

// Determine what to watch and the starting position so we only emit
// genuinely new items.
$scope = 'messages';
$lastId = 0;

if ($role === 'Admin') {
    $scope = 'notifications';
    $r = $mysqli->query('SELECT COALESCE(MAX(notification_id), 0) AS m FROM notifications');
    if ($r && ($row = $r->fetch_assoc())) {
        $lastId = (int) $row['m'];
    }
} else {
    $recipientRole = $role; // 'Student' or 'Teacher'
    $stmt = $mysqli->prepare(
        "SELECT COALESCE(MAX(message_id), 0) AS m FROM messages
         WHERE (recipient_role = ? AND (recipient_id = ? OR recipient_id = 0)) OR recipient_role = 'All'"
    );
    if ($stmt) {
        $stmt->bind_param('si', $recipientRole, $userId);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res && ($row = $res->fetch_assoc())) {
            $lastId = (int) $row['m'];
        }
        $stmt->close();
    }
}

// SSE headers — must be sent before any output.
header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('X-Accel-Buffering: no');
if (function_exists('apache_setenv')) {
    apache_setenv('no-gzip', '1');
}
ini_set('output_buffering', 'off');
ini_set('zlib.output_compression', 'off');
while (ob_get_level() > 0) {
    ob_end_clean();
}

set_time_limit(0);

$startedAt = time();
$iter = 0;

function sseEmit(string $event, array $data): void
{
    echo 'event: ' . $event . "\n";
    echo 'data: ' . json_encode($data) . "\n\n";
    flush();
}

// Initial connection confirmation.
sseEmit('ready', ['scope' => $scope, 'role' => $role]);

while (true) {
    if (connection_aborted()) {
        break;
    }
    if ((time() - $startedAt) >= $maxSeconds) {
        sseEmit('close', ['reason' => 'max_duration']);
        break;
    }

    $iter++;
    $newCount = 0;
    $unread = 0;

    if ($scope === 'notifications') {
        $stmt = $mysqli->prepare(
            'SELECT COUNT(*) AS c, COALESCE(MAX(notification_id), 0) AS m FROM notifications WHERE notification_id > ?'
        );
        if ($stmt) {
            $stmt->bind_param('i', $lastId);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res && ($row = $res->fetch_assoc())) {
                $newCount = (int) $row['c'];
                if ($newCount > 0) {
                    $lastId = (int) $row['m'];
                }
            }
            $stmt->close();
        }
        $u = $mysqli->query('SELECT COUNT(*) AS c FROM notifications WHERE is_read = 0');
        if ($u && ($row = $u->fetch_assoc())) {
            $unread = (int) $row['c'];
        }
    } else {
        $stmt = $mysqli->prepare(
            "SELECT COUNT(*) AS c, COALESCE(MAX(message_id), 0) AS m FROM messages
             WHERE message_id > ?
               AND ((recipient_role = ? AND (recipient_id = ? OR recipient_id = 0)) OR recipient_role = 'All')"
        );
        if ($stmt) {
            $stmt->bind_param('isi', $lastId, $recipientRole, $userId);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res && ($row = $res->fetch_assoc())) {
                $newCount = (int) $row['c'];
                if ($newCount > 0) {
                    $lastId = (int) $row['m'];
                }
            }
            $stmt->close();
        }
        $u = $mysqli->prepare(
            "SELECT COUNT(*) AS c FROM messages
             WHERE is_read = 0
               AND NOT (sender_role = ? AND sender_id = ?)
               AND ((recipient_role = ? AND (recipient_id = ? OR recipient_id = 0)) OR recipient_role = 'All')"
        );
        if ($u) {
            $u->bind_param('sisi', $role, $userId, $recipientRole, $userId);
            $u->execute();
            $res = $u->get_result();
            if ($res && ($row = $res->fetch_assoc())) {
                $unread = (int) $row['c'];
            }
            $u->close();
        }
    }

    if ($newCount > 0) {
        sseEmit('update', [
            'scope' => $scope,
            'role' => $role,
            'new_count' => $newCount,
            'unread_count' => $unread,
            'last_id' => $lastId,
            'ts' => time()
        ]);
    }

    if ($iter % $heartbeatEvery === 0) {
        echo ": hb\n\n";
        flush();
    }

    usleep($pollIntervalUs);
}

$mysqli->close();
exit;
