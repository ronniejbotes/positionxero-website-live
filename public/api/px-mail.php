<?php
/* Position Xero: sending mail through Hostinger's SMTP server (8 December 2026).

   PHP mail() leaves the web server unsigned, so Hostinger's own filter put
   the first form email into hello@'s spam folder. Logged in to
   smtp.hostinger.com as one of our mailboxes, the same mail is DKIM-signed
   for positionxero.com (selector hostingermail-a) and passes SPF, like mail
   sent from webmail.

   The mailbox and its password live in px-form-config.php in the folder
   above public_html (never in this public repo), written once by
   /api/form-setup.php or by hand in hPanel's File Manager:
     <?php return ['smtp_user' => 'hello@positionxero.com', 'smtp_pass' => '...'];
   Without that file, form.php falls back to mail().

   Included by form.php and form-setup.php; it does nothing on its own. */

declare(strict_types=1);

if (basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === basename(__FILE__)) {
  http_response_code(404);
  exit;
}

const PX_SMTP_HOST = 'smtp.hostinger.com';
const PX_SMTP_PORT = 465;
const PX_MAILBOX_RE = '/^[A-Za-z0-9._%+-]+@positionxero\.com$/';

function px_config_path(): string {
  $root = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
  $root = $root !== '' ? (realpath($root) ?: $root) : dirname(__DIR__);
  return dirname(rtrim($root, '/')) . '/px-form-config.php';
}

function px_config(): ?array {
  $path = px_config_path();
  if (!is_file($path)) return null;
  $cfg = include $path;
  if (!is_array($cfg) || empty($cfg['smtp_user']) || !isset($cfg['smtp_pass'])) return null;
  return $cfg;
}

function px_save_config(string $user, string $pass): bool {
  $path = px_config_path();
  $php = "<?php\n/* Written by /api/form-setup.php on " . date('c') . ". The mailbox the website's forms send from.\n"
    . "   Delete this file to set it up again. */\nreturn " . var_export(['smtp_user' => $user, 'smtp_pass' => $pass], true) . ";\n";
  if (@file_put_contents($path, $php, LOCK_EX) === false) return false;
  @chmod($path, 0600);
  return true;
}

/* Connects, greets and logs in. Returns the open stream, or null with $err set. */
function px_smtp_login(array $cfg, ?string &$err = null) {
  $host = PX_SMTP_HOST;
  $port = PX_SMTP_PORT;
  $plain = false;
  /* Local tests only: PX_SMTP_TEST=host:port points PHP's built-in server
     (php -S, never Hostinger) at a plain-text fake SMTP server. */
  $test = (string)getenv('PX_SMTP_TEST');
  if ($test !== '' && PHP_SAPI === 'cli-server') {
    [$host, $port] = explode(':', $test) + [1 => '2525'];
    $port = (int)$port;
    $plain = true;
  }
  $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]]);
  $s = @stream_socket_client(($plain ? 'tcp://' : 'ssl://') . $host . ':' . $port, $no, $str, 15, STREAM_CLIENT_CONNECT, $ctx);
  if (!$s) { $err = 'could not connect to ' . $host . ':' . $port . ' (' . $str . ')'; return null; }
  stream_set_timeout($s, 30);
  if (!px_smtp_reply($s, [220], $err)
    || !px_smtp_cmd($s, 'EHLO www.positionxero.com', [250], $err)
    || !px_smtp_cmd($s, 'AUTH LOGIN', [334], $err)
    || !px_smtp_cmd($s, base64_encode((string)$cfg['smtp_user']), [334], $err)
    || !px_smtp_cmd($s, base64_encode((string)$cfg['smtp_pass']), [235], $err, 'password')) {
    @fclose($s);
    return null;
  }
  return $s;
}

/* Sends one message. $message is the whole thing: headers, blank line, body. */
function px_smtp_send(array $cfg, string $to, string $message, ?string &$err = null): bool {
  $s = px_smtp_login($cfg, $err);
  if (!$s) return false;
  $data = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], ["\n", "\n"], $message));
  $data = str_replace("\n", "\r\n", rtrim((string)$data, "\n")) . "\r\n.";
  $ok = px_smtp_cmd($s, 'MAIL FROM:<' . $cfg['smtp_user'] . '>', [250], $err)
    && px_smtp_cmd($s, 'RCPT TO:<' . $to . '>', [250, 251], $err)
    && px_smtp_cmd($s, 'DATA', [354], $err)
    && px_smtp_cmd($s, $data, [250], $err, 'message');
  @fwrite($s, "QUIT\r\n");
  @fclose($s);
  return $ok;
}

function px_smtp_cmd($s, string $line, array $codes, ?string &$err, string $what = ''): bool {
  if (@fwrite($s, $line . "\r\n") === false) { $err = 'connection lost'; return false; }
  if (px_smtp_reply($s, $codes, $err)) return true;
  $sent = $what !== '' ? $what : preg_replace('/\s.*/', '', $line);
  $err = 'after ' . $sent . ': ' . $err;
  return false;
}

function px_smtp_reply($s, array $codes, ?string &$err): bool {
  $reply = '';
  while (($l = fgets($s, 1024)) !== false) {
    $reply .= $l;
    if (strlen($l) < 4 || $l[3] !== '-') break;
  }
  $code = (int)substr($reply, 0, 3);
  if (in_array($code, $codes, true)) return true;
  $err = trim($reply) !== '' ? trim(preg_replace('/\s+/', ' ', $reply)) : 'no answer from the mail server';
  return false;
}
