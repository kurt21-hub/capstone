<?php
header('Content-Type: application/json');
require_once __DIR__ . '/notify_lib.php';
require_once __DIR__ . '/auth_tokens.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/email_templates.php';
require_once __DIR__ . '/mail_config.php';

$dbHost = '127.0.0.1';
$dbUser = 'root';
$dbPass = '';
$dbName = 'motomaster';

$mysqli = new mysqli($dbHost, $dbUser, $dbPass, $dbName);
if ($mysqli->connect_errno) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database connection failed']);
    exit;
}

// GET ?action=sections -> sections that already have registered students
// or are assigned to teachers
if (isset($_GET['action']) && $_GET['action'] === 'sections') {
    $sectionSet = [];
    $res = $mysqli->query("SELECT DISTINCT section FROM students WHERE section <> ''");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $sectionSet[$row['section']] = true;
        }
        $res->free();
    }
    $res2 = $mysqli->query("SELECT assigned_sections FROM instructors WHERE assigned_sections IS NOT NULL AND assigned_sections <> ''");
    if ($res2) {
        while ($row = $res2->fetch_assoc()) {
            foreach (explode(',', $row['assigned_sections']) as $sec) {
                $sec = strtoupper(trim($sec));
                if (preg_match('/^[A-Z]$/', $sec)) {
                    $sectionSet[$sec] = true;
                }
            }
        }
        $res2->free();
    }
    $sections = array_keys($sectionSet);
    sort($sections);
    echo json_encode(['success' => true, 'sections' => $sections]);
    $mysqli->close();
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
if (!$input) {
    $input = $_POST;
}

$first = isset($input['first_name']) ? trim($input['first_name']) : '';
$last = isset($input['last_name']) ? trim($input['last_name']) : '';
$email = isset($input['email']) ? trim($input['email']) : '';
$section = isset($input['section']) ? trim($input['section']) : '';
$password = isset($input['password']) ? $input['password'] : '';

if (!$first || !$last || !$email || !$password) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Missing required fields']);
    exit;
}

if (strlen($email) > 150) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Email is too long']);
    exit;
}

if (strlen($first) > 50 || strlen($last) > 50) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Name is too long (max 50 characters)']);
    exit;
}

if ($section === '' || !preg_match('/^[A-Za-z]$/', $section)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Section must be a single letter (A-Z)']);
    exit;
}
$section = strtoupper($section);

/**
 * Ensure students table exists and supports new registrations.
 */
function ensureStudentsSchema(mysqli $mysqli): void
{
    $tableRes = $mysqli->query("SHOW TABLES LIKE 'students'");
    if (!$tableRes || $tableRes->num_rows === 0) {
        $mysqli->query(
            "CREATE TABLE students (
                student_id INT(11) NOT NULL AUTO_INCREMENT,
                first_name VARCHAR(50) NOT NULL,
                last_name VARCHAR(50) NOT NULL,
                email VARCHAR(150) NOT NULL,
                password VARCHAR(255) NOT NULL,
                section VARCHAR(50) NOT NULL DEFAULT '',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (student_id),
                UNIQUE KEY email (email)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        return;
    }
    if ($tableRes) {
        $tableRes->free();
    }

    $mysqli->query('ALTER TABLE students MODIFY email VARCHAR(150) NOT NULL');
    $mysqli->query("ALTER TABLE students MODIFY section VARCHAR(50) NOT NULL DEFAULT ''");
    $mysqli->query('ALTER TABLE students MODIFY password VARCHAR(255) NOT NULL');

    $colRes = $mysqli->query("SHOW COLUMNS FROM students LIKE 'student_id'");
    if ($colRes && ($col = $colRes->fetch_assoc())) {
        $extra = strtolower($col['Extra'] ?? '');
        if (strpos($extra, 'auto_increment') === false) {
            $mysqli->query('ALTER TABLE students MODIFY student_id INT(11) NOT NULL AUTO_INCREMENT');
        }
        $colRes->free();
    }
}

function nextStudentId(mysqli $mysqli): int
{
    $res = $mysqli->query('SELECT COALESCE(MAX(student_id), 0) + 1 AS next_id FROM students');
    if (!$res) {
        return 1;
    }
    $row = $res->fetch_assoc();
    $res->free();
    return (int) ($row['next_id'] ?? 1);
}

try {
    ensureStudentsSchema($mysqli);
    mmEnsureUserAuthColumns($mysqli, 'students');
} catch (mysqli_sql_exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Could not prepare students table']);
    $mysqli->close();
    exit;
}

$stmt = $mysqli->prepare('SELECT student_id FROM students WHERE email = ? LIMIT 1');
$stmt->bind_param('s', $email);
$stmt->execute();
$stmt->store_result();
if ($stmt->num_rows > 0) {
    http_response_code(409);
    echo json_encode(['success' => false, 'message' => 'Email already registered']);
    $stmt->close();
    $mysqli->close();
    exit;
}
$stmt->close();

$hash = password_hash($password, PASSWORD_DEFAULT);
$studentId = null;
$registered = false;

$ins = $mysqli->prepare(
    'INSERT INTO students (first_name, last_name, email, password, section) VALUES (?, ?, ?, ?, ?)'
);
if ($ins) {
    $ins->bind_param('sssss', $first, $last, $email, $hash, $section);
    try {
        $registered = $ins->execute();
        if ($registered) {
            $studentId = (int) $mysqli->insert_id;
        }
    } catch (mysqli_sql_exception $e) {
        $registered = false;
    }
    $ins->close();
}

if (!$registered) {
    $studentId = nextStudentId($mysqli);
    $ins2 = $mysqli->prepare(
        'INSERT INTO students (student_id, first_name, last_name, email, password, section) VALUES (?, ?, ?, ?, ?, ?)'
    );
    if (!$ins2) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Failed to register']);
        $mysqli->close();
        exit;
    }
    $ins2->bind_param('isssss', $studentId, $first, $last, $email, $hash, $section);
    try {
        $registered = $ins2->execute();
    } catch (mysqli_sql_exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Failed to register: ' . $e->getMessage()]);
        $ins2->close();
        $mysqli->close();
        exit;
    }
    $ins2->close();
}

if (!$registered || !$studentId) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to register']);
    $mysqli->close();
    exit;
}

// Notify admins in real time and record the registration in the audit trail.
$fullName = trim($first . ' ' . $last);
mmNotifyAdmins(
    $mysqli,
    'student',
    'New Student Registration',
    "$fullName ($email) registered as a student" . ($section ? " in Section $section" : '') . '.',
    'New',
    'badge-blue',
    'fa-solid fa-user-plus',
    '#eff6ff',
    '#2563eb'
);
mmLogActivity($mysqli, $studentId, 'Student', 'Account Registered', "Student $fullName ($email) self-registered.", 'Accounts', 'Pending Verification');

// Send email verification link (24h expiry, single use).
$token = mmCreateAuthToken($mysqli, 'verify_email', 'Student', $studentId, $email, 86400);
$verifyUrl = APP_BASE_URL . '/verify_email.php?token=' . urlencode($token);
$t = mmEmailVerifyTemplate($fullName, $verifyUrl);
$emailResult = mmSendEmail($email, $t['subject'], $t['html'], $t['text']);

echo json_encode([
    'success' => true,
    'message' => 'Registered',
    'student' => [
        'student_id' => $studentId,
        'first_name' => $first,
        'last_name' => $last,
        'email' => $email,
        'section' => $section,
        'role' => 'Student',
    ],
    'email_verified' => false,
    'verification_email_sent' => $emailResult['status'] === 'sent',
]);

$mysqli->close();
