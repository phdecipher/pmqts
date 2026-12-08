<?php
// Minimal SMTP mailer used to email every in-app notification (see config/notifications.php).
// Settings come from environment variables or an optional config/mail.local.php returning an array:
//   PMQTS_SMTP_HOST, PMQTS_SMTP_PORT (default 587), PMQTS_SMTP_ENCRYPTION (tls|ssl|none, default tls),
//   PMQTS_SMTP_USER, PMQTS_SMTP_PASSWORD, PMQTS_MAIL_FROM, PMQTS_MAIL_FROM_NAME, PMQTS_APP_URL.
// Incomplete settings are logged and notifications remain available in-app.

function mail_settings(): array
{
  static $settings = null;
  if ($settings !== null) {
    return $settings;
  }
  $local = [];
  $file = __DIR__ . '/mail.local.php';
  if (is_file($file)) {
    $loaded = require $file;
    $local = is_array($loaded) ? $loaded : [];
  }
  $pick = static function (string $env, string $key, $default = '') use ($local) {
    $value = getenv($env);
    if ($value !== false && $value !== '') {
      return $value;
    }
    return $local[$key] ?? $default;
  };
  $user = (string) $pick('PMQTS_SMTP_USER', 'user');
  $settings = [
    'host' => (string) $pick('PMQTS_SMTP_HOST', 'host'),
    'port' => (int) $pick('PMQTS_SMTP_PORT', 'port', 587),
    'encryption' => strtolower((string) $pick('PMQTS_SMTP_ENCRYPTION', 'encryption', 'tls')),
    'user' => $user,
    'password' => (string) $pick('PMQTS_SMTP_PASSWORD', 'password'),
    'from' => (string) $pick('PMQTS_MAIL_FROM', 'from', filter_var($user, FILTER_VALIDATE_EMAIL) ? $user : ''),
    'from_name' => (string) $pick('PMQTS_MAIL_FROM_NAME', 'from_name', 'PMQTS'),
    'app_url' => rtrim((string) $pick('PMQTS_APP_URL', 'app_url'), '/'),
  ];
  return $settings;
}

function mail_is_configured(): bool
{
  return mail_configuration_error(mail_settings()) === null;
}

function mail_configuration_error(array $settings): ?string
{
  if (trim($settings['host']) === '') {
    return 'SMTP host is not configured';
  }
  if ($settings['port'] < 1 || $settings['port'] > 65535) {
    return 'SMTP port must be between 1 and 65535';
  }
  if (!in_array($settings['encryption'], ['tls', 'ssl', 'none'], true)) {
    return 'SMTP encryption must be tls, ssl, or none';
  }
  if (($settings['user'] === '') !== ($settings['password'] === '')) {
    return 'SMTP username and password must both be configured';
  }
  if (filter_var($settings['from'], FILTER_VALIDATE_EMAIL) === false) {
    return 'sender email address is missing or invalid';
  }
  return null;
}

/** Absolute URL for an APP_BASE_URL-relative link. */
function mail_absolute_url(string $link): string
{
  $base = mail_settings()['app_url'];
  if ($base === '') {
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $host = $_SERVER['SERVER_NAME'] ?? 'localhost';
    $port = (int) ($_SERVER['SERVER_PORT'] ?? ($https ? 443 : 80));
    $base = ($https ? 'https' : 'http') . '://' . $host . (($https ? 443 : 80) === $port ? '' : ':' . $port) . (defined('APP_BASE_URL') ? APP_BASE_URL : '');
  }
  return $base . '/' . ltrim($link, '/');
}

function mail_header_value(string $value): string
{
  return trim(preg_replace('/[\r\n]+/', ' ', $value));
}

function mail_encode_header(string $value): string
{
  $value = mail_header_value($value);
  return preg_match('/^[\x20-\x7e]*$/', $value) ? $value : '=?UTF-8?B?' . base64_encode($value) . '?=';
}

