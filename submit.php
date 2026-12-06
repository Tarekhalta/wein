<?php
// Wein? — organiser event submissions.
// Saves each submission outside the public folder and emails it for review.
date_default_timezone_set('Asia/Amman');
header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');

function out($code, $data) { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(405, ['ok' => false, 'error' => 'Use the form on weinjo.com.']);

$NOTIFY_TO = 'tarek.halteh@gmail.com';
$DATA_DIR  = dirname(__DIR__) . '/wein-submissions';   // not web-accessible
if (!is_dir($DATA_DIR)) @mkdir($DATA_DIR, 0700, true);

// Retention (see /privacy.html): rate-limit records are deleted after 24 hours,
// submissions after 12 months.
foreach (glob($DATA_DIR . '/rate-*.json') ?: [] as $f) if (@filemtime($f) < time() - 86400) @unlink($f);
$SUBS = $DATA_DIR . '/submissions.jsonl';
if (is_file($SUBS) && @filemtime($DATA_DIR . '/.purged') < time() - 86400) {
  $keep = [];
  foreach (file($SUBS, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    $r = json_decode($line, true);
    if (!$r || strtotime($r['received'] ?? 'now') >= strtotime('-12 months')) $keep[] = $line;
  }
  @file_put_contents($SUBS, $keep ? implode("\n", $keep) . "\n" : '', LOCK_EX);
  @touch($DATA_DIR . '/.purged');
}

// Spam checks: hidden field must be empty, and the form must not be sent instantly.
if (!empty($_POST['website'])) out(200, ['ok' => true]);
$ts = (int)($_POST['ts'] ?? 0);
if ($ts > 0 && (round(microtime(true) * 1000) - $ts) < 4000) out(429, ['ok' => false, 'error' => 'That was quick! Please wait a few seconds and try again.']);

// Rate limit: 5 submissions per IP per hour.
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$rl = $DATA_DIR . '/rate-' . md5($ip) . '.json';
$now = time();
$hits = is_file($rl) ? array_filter(json_decode(file_get_contents($rl), true) ?: [], fn($t) => $t > $now - 3600) : [];
if (count($hits) >= 5) out(429, ['ok' => false, 'error' => 'Too many submissions. Please try again later or message us.']);
$hits[] = $now; @file_put_contents($rl, json_encode(array_values($hits)), LOCK_EX);

function field($k, $max) { return mb_substr(trim(strip_tags((string)($_POST[$k] ?? ''))), 0, $max); }
$s = [
  'name'     => field('name', 120),
  'category' => field('category', 40),
  'start'    => field('start', 10),
  'end'      => field('end', 10),
  'time'     => field('time', 40),
  'venue'    => field('venue', 120),
  'price'    => field('price', 60),
  'link'     => field('link', 300),
  'desc'     => field('desc', 600),
  'org'      => field('org', 100),
  'phone'    => field('phone', 30),
  'email'    => field('email', 120),
];
if (($_POST['consent'] ?? '') !== 'yes') out(400, ['ok' => false, 'error' => 'Please tick the box to agree to the Terms and Privacy Policy.']);
foreach (['name' => 'event name', 'start' => 'start date', 'venue' => 'venue', 'desc' => 'description', 'org' => 'your name', 'phone' => 'phone'] as $k => $label)
  if ($s[$k] === '') out(400, ['ok' => false, 'error' => "Please add the $label."]);
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s['start'])) out(400, ['ok' => false, 'error' => 'Please pick a valid start date.']);
if ($s['end'] !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $s['end'])) $s['end'] = '';
if ($s['link'] !== '' && !filter_var($s['link'], FILTER_VALIDATE_URL)) $s['link'] = '';
if ($s['email'] !== '' && !filter_var($s['email'], FILTER_VALIDATE_EMAIL)) $s['email'] = '';

$s['id'] = date('Ymd-His') . '-' . substr(md5(uniqid('', true)), 0, 6);
$s['received'] = date('c');
$s['status'] = 'pending';
$s['consent'] = 'Agreed to Terms and Privacy Policy (18+, authorised to share) at ' . $s['received'];

if (@file_put_contents($SUBS, json_encode($s, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX) === false)
  out(500, ['ok' => false, 'error' => 'Could not save right now. Please try again.']);

$lines = [];
foreach (['name' => 'Event', 'category' => 'Type', 'start' => 'Start', 'end' => 'End', 'time' => 'Time', 'venue' => 'Venue', 'price' => 'Price', 'link' => 'Link', 'desc' => 'Description', 'org' => 'Organiser', 'phone' => 'Phone/WhatsApp', 'email' => 'Email'] as $k => $label)
  if ($s[$k] !== '') $lines[] = "$label: " . $s[$k];
$body = "New event submitted on weinjo.com (ID {$s['id']}):\n\n" . implode("\n", $lines) . "\n\nReply to the organiser, then add it to data.json if approved.";
$headers = "From: Wein? <no-reply@weinjo.com>\r\nContent-Type: text/plain; charset=UTF-8\r\n";
if ($s['email'] !== '') $headers .= "Reply-To: {$s['email']}\r\n";
@mail($NOTIFY_TO, '=?UTF-8?B?' . base64_encode('New Wein event: ' . $s['name']) . '?=', $body, $headers);

out(200, ['ok' => true, 'id' => $s['id']]);
