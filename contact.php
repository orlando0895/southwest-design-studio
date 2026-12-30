<?php
/* Private preview form: checks the captcha, then emails the request.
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

$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
if ($method !== 'POST') { header('Content-Type: text/html; charset=utf-8'); echo '<!doctype html><title>Contact</title><p>ready</p>'; exit; }

$cfg = is_file(__DIR__ . '/contact-config.php') ? include __DIR__ . '/contact-config.php' : null;
if (!is_array($cfg) || empty($cfg['to']) || empty($cfg['secret']) || empty($cfg['hosts'])) answer(500, false, 'setup');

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
$body = http_build_query(array('secret' => $cfg['secret'], 'response' => $token, 'remoteip' => $ip));
$raw = false;
if (function_exists('curl_init')) {
  $c = curl_init($verify);
  curl_setopt_array($c, array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10));
  $raw = curl_exec($c);
} else {
  $raw = @file_get_contents($verify, false, stream_context_create(array('http' => array('method' => 'POST', 'timeout' => 10, 'header' => 'Content-Type: application/x-www-form-urlencoded', 'content' => $body))));
}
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
$headers = implode("\r\n", array(
  'From: Southwest Design Studio website <' . $cfg['from'] . '>',
  'Reply-To: ' . $email,
  'MIME-Version: 1.0',
  'Content-Type: text/plain; charset=UTF-8',
  'Content-Transfer-Encoding: base64',
));
$subject = '=?UTF-8?B?' . base64_encode('Private preview request: ' . mb_substr($name, 0, 30, 'UTF-8')) . '?=';
if (!mail($cfg['to'], $subject, chunk_split(base64_encode($text)), $headers, '-f' . $cfg['from'])) answer(502, false, 'mail');
answer(200, true);
