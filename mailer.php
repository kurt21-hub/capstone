<?php
/**
 * mailer.php — MotoMaster email sender.
 *
 * Sends through SMTP (Gmail-compatible) configured in mail_config.php.
 * If SMTP is not configured or delivery fails, the message is written to
 * mail_outbox/ as a .eml file and recorded in the email_log table so no
 * email is ever silently lost (useful for local demos too).
 */
require_once __DIR__ . '/mail_config.php';
require_once __DIR__ . '/db.php';

if (!function_exists('mmEnsureEmailLogTable')) {
    function mmEnsureEmailLogTable(mysqli $mysqli): void
    {
        $mysqli->query("CREATE TABLE IF NOT EXISTS email_log (
            log_id INT AUTO_INCREMENT PRIMARY KEY,
            to_email VARCHAR(190) NOT NULL,
            subject VARCHAR(255) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'queued',
            error TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_email_log_status (status),
            INDEX idx_email_log_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
}

function mmSmtpReadReply($fp): string
{
    $reply = '';
    while (($line = fgets($fp, 515)) !== false) {
        $reply .= $line;
        // SMTP replies can span multiple lines "250-..." until "250 ..."
        if (isset($line[3]) && $line[3] === ' ') {
            break;
        }
    }
    return $reply;
}

function mmSmtpCommand($fp, string $command, int $expect, string $label): bool
{
    fwrite($fp, $command . "\r\n");
    $reply = mmSmtpReadReply($fp);
    $code = (int) substr($reply, 0, 3);
    if ($code !== $expect) {
        throw new RuntimeException("SMTP {$label} failed ({$code}): " . trim($reply));
    }
    return true;
}

/**
 * Low-level SMTP send. Throws RuntimeException on failure.
 */
function mmSmtpSend(string $to, string $subject, string $html, string $text): void
{
    if (SMTP_USER === '' || SMTP_PASS === '') {
        throw new RuntimeException('SMTP is not configured (fill SMTP_USER/SMTP_PASS in mail_config.php)');
    }

    $fromEmail = MAIL_FROM_EMAIL !== '' ? MAIL_FROM_EMAIL : SMTP_USER;
    $encryption = strtolower(SMTP_ENCRYPTION);
    $remote = ($encryption === 'ssl' ? 'ssl://' : '') . SMTP_HOST . ':' . SMTP_PORT;

    $errno = 0;
    $errstr = '';
    $fp = @fsockopen($remote, SMTP_PORT, $errno, $errstr, SMTP_TIMEOUT);
    if (!$fp) {
        throw new RuntimeException("SMTP connect failed: {$errstr} ({$errno})");
    }
    stream_set_timeout($fp, SMTP_TIMEOUT);

    try {
        $greeting = mmSmtpReadReply($fp);
        if ((int) substr($greeting, 0, 3) !== 220) {
            throw new RuntimeException('SMTP greeting failed: ' . trim($greeting));
        }

        $host = $_SERVER['SERVER_NAME'] ?? 'localhost';
        mmSmtpCommand($fp, 'EHLO ' . $host, 250, 'EHLO');

        if ($encryption === 'tls') {
            mmSmtpCommand($fp, 'STARTTLS', 220, 'STARTTLS');
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('TLS negotiation failed');
            }
            mmSmtpCommand($fp, 'EHLO ' . $host, 250, 'EHLO (TLS)');
        }

        // AUTH LOGIN
        mmSmtpCommand($fp, 'AUTH LOGIN', 334, 'AUTH LOGIN');
        mmSmtpCommand($fp, base64_encode(SMTP_USER), 334, 'AUTH user');
        mmSmtpCommand($fp, base64_encode(SMTP_PASS), 235, 'AUTH password');

        mmSmtpCommand($fp, 'MAIL FROM:<' . $fromEmail . '>', 250, 'MAIL FROM');
        mmSmtpCommand($fp, 'RCPT TO:<' . $to . '>', 250, 'RCPT TO');
        mmSmtpCommand($fp, 'DATA', 354, 'DATA');

        // Build RFC822 message (multipart/alternative: plain + html)
        $boundary = 'mm_' . bin2hex(random_bytes(8));
        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $headers = [
            'From: ' . MAIL_FROM_NAME . ' <' . $fromEmail . '>',
            'To: <' . $to . '>',
            'Subject: ' . $encodedSubject,
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
            'Date: ' . date(DATE_RFC2822),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@motomaster.local>',
        ];
        $body = '--' . $boundary . "\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text)) . "\r\n"
            . '--' . $boundary . "\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($html)) . "\r\n"
            . '--' . $boundary . "--\r\n";

        fwrite($fp, implode("\r\n", $headers) . "\r\n\r\n" . $body . "\r\n.\r\n");
        $reply = mmSmtpReadReply($fp);
        if ((int) substr($reply, 0, 3) !== 250) {
            throw new RuntimeException('Message rejected: ' . trim($reply));
        }

        mmSmtpCommand($fp, 'QUIT', 221, 'QUIT');
    } finally {
        fclose($fp);
    }
}

/**
 * Queue a copy of the email as a .eml file in mail_outbox/ (demo/audit trail).
 */
function mmWriteOutbox(string $to, string $subject, string $html, string $text, string $status): void
{
    $dir = __DIR__ . DIRECTORY_SEPARATOR . 'mail_outbox';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $file = $dir . DIRECTORY_SEPARATOR . date('Ymd_His') . '_' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $to) . '.eml';
    $fromEmail = MAIL_FROM_EMAIL !== '' ? MAIL_FROM_EMAIL : SMTP_USER;
    $content = implode("\r\n", [
        'From: ' . MAIL_FROM_NAME . ' <' . $fromEmail . '>',
        'To: ' . $to,
        'Subject: ' . $subject,
        'Date: ' . date(DATE_RFC2822),
        'MIME-Version: 1.0',
        'Content-Type: text/html; charset=UTF-8',
        '',
        $html,
    ]);
    @file_put_contents($file, $content);
}

/**
 * Send an email. Returns ['success'=>bool, 'status'=>'sent|queued|failed', 'error'=>string].
 * Never throws — callers can continue even when mail is unavailable.
 */
function mmSendEmail(string $to, string $subject, string $html, string $text = ''): array
{
    if ($text === '') {
        $text = trim(strip_tags(str_replace(['<br>', '</p>', '</div>', '</h1>'], "\n", $html)));
    }

    try {
        mmSmtpSend($to, $subject, $html, $text);
        $result = ['success' => true, 'status' => 'sent', 'error' => ''];
    } catch (Throwable $e) {
        $result = ['success' => false, 'status' => 'queued', 'error' => $e->getMessage()];
    }

    // Always keep a local copy + log row for audit/demo purposes.
    mmWriteOutbox($to, $subject, $html, $text, $result['status']);

    try {
        $mysqli = motoMasterGetDbConnection();
        mmEnsureEmailLogTable($mysqli);
        $stmt = $mysqli->prepare('INSERT INTO email_log (to_email, subject, status, error, created_at) VALUES (?, ?, ?, ?, NOW())');
        if ($stmt) {
            $stmt->bind_param('ssss', $to, $subject, $result['status'], $result['error']);
            $stmt->execute();
            $stmt->close();
        }
        $mysqli->close();
    } catch (Throwable $e) {
        // Logging must never break the request.
    }

    return $result;
}
