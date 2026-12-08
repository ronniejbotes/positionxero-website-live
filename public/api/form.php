<?php
/* Position Xero: the website's own form handler (8 December 2026).

   Every form on the site posted to FormSubmit (formsubmit.co), a free
   third-party service. On 8 December 2026 it answered every request with
   Cloudflare error 521 (its server down), so no form on the site sent
   anything. This script replaces it on our own Hostinger server, which also
   hosts the hello@ mailbox.

   It reads the same fields FormSubmit did, so the forms only changed their
   action URL:
   - _subject  the email subject
   - _next     where to send the visitor afterwards (this site only)
   - _honey    honeypot: filled in means a bot, which is told "sent" and dropped
   - _template, _captcha, _autoresponse: ignored (FormSubmit never sent the
     autoresponse with _captcha false, so nothing changes for visitors)
   - files     attached to the email, 10 MB together at most (get-started.js
     enforces the same limit in the browser)
   - JSON      /sign-up posts JSON with fetch and gets JSON back.

   Every submission is also written, as one JSON line, to
   ../px-form-submissions/YYYY-MM.jsonl, next to public_html and outside it
   (deploys replace public_html; that folder stays), so a lead is never lost
   if an email does not arrive. Attached files are not kept there.

   Sending: through smtp.hostinger.com, logged in as the mailbox set up once
   at /api/form-setup.php (see px-mail.php), so Hostinger DKIM-signs it.
   Without that, or if SMTP fails, PHP mail(), which went to spam on the
   first test (8 Dec 2026).

   On localhost nothing is emailed: the message is written to that folder as
   an .eml file instead (php -S 127.0.0.1:8850 -t dist, or -t public). */

declare(strict_types=1);

/* Written to run on PHP 7.4 and up: the hosting's PHP version is set in hPanel. */
if (!function_exists('str_contains')) {
  function str_contains(string $h, string $n): bool { return $n === '' || strpos($h, $n) !== false; }
}

const PX_TO = 'hello@positionxero.com';
const PX_FROM = 'hello@positionxero.com';
const PX_FROM_NAME = 'Position Xero website';
const PX_SITE = 'https://www.positionxero.com';
const PX_HOSTS = ['www.positionxero.com', 'positionxero.com'];
const PX_FILE_LIMIT = 10000000;      /* all files together, as get-started.js */
const PX_FIELD_LIMIT = 20000;        /* characters per field */
const PX_FIELDS_MAX = 200;
const PX_RATE_MAX = 10;              /* submissions per IP ... */
const PX_RATE_WINDOW = 600;          /* ... per 10 minutes */

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

$host = strtolower(explode(':', (string)($_SERVER['HTTP_HOST'] ?? ''))[0]);
$local = in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true);
$ctype = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
$accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
$ajax = str_contains($ctype, 'application/json')
  || isset($_GET['ajax'])
  || (str_contains($accept, 'application/json') && !str_contains($accept, 'text/html'));

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  header('Location: ' . PX_SITE . '/contact', true, 303);
  exit;
}

/* Only this site's own pages may post here. Browsers send Origin on every
   POST; a request without one (a script) still meets the honeypot and the
   rate limit. */
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
if ($origin !== '' && $origin !== 'null') {
  $oh = strtolower((string)parse_url($origin, PHP_URL_HOST));
  if (!in_array($oh, PX_HOSTS, true) && !($local && in_array($oh, ['localhost', '127.0.0.1'], true))) {
    px_fail(403, 'This form only takes submissions from positionxero.com.');
  }
}

/* A post bigger than post_max_size arrives with no fields and no files. */
$length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if (!$ajax && $length > 0 && empty($_POST) && empty($_FILES)) {
  px_fail(413, 'Your files were too big to send together (10 MB at most).');
}