function smtp_expect($socket, array $okCodes): string
{
  $response = '';
  while (($line = fgets($socket, 1024)) !== false) {
    $response .= $line;
    if (strlen($line) < 4 || $line[3] !== '-') {
      break;
    }
  }
  if ($response === '' || !in_array((int) substr($response, 0, 3), $okCodes, true)) {
    throw new RuntimeException('Unexpected SMTP response: ' . trim($response));
  }
  return $response;
}

function smtp_command($socket, string $command, array $okCodes): string
{
  fwrite($socket, $command . "\r\n");
  return smtp_expect($socket, $okCodes);
}

/** Sends one HTML + plain-text email. Returns false (and logs) on any failure; never throws. */
function send_email(string $toEmail, string $toName, string $subject, string $text, string $html): bool
{
  $configurationError = mail_configuration_error(mail_settings());
  if ($configurationError !== null) {
    error_log('PMQTS notification email not sent: ' . $configurationError);
    return false;
  }
  if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
    error_log('PMQTS notification email not sent: recipient email address is invalid');
    return false;
  }
  $settings = mail_settings();
  $socket = null;
  try {
    $encryption = $settings['encryption'];
    $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $settings['host'] . ':' . $settings['port'];
    $socket = @stream_socket_client($remote, $errorCode, $errorMessage, 8);
    if (!$socket) {
      throw new RuntimeException("Could not connect to SMTP server: $errorMessage");
    }
    stream_set_timeout($socket, 8);
    smtp_expect($socket, [220]);
    $ehloHost = preg_replace('/[^A-Za-z0-9.-]/', '', $_SERVER['SERVER_NAME'] ?? 'localhost') ?: 'localhost';
    smtp_command($socket, "EHLO $ehloHost", [250]);
    if ($encryption === 'tls') {
      smtp_command($socket, 'STARTTLS', [220]);
      if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
        throw new RuntimeException('Could not start TLS encryption.');
      }
      smtp_command($socket, "EHLO $ehloHost", [250]);
    }
    if ($settings['user'] !== '') {
      smtp_command($socket, 'AUTH LOGIN', [334]);
      smtp_command($socket, base64_encode($settings['user']), [334]);
      smtp_command($socket, base64_encode($settings['password']), [235]);
    }
    smtp_command($socket, 'MAIL FROM:<' . $settings['from'] . '>', [250]);
    smtp_command($socket, 'RCPT TO:<' . $toEmail . '>', [250, 251]);
    smtp_command($socket, 'DATA', [354]);

    $boundary = 'pmqts-' . bin2hex(random_bytes(8));
    $domain = substr(strrchr($settings['from'], '@'), 1);
    $headers = [
      'Date: ' . date('r'),
      'From: ' . mail_encode_header($settings['from_name']) . ' <' . $settings['from'] . '>',
      'To: ' . ($toName !== '' ? mail_encode_header($toName) . ' ' : '') . '<' . $toEmail . '>',
      'Subject: ' . mail_encode_header($subject),
      'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
      'MIME-Version: 1.0',
      'Auto-Submitted: auto-generated',
      "Content-Type: multipart/alternative; boundary=\"$boundary\"",
    ];
    $part = static fn(string $type, string $body): string => "--$boundary\r\nContent-Type: $type; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($body));
    $message = implode("\r\n", $headers) . "\r\n\r\n" . $part('text/plain', $text) . $part('text/html', $html) . "--$boundary--\r\n";
    // Base64 bodies never start a line with "."; headers are generated above, so no dot-stuffing is needed.
    fwrite($socket, $message . "\r\n.\r\n");
    smtp_expect($socket, [250]);
    @smtp_command($socket, 'QUIT', [221]);
    return true;
  } catch (Throwable $exception) {
    error_log('PMQTS email to ' . $toEmail . ' failed: ' . $exception->getMessage());
    return false;
  } finally {
    if (is_resource($socket)) {
      fclose($socket);
    }
  }
}

