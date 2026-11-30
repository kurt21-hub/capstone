<?php
/**
 * verify_email.php — email verification landing endpoint.
 * GET ?token=RAW_TOKEN  → marks the account's email as verified.
 * Renders a branded success/failure page.
 */
require_once __DIR__ . '/auth_tokens.php';
require_once __DIR__ . '/notify_lib.php';
require_once __DIR__ . '/mail_config.php';

$token = isset($_GET['token']) ? trim((string) $_GET['token']) : '';
$mysqli = motoMasterGetDbConnection();

$ok = false;
$message = 'This verification link is invalid or has expired.';
$heading = 'Verification failed';

if ($token !== '') {
    $row = mmConsumeAuthToken($mysqli, 'verify_email', $token);
    if ($row) {
        if (mmMarkEmailVerified($mysqli, $row['user_type'], (int) $row['user_id'])) {
            $ok = true;
            $heading = 'Email verified';
            $message = 'Your email address has been verified successfully. You can now sign in to MotoMaster.';
            mmLogActivity($mysqli, (int) $row['user_id'], $row['user_type'], 'Email Verified', 'Email verification completed via link.', 'Account Security', 'Verified');
        } else {
            $message = 'Verification succeeded but the account could not be updated. Please contact support.';
        }
    }
}

$mysqli->close();

$color = $ok ? '#1a7f37' : '#b91c1c';
$icon = $ok ? '&#10003;' : '&#10007;';
$loginUrl = htmlspecialchars(APP_BASE_URL ?? 'http://localhost/motomaster', ENT_QUOTES);
$homeUrl = $loginUrl . '/index.html';

?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Email Verification – MotoMaster</title>
<style>
  body { margin:0; min-height:100vh; display:flex; align-items:center; justify-content:center; background:#f3f4f6; font-family:'Segoe UI',Arial,sans-serif; }
  .card { background:#fff; border-radius:14px; box-shadow:0 10px 30px rgba(0,0,0,.08); padding:40px; max-width:440px; width:90%; text-align:center; border-top:4px solid <?= $color ?>; }
  .icon { width:64px;height:64px;border-radius:50%;background:<?= $ok ? '#e8f5ec' : '#fdecec' ?>;color:<?= $color ?>;font-size:34px;font-weight:800;line-height:64px;margin:0 auto 16px; }
  h1 { font-size:20px;color:#1a1a2e;margin:0 0 10px; }
  p { color:#4b5563;font-size:14px;line-height:1.6;margin:0 0 22px; }
  a.btn { display:inline-block;background:#2563eb;color:#fff;text-decoration:none;font-weight:700;font-size:14px;padding:11px 26px;border-radius:8px; }
  a.btn:hover { background:#1d4ed8; }
  .brand { margin-top:22px;font-size:11px;color:#9ca3af;letter-spacing:1px;text-transform:uppercase; }
</style>
</head>
<body>
  <div class="card">
    <div class="icon"><?= $icon ?></div>
    <h1><?= htmlspecialchars($heading) ?></h1>
    <p><?= htmlspecialchars($message) ?></p>
    <a class="btn" href="<?= $homeUrl ?>">Go to MotoMaster</a>
    <div class="brand">MotoMaster</div>
  </div>
</body>
</html>
