<?php
header('Content-Type: application/json');
require_once __DIR__ . '/auth_session.php';
require_once __DIR__ . '/notify_lib.php';

motoMasterStartSession();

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

$input = json_decode(file_get_contents('php://input'), true);
if (!$input) {
    $input = $_POST;
}

$email = isset($input['email']) ? trim($input['email']) : '';
$password = isset($input['password']) ? $input['password'] : '';

if (!$email || !$password) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Missing email or password']);
    exit;
}

motoMasterEnsureProfilePhotoColumn($mysqli, 'instructors');
mmEnsureUserAuthColumns($mysqli, 'instructors');

$stmt = $mysqli->prepare('SELECT instructor_id, first_name, last_name, email, specialization, contact_number, password, profile_photo, email_verified, must_change_password FROM instructors WHERE email = ? LIMIT 1');
$stmt->bind_param('s', $email);
$stmt->execute();
$stmt->store_result();

if ($stmt->num_rows === 0) {
    mmNotifyFailedLogin($mysqli, 'Teacher', $email);
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Account not registered']);
    exit;
}

$stmt->bind_result($instructorId, $firstName, $lastName, $storedEmail, $specialization, $contactNumber, $hash, $profilePhoto, $emailVerified, $mustChangePassword);
$stmt->fetch();
$stmt->close();

if (password_verify($password, $hash)) {
    session_regenerate_id(true);
    $_SESSION['role'] = 'Teacher';
    $_SESSION['teacher_id'] = (int) $instructorId;
    $_SESSION['teacher_email'] = $storedEmail;
    $_SESSION['teacher_name'] = trim($firstName . ' ' . $lastName);

    mmLogActivity($mysqli, (int) $instructorId, 'Teacher', 'Login', "Successful teacher login.", 'Authentication', 'Success');

    $mustChange = (int) $mustChangePassword === 1;
    $notVerified = (int) $emailVerified === 0;

    echo json_encode([
        'success' => true,
        'message' => 'Authenticated',
        'must_change_password' => $mustChange,
        'email_verified' => !$notVerified,
        'redirect' => $mustChange ? 'changepassword.html' : ($notVerified ? 'verify_notice.html' : ''),
        'teacher' => [
            'instructor_id' => (int) $instructorId,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $storedEmail,
            'specialization' => $specialization,
            'contact_number' => $contactNumber,
            'profile_photo' => $profilePhoto ?: 'images/userprofile.jpg',
            'role' => 'Teacher'
        ]
    ]);
} else {
    mmNotifyFailedLogin($mysqli, 'Teacher', $email);
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Invalid credentials']);
}

$mysqli->close();
?>