/** @return array{text: string, html: string} */
function build_notification_email(string $toName, string $title, string $message, string $url, string $createdAt): array
{
  $createdLabel = (new DateTimeImmutable($createdAt))->format('M j, Y \a\t g:i A');
  $greeting = $toName !== '' ? 'Hello ' . $toName . ',' : 'Hello,';
  $text = "PMQTS | Notification\r\n\r\n" . $title . "\r\nCreated: " . $createdLabel . "\r\n\r\n"
    . $greeting . "\r\n\r\n" . $message
    . ($url !== '' ? "\r\n\r\nView details in PMQTS: " . $url : '')
    . "\r\n\r\nYou can also view this notification in PMQTS.\r\nThis is an automated message from PMQTS.";
  $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>'
    . '<body style="margin:0;padding:0;background:#f3f6fb;font-family:Arial,sans-serif;color:#283b57">'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f6fb"><tr><td align="center" style="padding:28px 12px">'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border:1px solid #e4eaf3;border-radius:12px">'
    . '<tr><td style="padding:24px 28px;background:#0b192c;border-radius:12px 12px 0 0">'
    . '<div style="color:#ffffff;font-size:20px;font-weight:700;letter-spacing:1px">PMQTS</div>'
    . '<div style="color:#b5c5df;font-size:12px;line-height:20px">Property &amp; Asset Management</div></td></tr>'
    . '<tr><td style="padding:28px">'
    . '<div style="color:#4154f1;font-size:11px;font-weight:700;letter-spacing:1px;text-transform:uppercase">Account notification</div>'
    . '<h1 style="margin:10px 0 8px;color:#012970;font-size:22px;line-height:1.35">' . $escape($title) . '</h1>'
    . '<p style="margin:0 0 24px;color:#718096;font-size:12px">Created ' . $escape($createdLabel) . '</p>'
    . '<p style="margin:0 0 12px;font-size:15px;line-height:1.6">' . $escape($greeting) . '</p>'
    . '<p style="margin:0 0 16px;font-size:14px;line-height:1.6">There is an update for your PMQTS account:</p>'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f5f8ff;border:1px solid #e2eafb;border-radius:8px">'
    . '<tr><td style="padding:16px 18px"><div style="margin-bottom:8px;color:#65748b;font-size:11px;font-weight:700;letter-spacing:.6px;text-transform:uppercase">Notification details</div>'
    . '<div style="color:#283b57;font-size:15px;line-height:1.6;overflow-wrap:anywhere">' . nl2br($escape($message), false) . '</div></td></tr></table>'
    . ($url !== '' ? '<table role="presentation" cellpadding="0" cellspacing="0" style="margin-top:24px"><tr><td style="border-radius:6px;background:#4154f1">'
      . '<a href="' . $escape($url) . '" style="display:inline-block;padding:12px 20px;color:#ffffff;font-size:14px;font-weight:700;text-decoration:none">View details in PMQTS</a></td></tr></table>'
      . '<p style="margin:16px 0 0;color:#718096;font-size:12px;line-height:1.5;overflow-wrap:anywhere">If the button does not work, open this link:<br><a href="' . $escape($url) . '" style="color:#4154f1">' . $escape($url) . '</a></p>' : '')
    . '</td></tr><tr><td style="padding:20px 28px;border-top:1px solid #e9eef5;color:#718096;font-size:12px;line-height:1.6">'
    . 'You can also view this notification in PMQTS.<br>This is an automated message from PMQTS.</td></tr>'
    . '</table></td></tr></table></body></html>';
  return ['text' => $text, 'html' => $html];
}

/** Builds and sends the email version of an in-app notification. */
function send_notification_email(string $toEmail, string $toName, string $title, string $message, string $link, string $createdAt): bool
{
  $url = $link === '' ? '' : mail_absolute_url($link);
  $content = build_notification_email($toName, $title, $message, $url, $createdAt);
  return send_email($toEmail, $toName, $title, $content['text'], $content['html']);
}