/* ---- read the fields ---- */
$fields = [];   /* label => value, in form order */
$meta = [];     /* _subject, _next, _honey ... */
if (str_contains($ctype, 'application/json')) {
  $raw = json_decode((string)file_get_contents('php://input', false, null, 0, 1000000), true);
  $in = is_array($raw) ? $raw : [];
  $mangled = false;
} else {
  $in = $_POST;
  $mangled = true; /* PHP turns spaces in field names into underscores */
}
foreach ($in as $key => $value) {
  $key = (string)$key;
  if (is_array($value)) $value = implode(', ', array_map('strval', array_filter($value, 'is_scalar')));
  elseif (!is_scalar($value)) continue;
  $value = trim((string)$value);
  if ($key !== '' && $key[0] === '_') { $meta[$key] = $value; continue; }
  if ($value === '') continue;
  if (count($fields) >= PX_FIELDS_MAX) break;
  $label = $mangled ? str_replace('_', ' ', $key) : $key;
  $fields[px_clean_line($label)] = px_cut($value, 0, PX_FIELD_LIMIT);
}

if (($meta['_honey'] ?? '') !== '') {
  px_done($meta, $ajax); /* a bot: look sent, send nothing */
}

if (!$fields) {
  px_fail(400, 'The form arrived empty. Please fill it in and send it again.');
}

/* ---- rate limit per IP ---- */
$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
if (!$local && $ip !== '') {
  $rf = sys_get_temp_dir() . '/px-form-rate-' . hash('sha256', $ip . __FILE__);
  $now = time();
  $hits = [];
  if (is_file($rf)) {
    $hits = array_filter(array_map('intval', explode("\n", (string)@file_get_contents($rf))), fn($t) => $t > $now - PX_RATE_WINDOW);
  }
  if (count($hits) >= PX_RATE_MAX) {
    px_fail(429, 'Too many messages from your connection in a few minutes. Please wait a little, or WhatsApp us.');
  }
  $hits[] = $now;
  @file_put_contents($rf, implode("\n", $hits), LOCK_EX);
}

/* ---- files ---- */
$files = [];
$total = 0;
foreach ($_FILES as $key => $f) {
  if (!is_array($f) || is_array($f['error'] ?? null)) continue;
  if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
  if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) {
    px_fail(413, 'One of your files was too big (10 MB for all files together). Send a link to them instead, or WhatsApp them to us.');
  }
  if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
    px_fail(400, 'One of your files did not upload properly. Please attach it again.');
  }
  $total += (int)$f['size'];
  if ($total > PX_FILE_LIMIT) {
    px_fail(413, 'Your files come to more than 10 MB together. Send a link to them instead, or WhatsApp them to us.');
  }
  $name = preg_replace('/[^A-Za-z0-9._ -]+/', '_', basename((string)$f['name'])) ?: 'file';
  $label = str_replace('_', ' ', (string)$key);
  $type = 'application/octet-stream';
  if (function_exists('finfo_open')) {
    $fi = finfo_open(FILEINFO_MIME_TYPE);
    $type = finfo_file($fi, $f['tmp_name']) ?: $type;
  }
  $files[] = ['label' => $label, 'name' => px_cut($name, -120), 'type' => $type, 'path' => $f['tmp_name'], 'size' => (int)$f['size']];
  $fields[px_clean_line($label)] = $name . ' (' . px_size((int)$f['size']) . ', attached)';
}

/* ---- the email ---- */
$subject = px_clean_line($meta['_subject'] ?? '') ?: 'New form submission from positionxero.com';
$replyTo = '';
foreach ($fields as $label => $value) {
  if (strtolower($label) === 'email' && filter_var($value, FILTER_VALIDATE_EMAIL)) { $replyTo = $value; break; }
}
$page = px_clean_line((string)($_SERVER['HTTP_REFERER'] ?? ''));
$when = (new DateTimeImmutable('now', new DateTimeZone('Africa/Johannesburg')))->format('j M Y, H:i');

