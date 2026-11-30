<?php
/**
 * logout.php — record the logout in the audit trail, destroy the session,
 * and return the user to the landing page.
 */
require_once __DIR__ . '/auth_session.php';
require_once __DIR__ . '/notify_lib.php';

motoMasterStartSession();

$user = motoMasterGetCurrentUserContext();
if ($user) {
    try {
        $mysqli = motoMasterGetDbConnection();
        mmLogActivity(
            $mysqli,
            (int) $user['user_id'],
            (string) $user['role'],
            'Logout',
            'User logged out of MotoMaster.',
            'Authentication',
            'Success'
        );
        $mysqli->close();
    } catch (Throwable $e) {
        // Logging must never block logout.
    }
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
}
session_destroy();

header('Location: index.html');
exit;
