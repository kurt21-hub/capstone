<?php
/**
 * email_templates.php — branded HTML email templates for MotoMaster.
 * All templates share the official logo, color scheme, and responsive layout.
 */

if (!defined('APP_BASE_URL')) {
    require_once __DIR__ . '/mail_config.php';
}

function mmEmailLayout(string $heading, string $bodyHtml, string $footerNote = ''): string
{
    $logoUrl = APP_BASE_URL . '/images/finalogo.png';
    $year = date('Y');
    $footer = $footerNote !== '' ? $footerNote : 'This is an automated message from MotoMaster. Please do not reply to this email.';

    return '<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>
<body style="margin:0;padding:0;background:#f3f4f6;font-family:\'Segoe UI\',Arial,sans-serif;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f4f6;padding:24px 0;">
    <tr><td align="center">
      <table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #e5e7eb;">
        <!-- Header -->
        <tr>
          <td style="background:#1a1a2e;padding:22px 28px;">
            <table role="presentation" cellpadding="0" cellspacing="0"><tr>
              <td style="padding-right:12px;vertical-align:middle;">
                <img src="' . htmlspecialchars($logoUrl) . '" alt="MotoMaster" height="34" style="display:block;border:0;">
              </td>
              <td style="vertical-align:middle;">
                <div style="color:#ffffff;font-size:20px;font-weight:800;letter-spacing:0.5px;">MotoMaster</div>
                <div style="color:#9ca3af;font-size:11px;letter-spacing:1px;text-transform:uppercase;">Automotive Training Platform</div>
              </td>
            </tr></table>
          </td>
        </tr>
        <!-- Accent bar -->
        <tr><td style="height:4px;background:linear-gradient(90deg,#2563eb,#06b6d4);"></td></tr>
        <!-- Body -->
        <tr>
          <td style="padding:28px;">
            <h1 style="margin:0 0 14px;font-size:20px;color:#1a1a2e;">' . htmlspecialchars($heading) . '</h1>
            <div style="font-size:14px;line-height:1.7;color:#374151;">' . $bodyHtml . '</div>
          </td>
        </tr>
        <!-- Footer -->
        <tr>
          <td style="padding:16px 28px;background:#f9fafb;border-top:1px solid #e5e7eb;">
            <p style="margin:0;font-size:11px;color:#9ca3af;line-height:1.6;">' . htmlspecialchars($footer) . '<br>&copy; ' . $year . ' MotoMaster. All rights reserved.</p>
          </td>
        </tr>
      </table>
    </td></tr>
  </table>
</body>
</html>';
}

function mmEmailButton(string $url, string $label): string
{
    return '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:20px 0;"><tr>
      <td style="background:#2563eb;border-radius:8px;">
        <a href="' . htmlspecialchars($url) . '" style="display:inline-block;padding:12px 28px;color:#ffffff;font-size:14px;font-weight:700;text-decoration:none;">' . htmlspecialchars($label) . '</a>
      </td>
    </tr></table>';
}

function mmEmailVerifyTemplate(string $name, string $verifyUrl): array
{
    $first = trim(explode(' ', trim($name))[0] ?: 'there');
    $body = '<p>Hi <strong>' . htmlspecialchars($first) . '</strong>,</p>
      <p>Thanks for registering with <strong>MotoMaster</strong>! Please verify your email address to activate your account and unlock all features.</p>'
      . mmEmailButton($verifyUrl, 'Verify My Email')
      . '<p style="font-size:12px;color:#6b7280;">This link expires in 24 hours. If you did not create this account, you can ignore this email.</p>';

    return [
        'subject' => 'Verify your MotoMaster account',
        'html' => mmEmailLayout('Verify your email address', $body),
        'text' => "Hi $first,\n\nPlease verify your MotoMaster account using this link (expires in 24 hours):\n$verifyUrl\n\nIf you did not create this account, ignore this email."
    ];
}

function mmEmailTempPasswordTemplate(string $name, string $email, string $tempPassword, string $loginUrl): array
{
    $first = trim(explode(' ', trim($name))[0] ?: 'there');
    $body = '<p>Hi <strong>' . htmlspecialchars($first) . '</strong>,</p>
      <p>An administrator has created a <strong>MotoMaster</strong> account for you. Here are your temporary login credentials:</p>
      <table role="presentation" cellpadding="0" cellspacing="0" style="margin:16px 0;background:#f9fafb;border:1px solid #e5e7eb;border-radius:8px;">
        <tr><td style="padding:10px 16px;font-size:12px;color:#6b7280;width:110px;">Email</td><td style="padding:10px 16px;font-size:14px;color:#1a1a2e;font-weight:700;">' . htmlspecialchars($email) . '</td></tr>
        <tr><td style="padding:10px 16px;font-size:12px;color:#6b7280;">Temporary Password</td><td style="padding:10px 16px;font-size:16px;color:#1a1a2e;font-weight:800;letter-spacing:1px;">' . htmlspecialchars($tempPassword) . '</td></tr>
      </table>'
      . '<p><strong>Important:</strong> you will be required to change this temporary password the first time you log in.</p>'
      . mmEmailButton($loginUrl, 'Sign In to MotoMaster')
      . '<p style="font-size:12px;color:#6b7280;">If you did not expect this account, please contact your administrator.</p>';

    return [
        'subject' => 'Your MotoMaster account credentials',
        'html' => mmEmailLayout('Your account has been created', $body),
        'text' => "Hi $first,\n\nAn administrator created a MotoMaster account for you.\nSign in at: $loginUrl\nYou will be asked to change your temporary password on first login.\n\nIf you did not expect this, contact your administrator."
    ];
}

function mmEmailResetTemplate(string $name, string $resetUrl): array
{
    $first = trim(explode(' ', trim($name))[0] ?: 'there');
    $body = '<p>Hi <strong>' . htmlspecialchars($first) . '</strong>,</p>
      <p>We received a request to reset your <strong>MotoMaster</strong> password. Click the button below to choose a new password.</p>'
      . mmEmailButton($resetUrl, 'Reset My Password')
      . '<p style="font-size:12px;color:#6b7280;">This link expires in 1 hour and can only be used once. If you did not request a reset, you can ignore this email — your password stays unchanged.</p>';

    return [
        'subject' => 'Reset your MotoMaster password',
        'html' => mmEmailLayout('Password reset request', $body),
        'text' => "Hi $first,\n\nReset your MotoMaster password here (link expires in 1 hour, single use):\n$resetUrl\n\nIf you did not request this, ignore this email."
    ];
}