$rows = '';
$text = $subject . "\n\n";
foreach ($fields as $label => $value) {
  $rows .= '<tr><th align="left" valign="top" style="padding:8px 12px;border-bottom:1px solid #e5e5e5;background:#f6f6f6;font-weight:600;white-space:nowrap">'
    . htmlspecialchars($label, ENT_QUOTES) . '</th><td style="padding:8px 12px;border-bottom:1px solid #e5e5e5">'
    . nl2br(htmlspecialchars($value, ENT_QUOTES)) . '</td></tr>';
  $text .= $label . ': ' . $value . "\n";
}
$foot = 'Sent ' . $when . ($page !== '' ? ' from ' . $page : '') . '.';
$text .= "\n" . $foot . "\n";
$html = '<!DOCTYPE html><html><body style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#111">'
  . '<h2 style="font-size:18px;margin:0 0 12px">' . htmlspecialchars($subject, ENT_QUOTES) . '</h2>'
  . '<table cellspacing="0" cellpadding="0" style="border-collapse:collapse;border:1px solid #e5e5e5;max-width:720px">' . $rows . '</table>'
  . '<p style="color:#666;font-size:12px;margin-top:12px">' . htmlspecialchars($foot, ENT_QUOTES) . '</p></body></html>';

require __DIR__ . '/px-mail.php';
$cfg = px_config(); /* set: send through smtp.hostinger.com as that mailbox (DKIM-signed) */
$fromAddr = $cfg !== null ? (string)$cfg['smtp_user'] : PX_FROM;

$mixed = 'pxm-' . bin2hex(random_bytes(12));
$alt = 'pxa-' . bin2hex(random_bytes(12));
$headers = [
  'From: ' . px_header_word(PX_FROM_NAME) . ' <' . $fromAddr . '>',
  'MIME-Version: 1.0',
  'Content-Type: multipart/mixed; boundary="' . $mixed . '"',
  'X-Mailer: positionxero.com form',
];
if ($replyTo !== '') $headers[] = 'Reply-To: ' . $replyTo;

$body = "--$mixed\r\nContent-Type: multipart/alternative; boundary=\"$alt\"\r\n\r\n"
  . "--$alt\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
  . chunk_split(base64_encode($text)) . "\r\n"
  . "--$alt\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
  . chunk_split(base64_encode($html)) . "\r\n--$alt--\r\n";
foreach ($files as $f) {
  $fname = str_replace('"', '', $f['name']);
  $body .= "--$mixed\r\nContent-Type: {$f['type']}; name=\"$fname\"\r\n"
    . "Content-Disposition: attachment; filename=\"$fname\"\r\nContent-Transfer-Encoding: base64\r\n\r\n"
    . chunk_split(base64_encode((string)file_get_contents($f['path']))) . "\r\n";
}
$body .= "--$mixed--\r\n";

