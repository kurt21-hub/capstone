<?php
/**
 * cron_notifications.php — scheduled background task for time-based notifications.
 *
 * Generates a once-per-day activity digest for admins (new registrations,
 * assessment/practice activity, students with no progress yet).
 *
 * How to schedule (choose one):
 *   - Windows Task Scheduler (daily):
 *       Program: C:\xampp\php\php.exe
 *       Arguments: C:\xampp\htdocs\motomaster\cron_notifications.php
 *   - Or hit the URL daily:
 *       http://localhost/motomaster/cron_notifications.php?key=CRON_KEY
 *
 * The web endpoint requires ?key= matching CRON_SECRET below; CLI runs
 * (Task Scheduler / cron) do not need the key.
 */

const CRON_SECRET = 'motomaster-cron-change-me';

$isCli = php_sapi_name() === 'cli';
if (!$isCli) {
    header('Content-Type: application/json');
    $key = isset($_GET['key']) ? (string) $_GET['key'] : '';
    if (!hash_equals(CRON_SECRET, $key)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Forbidden']);
        exit;
    }
}

require_once __DIR__ . '/notify_lib.php';

$mysqli = motoMasterGetDbConnection();
$results = [];

// ------------------------------------------------------------------
// Task 1: Daily admin digest — once per calendar day.
// ------------------------------------------------------------------
$already = $mysqli->query(
    "SELECT COUNT(*) AS c FROM notifications
     WHERE title = 'Daily Activity Digest' AND DATE(created_at) = CURDATE()"
);
$alreadySent = $already && (int) $already->fetch_assoc()['c'] > 0;

if (!$alreadySent) {
    mmEnsureNotificationsTable($mysqli);

    $stats = ['students_today' => 0, 'teachers_today' => 0, 'assessments_today' => 0, 'practice_today' => 0, 'students_total' => 0, 'no_progress' => 0];

    if ($r = $mysqli->query("SELECT COUNT(*) c FROM students WHERE DATE(created_at) = CURDATE()")) {
        $stats['students_today'] = (int) $r->fetch_assoc()['c'];
    }
    if ($r = $mysqli->query("SELECT COUNT(*) c FROM instructors WHERE DATE(created_at) = CURDATE()")) {
        $stats['teachers_today'] = (int) $r->fetch_assoc()['c'];
    }
    if ($r = $mysqli->query("SELECT COUNT(*) c FROM assessment WHERE DATE(date_taken) = CURDATE()")) {
        $stats['assessments_today'] = (int) $r->fetch_assoc()['c'];
    }
    if ($r = $mysqli->query("SELECT COUNT(*) c FROM simulation WHERE DATE(date_attempted) = CURDATE()")) {
        $stats['practice_today'] = (int) $r->fetch_assoc()['c'];
    }
    if ($r = $mysqli->query("SELECT COUNT(*) c FROM students")) {
        $stats['students_total'] = (int) $r->fetch_assoc()['c'];
    }
    // Students who have not started any module yet
    $np = $mysqli->query(
        "SELECT COUNT(*) c FROM students s
         WHERE NOT EXISTS (
             SELECT 1 FROM student_module_progress p
             WHERE p.student_id = s.student_id AND p.progress_percent > 0
         )"
    );
    if ($np) {
        $stats['no_progress'] = (int) $np->fetch_assoc()['c'];
    }

    $msg = sprintf(
        'Today: %d new student(s), %d new teacher(s), %d assessment(s) and %d practice attempt(s). %d/%d students have started at least one module.',
        $stats['students_today'],
        $stats['teachers_today'],
        $stats['assessments_today'],
        $stats['practice_today'],
        $stats['students_total'] - $stats['no_progress'],
        $stats['students_total']
    );

    mmNotifyAdmins(
        $mysqli,
        'system',
        'Daily Activity Digest',
        $msg,
        'Daily',
        'badge-blue',
        'fa-solid fa-chart-column',
        '#eff6ff',
        '#2563eb'
    );
    mmLogActivity($mysqli, null, 'System', 'Cron Job Run', 'Daily activity digest notification generated.', 'System', 'Success');

    $results[] = 'daily_digest_sent';
} else {
    $results[] = 'daily_digest_already_sent';
}

$mysqli->close();

$out = ['success' => true, 'ran_at' => date('Y-m-d H:i:s'), 'results' => $results];
if ($isCli) {
    echo json_encode($out, JSON_PRETTY_PRINT) . PHP_EOL;
} else {
    echo json_encode($out);
}
