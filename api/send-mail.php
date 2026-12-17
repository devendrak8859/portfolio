<?php
/**
 * Contact endpoint for Apache/PHP (XAMPP and similar).
 * Vercel continues to use api/send.js at /api/send.
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

function respond(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body);
    exit;
}

function clean_line(string $value, int $max): string
{
    $value = preg_replace("/[\r\n]+/", ' ', $value) ?? '';
    $value = trim($value);
    return mb_substr($value, 0, $max);
}

function load_env(string $path): array
{
    if (!is_file($path)) {
        return [];
    }
    $env = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $pos = strpos($line, '=');
        if ($pos === false) {
            continue;
        }
        $key = trim(substr($line, 0, $pos));
        $value = trim(substr($line, $pos + 1));
        if (strlen($value) >= 2) {
            $quote = $value[0];
            if (($quote === '"' || $quote === "'") && str_ends_with($value, $quote)) {
                $value = substr($value, 1, -1);
            }
        }
        $env[$key] = $value;
    }
    return $env;
}

function encode_header(string $value): string
{
    if (preg_match('/[^\x20-\x7E]/', $value)) {
        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }
    return $value;
}

function smtp_read($fp): string
{
    $response = '';
    while (($line = fgets($fp, 515)) !== false) {
        $response .= $line;
        if (isset($line[3]) && $line[3] === ' ') {
            break;
        }
    }
    if ($response === '') {
        throw new RuntimeException('SMTP connection closed');
    }
    return $response;
}

function smtp_expect($fp, array $codes): string
{
    $response = smtp_read($fp);
    $code = (int) substr($response, 0, 3);
    if (!in_array($code, $codes, true)) {
        throw new RuntimeException('SMTP ' . trim($response));
    }
    return $response;
}

function smtp_cmd($fp, string $command, array $codes): string
{
    fwrite($fp, $command . "\r\n");
    return smtp_expect($fp, $codes);
}

function send_via_gmail(string $user, string $password, string $fromName, string $to, string $replyName, string $replyEmail, string $subject, string $text, string $html): void
{
    $cafile = ini_get('openssl.cafile') ?: 'C:/xampp/apache/bin/curl-ca-bundle.crt';
    $context = stream_context_create([
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'cafile' => $cafile,
        ],
    ]);

    $errno = 0;
    $errstr = '';
    $fp = stream_socket_client('tcp://smtp.gmail.com:587', $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $context);
    if (!$fp) {
        throw new RuntimeException('Could not connect to Gmail SMTP');
    }
    stream_set_timeout($fp, 20);

    try {
        smtp_expect($fp, [220]);
        smtp_cmd($fp, 'EHLO localhost', [250]);
        smtp_cmd($fp, 'STARTTLS', [220]);

        $crypto = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
        if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
            $crypto |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
        }
        if (!stream_socket_enable_crypto($fp, true, $crypto)) {
            throw new RuntimeException('STARTTLS failed');
        }

        smtp_cmd($fp, 'EHLO localhost', [250]);
        smtp_cmd($fp, 'AUTH LOGIN', [334]);
        smtp_cmd($fp, base64_encode($user), [334]);
        smtp_cmd($fp, base64_encode($password), [235]);
        smtp_cmd($fp, 'MAIL FROM:<' . $user . '>', [250]);
        smtp_cmd($fp, 'RCPT TO:<' . $to . '>', [250]);
        smtp_cmd($fp, 'DATA', [354]);

        $boundary = 'bnd_' . bin2hex(random_bytes(8));
        $headers = [
            'From: ' . encode_header($fromName) . ' <' . $user . '>',
            'To: <' . $to . '>',
            'Reply-To: ' . encode_header($replyName) . ' <' . $replyEmail . '>',
            'Subject: ' . encode_header($subject),
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];
        $body = implode("\r\n", $headers) . "\r\n\r\n";
        $body .= '--' . $boundary . "\r\n";
        $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $body .= chunk_split(base64_encode($text)) . "\r\n";
        $body .= '--' . $boundary . "\r\n";
        $body .= "Content-Type: text/html; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $body .= chunk_split(base64_encode($html)) . "\r\n";
        $body .= '--' . $boundary . "--\r\n";
        $body = preg_replace('/^\./m', '..', $body) ?? $body;

        fwrite($fp, $body . "\r\n.\r\n");
        smtp_expect($fp, [250]);
        smtp_cmd($fp, 'QUIT', [221]);
    } finally {
        fclose($fp);
    }
}

$raw = file_get_contents('php://input') ?: '';
$data = json_decode($raw, true);
if (!is_array($data)) {
    $data = $_POST;
}

if (!empty($data['website'])) {
    respond(200, ['ok' => true]);
}

$name = clean_line((string) ($data['name'] ?? ''), 100);
$email = clean_line((string) ($data['email'] ?? ''), 200);
$subject = clean_line((string) ($data['subject'] ?? ''), 200);
$message = trim((string) ($data['message'] ?? ''));
$message = mb_substr($message, 0, 5000);

if (mb_strlen($name) < 2) {
    respond(400, ['error' => 'Please enter your name (at least 2 characters).']);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    respond(400, ['error' => 'Please enter a valid email address.']);
}
if (mb_strlen($subject) < 3) {
    respond(400, ['error' => 'Please enter a subject (at least 3 characters).']);
}
if (mb_strlen($message) < 10) {
    respond(400, ['error' => 'Please enter a message (at least 10 characters).']);
}

$env = load_env(dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env');
$gmailUser = $env['GMAIL_USER'] ?? '';
$gmailPass = str_replace(' ', '', $env['GMAIL_APP_PASSWORD'] ?? '');
$to = $env['CONTACT_TO_EMAIL'] ?? 'dk383594@gmail.com';
$fromName = $env['FROM_NAME'] ?? 'Portfolio Contact Form';

if ($gmailUser === '' || $gmailPass === '' || !filter_var($gmailUser, FILTER_VALIDATE_EMAIL) || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
    respond(500, ['error' => 'Email service is not configured.']);
}

$safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
$safeEmail = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
$safeSubject = htmlspecialchars($subject, ENT_QUOTES, 'UTF-8');
$safeMessage = nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));

$text = "Name: {$name}\nEmail: {$email}\nSubject: {$subject}\n\nMessage:\n{$message}";
$html = '<div style="font-family:Arial,sans-serif;max-width:600px;">'
    . '<h2 style="color:#8b5cf6;">New Portfolio Message</h2>'
    . '<table style="border-collapse:collapse;width:100%;">'
    . '<tr><td style="padding:8px;border:1px solid #ddd;font-weight:bold;width:120px;">Name</td><td style="padding:8px;border:1px solid #ddd;">' . $safeName . '</td></tr>'
    . '<tr><td style="padding:8px;border:1px solid #ddd;font-weight:bold;">Email</td><td style="padding:8px;border:1px solid #ddd;"><a href="mailto:' . $safeEmail . '">' . $safeEmail . '</a></td></tr>'
    . '<tr><td style="padding:8px;border:1px solid #ddd;font-weight:bold;">Subject</td><td style="padding:8px;border:1px solid #ddd;">' . $safeSubject . '</td></tr>'
    . '</table>'
    . '<h3 style="margin-top:20px;">Message</h3>'
    . '<p style="white-space:pre-wrap;background:#f5f5f5;padding:15px;border-radius:8px;">' . $safeMessage . '</p>'
    . '</div>';

try {
    send_via_gmail($gmailUser, $gmailPass, $fromName, $to, $name, $email, '[Portfolio] ' . $subject, $text, $html);
    respond(200, ['ok' => true]);
} catch (Throwable $e) {
    error_log('Contact form send failed: ' . $e->getMessage());
    respond(500, ['error' => 'Failed to send message. Please try again later.']);
}
