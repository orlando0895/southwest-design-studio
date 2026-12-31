<?php
/* Private preview form: checks the captcha, then emails the request to the studio through Resend.
   (The web host's own mail never reached the studio's Microsoft inbox, so this does not use it.)
   Settings live in contact-config.php, which tools/package.sh writes from GitHub secrets. Never commit that file. */
define('SWDS_CONTACT', true);
ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function answer($code, $ok, $reason = '') {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  echo json_encode(array('ok' => $ok, 'reason' => $reason));
  exit;
}
function one_line($s, $max) { return mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s)), 0, $max, 'UTF-8'); }
function field($k) {
  $v = isset($_POST[$k]) && is_string($_POST[$k]) ? $_POST[$k] : '';
  return mb_check_encoding($v, 'UTF-8') ? $v : '';
}

// returns array(HTTP status, body)
function post_to($url, $body, $headers) {
  if (function_exists('curl_init')) {
    $c = curl_init($url);
    curl_setopt_array($c, array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15));
    $raw = curl_exec($c);
    return array((int) curl_getinfo($c, CURLINFO_HTTP_CODE), $raw);
  }
  $raw = @file_get_contents($url, false, stream_context_create(array('http' => array('method' => 'POST', 'timeout' => 15, 'ignore_errors' => true, 'header' => implode("\r\n", $headers), 'content' => $body))));
  $status = isset($http_response_header[0]) && preg_match('/ (\d{3})/', $http_response_header[0], $m) ? (int) $m[1] : 0;
  return array($status, $raw);
}

$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
if ($method !== 'POST') { header('Content-Type: text/html; charset=utf-8'); echo '<!doctype html><title>Contact</title><p>ready</p>'; exit; }

$cfg = is_file(__DIR__ . '/contact-config.php') ? include __DIR__ . '/contact-config.php' : null;
if (!is_array($cfg) || empty($cfg['to']) || empty($cfg['resend']) || empty($cfg['secret']) || empty($cfg['hosts'])) answer(500, false, 'setup');

$name = one_line(field('name'), 100);
$email = one_line(field('email'), 200);
$phone = one_line(field('phone'), 40);
$list = one_line(field('visit_list'), 2000);
$message = mb_substr(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', str_replace("\r", '', field('message')))), 0, 5000, 'UTF-8');
if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) answer(422, false, 'fields');

// bot trap: people never see this field. Then: nobody fills the form in under three seconds.
if (field('contact_ref') !== '') answer(400, false, 'blocked');
if ((int) field('elapsed') < 3000) answer(400, false, 'fast');

// captcha, checked with Cloudflare from this server
$token = field('cf-turnstile-response');
$ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
if ($token === '' || strlen($token) > 2048) answer(400, false, 'captcha');
$verify = isset($cfg['verify_url']) ? $cfg['verify_url'] : 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
list(, $raw) = post_to($verify, http_build_query(array('secret' => $cfg['secret'], 'response' => $token, 'remoteip' => $ip)), array('Content-Type: application/x-www-form-urlencoded'));
$check = is_string($raw) ? json_decode($raw, true) : null;
if (!is_array($check) || !isset($check['success'])) answer(502, false, 'captcha-down');
if ($check['success'] !== true || !isset($check['hostname']) || !in_array($check['hostname'], $cfg['hosts'], true)) answer(400, false, 'captcha');

// at most 5 requests per visitor every 15 minutes
$f = sys_get_temp_dir() . '/swds-' . hash('sha256', $cfg['secret'] . $ip);
$recent = array_filter(is_file($f) ? array_map('intval', explode(',', (string) @file_get_contents($f))) : array(), function ($t) { return $t > time() - 900; });
if (count($recent) >= 5) answer(429, false, 'busy');
$recent[] = time();
@file_put_contents($f, implode(',', $recent), LOCK_EX);

$text = "New private preview request from the website\n\nName: $name\nEmail: $email\nPhone: " . ($phone !== '' ? $phone : 'Not given')
  . "\nVisit list: " . ($list !== '' ? $list : 'Nothing saved') . "\n\nMessage:\n" . ($message !== '' ? $message : 'None') . "\n\nReply to this email to answer $name directly.\n";
$send = json_encode(array(
  'from' => 'Southwest Design Studio website <' . $cfg['from'] . '>',
  'to' => array($cfg['to']),
  'reply_to' => $email,
  'subject' => 'Private preview request: ' . mb_substr($name, 0, 30, 'UTF-8'),
  'text' => $text,
));
$api = isset($cfg['send_url']) ? $cfg['send_url'] : 'https://api.resend.com/emails';
list($status, $raw) = post_to($api, $send, array('Authorization: Bearer ' . $cfg['resend'], 'Content-Type: application/json', 'Accept: application/json', 'User-Agent: southwestdesignstudio.com'));
$sent = is_string($raw) ? json_decode($raw, true) : null;
if ($status !== 200 || !is_array($sent) || empty($sent['id'])) answer(502, false, 'send-' . $status);
answer(200, true);