/* ---- keep a copy, then send ---- */
$store = px_store_dir($local);
$sent = false;
$via = '';
$smtpError = '';
if ($cfg !== null) {
  $message = 'Date: ' . date('r') . "\r\nMessage-ID: <" . bin2hex(random_bytes(12)) . "@positionxero.com>\r\nTo: " . PX_TO
    . "\r\nSubject: " . px_header_word($subject) . "\r\n" . implode("\r\n", $headers) . "\r\n\r\n" . $body;
  $sent = px_smtp_send($cfg, PX_TO, $message, $smtpError);
  $via = 'smtp';
}
if (!$sent && $local) {
  $sent = $store !== null && file_put_contents($store . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.eml',
    'To: ' . PX_TO . "\r\nSubject: " . px_header_word($subject) . "\r\n" . implode("\r\n", $headers) . "\r\n\r\n" . $body) !== false;
  $via = 'eml';
} elseif (!$sent) {
  /* no mailbox set up yet, or SMTP failed: PHP mail(), unsigned, which may land in spam */
  $hs = implode("\r\n", $headers);
  $sj = px_header_word($subject);
  $sent = @mail(PX_TO, $sj, $body, $hs, '-f' . $fromAddr);
  if (!$sent) $sent = @mail(PX_TO, $sj, $body, $hs);
  $via = $via === 'smtp' ? 'mail (smtp failed)' : 'mail';
}
if ($store !== null) {
  @file_put_contents($store . '/' . date('Y-m') . '.jsonl', json_encode([
    'time' => date('c'), 'sent' => $sent, 'via' => $via, 'smtp_error' => $smtpError, 'subject' => $subject, 'page' => $page,
    'fields' => $fields, 'files' => array_map(fn($f) => $f['name'] . ' (' . $f['size'] . ' bytes)', $files),
  ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
}

if (!$sent) {
  px_fail(500, $store !== null
    ? 'Your details reached our server, but the email to our team did not go through. Please WhatsApp us on +27 66 241 2155 so we pick them up straight away.'
    : 'Your message did not send. Please WhatsApp us on +27 66 241 2155 or email hello@positionxero.com.');
}
px_done($meta, $ajax);


/* ---- helpers ---- */

function px_done(array $meta, bool $ajax): void {
  if ($ajax) {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success' => 'true', 'message' => 'The form was submitted successfully.']);
    exit;
  }
  header('Location: ' . px_next((string)($meta['_next'] ?? '')), true, 303);
  exit;
}

function px_next(string $next): string {
  if ($next === '') return PX_SITE . '/thank-you';
  if (preg_match('#^/(?!/)#', $next)) return PX_SITE . px_clean_line($next);
  $p = parse_url($next);
  if (is_array($p) && ($p['scheme'] ?? '') === 'https' && in_array(strtolower($p['host'] ?? ''), PX_HOSTS, true)) {
    return PX_SITE . px_clean_line(($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '') . (isset($p['fragment']) ? '#' . $p['fragment'] : ''));
  }
  return PX_SITE . '/thank-you';
}

function px_fail(int $code, string $message): void {
  global $ajax;
  http_response_code($code);
  if ($ajax) {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success' => 'false', 'message' => $message]);
    exit;
  }
  header('Content-Type: text/html; charset=UTF-8');
  $m = htmlspecialchars($message, ENT_QUOTES);
  echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
    . '<meta name="robots" content="noindex"><title>Not sent | Position Xero</title>'
    . '<style>body{font-family:Arial,Helvetica,sans-serif;background:#EEEAE2;color:#0F0E0C;margin:0;padding:48px 20px;font-size:18px;line-height:1.5}'
    . 'main{max-width:560px;margin:0 auto}a{color:#B23A0C}</style></head><body><main>'
    . '<h1>Your form did not send</h1><p>' . $m . '</p>'
    . '<p><a href="javascript:history.back()">Go back to the form</a> (what you typed should still be there), '
    . 'or <a href="https://wa.me/27662412155">WhatsApp us on +27 66 241 2155</a>.</p></main></body></html>';
  exit;
}

function px_store_dir(bool $local): ?string {
  $root = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
  $dir = ($root !== '' ? dirname(rtrim($root, '/')) : sys_get_temp_dir()) . '/px-form-submissions';
  if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return null;
  if (!is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Require all denied\n");
  return is_writable($dir) ? $dir : null;
}

function px_clean_line(string $s): string {
  return trim(preg_replace('/[\r\n\t\x00-\x1F\x7F]+/', ' ', $s) ?? '');
}

function px_header_word(string $s): string {
  return preg_match('/[^\x20-\x7E]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
}

function px_cut(string $s, int $start, ?int $len = null): string {
  if (function_exists('mb_substr')) return $len === null ? mb_substr($s, $start) : mb_substr($s, $start, $len);
  return $len === null ? substr($s, $start) : substr($s, $start, $len);
}

function px_size(int $b): string {
  return $b >= 1000000 ? round($b / 1000000, 1) . ' MB' : max(1, (int)round($b / 1000)) . ' KB';
}
