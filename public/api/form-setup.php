<?php
/* Position Xero: one-time setup of the mailbox the website's forms send from
   (8 December 2026). See px-mail.php for why.

   Open https://www.positionxero.com/api/form-setup.php, type a positionxero.com
   mailbox and its password. The page logs in to smtp.hostinger.com with them
   and saves them (to px-form-config.php, above public_html) only if that
   login works, then sends a test email to hello@. After that the page is
   locked: it only offers another test email. To change the mailbox or its
   password, delete px-form-config.php in hPanel's File Manager and open this
   page again. A wrong password is never saved, so the page is of no use to
   anyone who does not already have one of our mailbox passwords. */

declare(strict_types=1);
require __DIR__ . '/px-mail.php';

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('Content-Type: text/html; charset=UTF-8');
header('X-Frame-Options: DENY');

$cfg = px_config();
$notice = '';
$error = '';
$mailbox = 'hello@positionxero.com';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
  $origin = strtolower((string)parse_url((string)($_SERVER['HTTP_ORIGIN'] ?? ''), PHP_URL_HOST));
  $host = strtolower(explode(':', (string)($_SERVER['HTTP_HOST'] ?? ''))[0]);
  if ($origin !== '' && $origin !== $host) {
    $error = 'This page only accepts its own form.';
  } elseif (!px_setup_rate_ok()) {
    $error = 'Too many tries from your connection. Wait an hour and try again.';
  } elseif (($_POST['action'] ?? '') === 'test' && $cfg !== null) {
    $err = null;
    $ok = px_setup_test_mail($cfg, 'Test from the website form setup page', $err);
    $notice = $ok ? 'Test email sent to hello@positionxero.com from ' . $cfg['smtp_user'] . '. Check that it is in the inbox, not spam.' : '';
    $error = $ok ? '' : 'The test email did not send: ' . $err;
  } elseif ($cfg === null) {
    $mailbox = strtolower(trim((string)($_POST['mailbox'] ?? '')));
    $pass = (string)($_POST['password'] ?? '');
    if (!preg_match(PX_MAILBOX_RE, $mailbox)) {
      $error = 'Use a mailbox at positionxero.com, such as hello@positionxero.com.';
    } elseif ($pass === '' || strlen($pass) > 300) {
      $error = 'Type the mailbox password.';
    } else {
      $try = ['smtp_user' => $mailbox, 'smtp_pass' => $pass];
      $err = null;
      $s = px_smtp_login($try, $err);
      if (!$s) {
        $error = 'Hostinger did not accept that mailbox and password (' . $err . '). Nothing was saved.';
      } else {
        @fwrite($s, "QUIT\r\n");
        @fclose($s);
        if (!px_save_config($mailbox, $pass)) {
          $error = 'The login worked, but the server would not let this page save it. Create px-form-config.php by hand in File Manager (see px-mail.php in the repo).';
        } else {
          $cfg = $try;
          $ok = px_setup_test_mail($cfg, 'The website forms now send from ' . $mailbox, $err);
          $notice = 'Saved. The website forms now send from ' . $mailbox . ' through Hostinger\'s mail server.'
            . ($ok ? ' A test email is on its way to hello@positionxero.com: check it is in the inbox.' : ' The test email did not send (' . $err . ').');
        }
      }
    }
  }
}

function px_setup_rate_ok(): bool {
  $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
  $f = sys_get_temp_dir() . '/px-form-setup-' . hash('sha256', $ip . __FILE__);
  $now = time();
  $hits = is_file($f) ? array_filter(array_map('intval', explode("\n", (string)@file_get_contents($f))), function ($t) use ($now) { return $t > $now - 3600; }) : [];
  if (count($hits) >= 6) return false;
  $hits[] = $now;
  @file_put_contents($f, implode("\n", $hits), LOCK_EX);
  return true;
}

function px_setup_test_mail(array $cfg, string $subject, ?string &$err): bool {
  $when = (new DateTimeImmutable('now', new DateTimeZone('Africa/Johannesburg')))->format('j M Y, H:i');
  $text = "This is a test from https://www.positionxero.com/api/form-setup.php, sent $when.\n\n"
    . 'The website forms (contact, get-started, sign-up, careers) now send through smtp.hostinger.com as '
    . $cfg['smtp_user'] . ", so Hostinger signs them for positionxero.com and they should land in the inbox.\n\n"
    . "If this one is in spam, mark it as not spam.\n";
  $message = 'Date: ' . date('r') . "\r\nMessage-ID: <" . bin2hex(random_bytes(12)) . "@positionxero.com>\r\n"
    . 'From: Position Xero website <' . $cfg['smtp_user'] . ">\r\nTo: hello@positionxero.com\r\nSubject: " . $subject
    . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n" . $text;
  return px_smtp_send($cfg, 'hello@positionxero.com', $message, $err);
}

$h = function (string $s): string { return htmlspecialchars($s, ENT_QUOTES); };
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Form mailbox setup | Position Xero</title>
<style>
body{font-family:Arial,Helvetica,sans-serif;background:#62A7EA;color:#0C1B48;margin:0;padding:40px 20px;font-size:17px;line-height:1.5}
main{max-width:520px;margin:0 auto;background:#C8DFF7;border-radius:12px;padding:28px}
h1{font-size:24px;margin:0 0 12px}label{display:block;font-weight:700;margin:16px 0 6px}
input{width:100%;box-sizing:border-box;font-size:17px;padding:10px 12px;border:2px solid #0C1B48;border-radius:8px}
button{margin-top:20px;font-size:17px;font-weight:700;padding:12px 20px;border:0;border-radius:8px;background:#F2EA1E;color:#0C1B48;cursor:pointer}
.ok{background:#fff;border-left:5px solid #1a7f37;padding:12px 14px}.err{background:#fff;border-left:5px solid #B23A0C;padding:12px 14px}
small{display:block;margin-top:16px;color:#0C1B48}
</style>
</head>
<body>
<main>
<h1>Website form mailbox</h1>
<?php if ($notice !== ''): ?><p class="ok"><?= $h($notice) ?></p><?php endif; ?>
<?php if ($error !== ''): ?><p class="err"><?= $h($error) ?></p><?php endif; ?>
<?php if ($cfg !== null): ?>
  <p>The website's forms send through Hostinger's mail server as <strong><?= $h((string)$cfg['smtp_user']) ?></strong>.</p>
  <form method="post"><input type="hidden" name="action" value="test"><button type="submit">Send a test email to hello@</button></form>
  <small>To change the mailbox or its password, delete <code>px-form-config.php</code> from the folder above <code>public_html</code> in hPanel's File Manager, then open this page again.</small>
<?php else: ?>
  <p>Type a positionxero.com mailbox and its password. The website's forms will send through Hostinger's mail server as that mailbox, so they reach the inbox instead of spam.</p>
  <p>It is only saved if Hostinger accepts the login. After that this page is locked.</p>
  <form method="post" autocomplete="off">
    <input type="hidden" name="action" value="save">
    <label for="mailbox">Mailbox</label>
    <input id="mailbox" name="mailbox" type="email" required value="<?= $h($mailbox) ?>">
    <label for="password">Password</label>
    <input id="password" name="password" type="password" required autocomplete="new-password">
    <button type="submit">Check and save</button>
  </form>
<?php endif; ?>
</main>
</body>
</html>
