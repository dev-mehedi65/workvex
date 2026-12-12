<?php
// দৈনিক খরচ খাতা — সার্ভার (PHP + MySQL)। এই ফাইল বদলানোর দরকার নেই।
declare(strict_types=1);
date_default_timezone_set('Asia/Dhaka');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
require __DIR__ . '/config.php';
$SMS_API_URL = $SMS_API_URL ?? '';
$SMS_API_KEY = $SMS_API_KEY ?? '';
$SMS_SENDER = $SMS_SENDER ?? '';

const TABLES = ['Bills','Receipts','Advances','Transfers','Projects','Attendance','Leaves','OfficeExp','Payroll','WorkLog','Track','Notif','Ledger','Inventory','StockMove','CBills'];
const PRIV_KEYS = ['banks','parties','opening','minCash','phones','remind','remindLast','remindDone','finMeta'];

class AppErr extends Exception {}
function fail(string $m): void { throw new AppErr($m); }

// ---------------- database ----------------
function db(): PDO {
  static $pdo = null; global $DB_HOST, $DB_NAME, $DB_USER, $DB_PASS, $DB_DSN;
  if ($pdo) return $pdo;
  if ($DB_DSN) $pdo = new PDO($DB_DSN);
  else {
    if (strpos($DB_NAME, 'PASTE') === 0) fail('config.php ফাইলে ডেটাবেসের নাম, ইউজার আর পাসওয়ার্ড বসান।');
    $pdo = new PDO("mysql:host=$DB_HOST;dbname=$DB_NAME;charset=utf8mb4", $DB_USER, $DB_PASS);
  }
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
  install($pdo);
  migrate($pdo);
  ensureGpsTables($pdo);
  ensureFinTables($pdo);
  return $pdo;
}
function migrate(PDO $p): void {
  $my = $p->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
  $eng = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
  $ai = $my ? 'BIGINT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
  try { $p->exec("CREATE TABLE IF NOT EXISTS k_audit (seq $ai, ts BIGINT, uid VARCHAR(40), name VARCHAR(190), action VARCHAR(80), detail VARCHAR(600), ip VARCHAR(60))$eng"); } catch (Throwable $e) {}
  try { $p->exec("CREATE TABLE IF NOT EXISTS k_throttle (k VARCHAR(190) PRIMARY KEY, n INT DEFAULT 0, until BIGINT DEFAULT 0)$eng"); } catch (Throwable $e) {}
  try { $p->query('SELECT access FROM k_users LIMIT 1'); } catch (Throwable $e) { try { $p->exec("ALTER TABLE k_users ADD COLUMN access VARCHAR(400) DEFAULT ''"); } catch (Throwable $e2) {} }
  try { $p->query('SELECT reset_code, reset_exp, email, status, invite_hash, invite_exp, avatar, phone FROM k_users LIMIT 1'); return; } catch (Throwable $e) {}
  foreach (["reset_code VARCHAR(64) DEFAULT ''", "reset_exp BIGINT DEFAULT 0", "email VARCHAR(190) DEFAULT ''", "status VARCHAR(20) DEFAULT 'active'", "invite_hash VARCHAR(64) DEFAULT ''", "invite_exp BIGINT DEFAULT 0", "avatar VARCHAR(50) DEFAULT ''", "phone VARCHAR(40) DEFAULT ''"] as $col) {
    try { $p->exec('ALTER TABLE k_users ADD COLUMN ' . $col); } catch (Throwable $e) {}
  }
}
function isMy(): bool { return db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'; }
function install(PDO $p): void {
  try { $p->query('SELECT 1 FROM k_config LIMIT 1'); return; } catch (Throwable $e) {}
  $my = $p->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
  $eng = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
  $ai = $my ? 'BIGINT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
  $big = $my ? 'LONGTEXT' : 'TEXT';
  $p->exec("CREATE TABLE IF NOT EXISTS k_users (id VARCHAR(40) PRIMARY KEY, name VARCHAR(190) NOT NULL, pin_hash VARCHAR(255) NOT NULL, role VARCHAR(20) NOT NULL DEFAULT 'worker', rate DECIMAL(14,2) DEFAULT 0, salary DECIMAL(14,2) DEFAULT 0, created_at BIGINT)$eng");
  $p->exec("CREATE TABLE IF NOT EXISTS k_sessions (token VARCHAR(64) PRIMARY KEY, uid VARCHAR(40) NOT NULL, exp BIGINT NOT NULL)$eng");
  $p->exec("CREATE TABLE IF NOT EXISTS k_config (k VARCHAR(100) PRIMARY KEY, v $big)$eng");
  $p->exec("CREATE TABLE IF NOT EXISTS k_records (seq $ai, tbl VARCHAR(40) NOT NULL, id VARCHAR(80) NOT NULL, data $big NOT NULL, updated_at BIGINT)$eng");
  try { $p->exec("CREATE UNIQUE INDEX k_records_tbl_id ON k_records (tbl, id)"); } catch (Throwable $e) {}
  $p->exec("CREATE TABLE IF NOT EXISTS k_photos (id VARCHAR(40) PRIMARY KEY, mime VARCHAR(60), b64 $big NOT NULL, created_at BIGINT)$eng");
}
function q(string $sql, array $a = []): PDOStatement { $s = db()->prepare($sql); $s->execute($a); return $s; }
// হিসাব (Finance): Business Accounts xlsx থেকে আনা ডেটা — আলাদা relational টেবিলে
function ensureFinTables(PDO $p): void {
  $my = $p->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
  $eng = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
  $ai = $my ? 'BIGINT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
  $txt = $my ? 'TEXT' : 'TEXT';
  $p->exec("CREATE TABLE IF NOT EXISTS k_fin_accounts (name VARCHAR(190) PRIMARY KEY, code VARCHAR(20), grp VARCHAR(60), type VARCHAR(20), sort INT)$eng");
  $p->exec("CREATE TABLE IF NOT EXISTS k_fin_parties (name VARCHAR(190) PRIMARY KEY, type VARCHAR(40), phone VARCHAR(60), address VARCHAR(255))$eng");
  $p->exec("CREATE TABLE IF NOT EXISTS k_fin_subheads (id $ai, head VARCHAR(190) NOT NULL, name VARCHAR(190) NOT NULL)$eng");
  $p->exec("CREATE TABLE IF NOT EXISTS k_fin_entries (id $ai, book VARCHAR(10) NOT NULL, row_no INT, date VARCHAR(10) NOT NULL, vno VARCHAR(60), ctype VARCHAR(30), acc VARCHAR(190), head VARCHAR(190), sub VARCHAR(190), party VARCHAR(190), note $txt, rec DECIMAL(16,2) DEFAULT 0, pay DECIMAL(16,2) DEFAULT 0, amount DECIMAL(16,2) DEFAULT 0)$eng");
  try { $p->exec('CREATE INDEX k_fin_entries_date ON k_fin_entries (date)'); } catch (Throwable $e) {}
}
function ensureGpsTables(PDO $p): void {
  $my = $p->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
  $eng = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
  $p->exec("CREATE TABLE IF NOT EXISTS k_gps_sessions (
    id VARCHAR(80) PRIMARY KEY, user_id VARCHAR(40) NOT NULL, attendance_id VARCHAR(80) NOT NULL,
    started_at BIGINT NOT NULL, ended_at BIGINT NULL, status VARCHAR(16) NOT NULL DEFAULT 'active',
    last_lat DOUBLE NULL, last_lng DOUBLE NULL, last_accuracy DOUBLE NULL, last_ts BIGINT NULL
  )$eng");
  $p->exec("CREATE TABLE IF NOT EXISTS k_gps_points (
    id VARCHAR(80) PRIMARY KEY, session_id VARCHAR(80) NOT NULL, user_id VARCHAR(40) NOT NULL,
    ts BIGINT NOT NULL, lat DOUBLE NOT NULL, lng DOUBLE NOT NULL, accuracy DOUBLE NOT NULL DEFAULT 0,
    speed DOUBLE NULL, bearing DOUBLE NULL, mocked TINYINT NOT NULL DEFAULT 0, created_at BIGINT NOT NULL
  )$eng");
  try { $p->exec('CREATE INDEX k_gps_user_status ON k_gps_sessions (user_id, status)'); } catch (Throwable $e) {}
  try { $p->exec('CREATE INDEX k_gps_session_ts ON k_gps_points (session_id, ts)'); } catch (Throwable $e) {}
  try { $p->exec('CREATE INDEX k_gps_user_ts ON k_gps_points (user_id, ts)'); } catch (Throwable $e) {}
  // কাজ চলাকালে GPS যতক্ষণ বন্ধ ছিল
  $p->exec("CREATE TABLE IF NOT EXISTS k_gps_gaps (id VARCHAR(80) PRIMARY KEY, session_id VARCHAR(80) NOT NULL, user_id VARCHAR(40) NOT NULL, from_ts BIGINT NOT NULL, to_ts BIGINT NOT NULL)$eng");
}

// ---------------- ভুল চেষ্টার সীমা (brute-force protection) ----------------
function clientIp(): string { return (string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'); }
function thrCheck(string $k, int $max = 5): void {
  try { $r = q('SELECT n, until FROM k_throttle WHERE k=?', [$k])->fetch(); } catch (Throwable $e) { return; }
  if ($r && (int) $r['n'] >= $max && (int) $r['until'] > now_()['ts']) fail('অনেকবার ভুল হয়েছে — ১৫ মিনিট পরে আবার চেষ্টা করুন।');
}
function thrFail(string $k): void {
  try {
    $r = q('SELECT n, until FROM k_throttle WHERE k=?', [$k])->fetch(); $now = now_()['ts'];
    $n = ($r && (int) $r['until'] > $now) ? (int) $r['n'] + 1 : 1;
    if ($r) q('UPDATE k_throttle SET n=?, until=? WHERE k=?', [$n, $now + 15 * 60000, $k]);
    else q('INSERT INTO k_throttle (k, n, until) VALUES (?,?,?)', [$k, $n, $now + 15 * 60000]);
    q('DELETE FROM k_throttle WHERE until < ?', [$now - 86400000]);
  } catch (Throwable $e) {}
}
function thrClear(string $k): void { try { q('DELETE FROM k_throttle WHERE k=?', [$k]); } catch (Throwable $e) {} }

// ---------------- helpers ----------------
function now_(): array { return ['date' => date('Y-m-d'), 'time' => date('H:i'), 'ts' => (int) round(microtime(true) * 1000)]; }
function rid(string $p): string { return $p . strtoupper(bin2hex(random_bytes(5))); }
function cfg(): array { $o = []; foreach (q('SELECT k, v FROM k_config')->fetchAll() as $r) $o[$r['k']] = json_decode((string) $r['v'], true); return $o; }
function setCfg(string $k, $v): void {
  $j = json_encode($v, JSON_UNESCAPED_UNICODE);
  if (q('SELECT 1 FROM k_config WHERE k=?', [$k])->fetch()) q('UPDATE k_config SET v=? WHERE k=?', [$j, $k]);
  else q('INSERT INTO k_config (k, v) VALUES (?, ?)', [$k, $j]);
}
function rows(string $t): array { return array_map(fn($r) => json_decode($r['data'], true), q('SELECT data FROM k_records WHERE tbl=? ORDER BY seq', [$t])->fetchAll()); }
function getRec(string $t, string $id): ?array { $r = q('SELECT data FROM k_records WHERE tbl=? AND id=?', [$t, $id])->fetch(); return $r ? json_decode($r['data'], true) : null; }
function putRec(string $t, array $o): void {
  $j = json_encode($o, JSON_UNESCAPED_UNICODE); $now = now_()['ts'];
  if (q('SELECT 1 FROM k_records WHERE tbl=? AND id=?', [$t, (string) $o['id']])->fetch())
    q('UPDATE k_records SET data=?, updated_at=? WHERE tbl=? AND id=?', [$j, $now, $t, (string) $o['id']]);
  else q('INSERT INTO k_records (tbl, id, data, updated_at) VALUES (?,?,?,?)', [$t, (string) $o['id'], $j, $now]);
}
function delRec(string $t, string $id): void { q('DELETE FROM k_records WHERE tbl=? AND id=?', [$t, $id]); }
function users_(): array {
  return array_map(fn($u) => ['id' => $u['id'], 'name' => $u['name'], 'role' => $u['role'], 'pin_hash' => $u['pin_hash'], 'rate' => (float) $u['rate'], 'salary' => (float) $u['salary'],
    'email' => (string) ($u['email'] ?? ''), 'status' => (string) ($u['status'] ?? 'active') ?: 'active', 'invite_exp' => (int) ($u['invite_exp'] ?? 0), 'reset_code' => (string) ($u['reset_code'] ?? ''), 'reset_exp' => (int) ($u['reset_exp'] ?? 0), 'avatar' => (string) ($u['avatar'] ?? ''), 'phone' => (string) ($u['phone'] ?? ''), 'access' => array_values((array) (json_decode((string) ($u['access'] ?? ''), true) ?: []))],
    q('SELECT * FROM k_users ORDER BY name')->fetchAll());
}
function usersPublic(): array { return array_map(fn($u) => ['id' => $u['id'], 'name' => $u['name'], 'role' => $u['role'], 'rate' => $u['rate'], 'salary' => $u['salary'], 'email' => $u['email'], 'status' => $u['status'], 'avatar' => $u['avatar'] ?? '', 'phone' => $u['phone'] ?? '', 'access' => $u['access'] ?? []], users_()); }

// ---------------- sessions ----------------
function session_($token): array {
  if (!$token || !is_string($token)) fail('LOGIN');
  $s = q('SELECT * FROM k_sessions WHERE token=?', [$token])->fetch();
  if (!$s) fail('LOGIN');
  if ((int) $s['exp'] < now_()['ts']) { q('DELETE FROM k_sessions WHERE token=?', [$token]); fail('LOGIN'); }
  $u = q('SELECT * FROM k_users WHERE id=?', [$s['uid']])->fetch();
  if (!$u) fail('LOGIN');
  // সীমিত সেশন: মেয়াদ শেষের ৭ দিনের মধ্যে সক্রিয় থাকলে আরও ৩০ দিন বাড়বে।
  if ((int) $s['exp'] - now_()['ts'] < 7 * 86400000) { try { q('UPDATE k_sessions SET exp=? WHERE token=?', [now_()['ts'] + 30 * 86400000, $token]); } catch (Throwable $e) {} }
  return ['id' => $u['id'], 'name' => $u['name'], 'role' => $u['role'], 'rate' => (float) $u['rate'], 'salary' => (float) $u['salary'], 'avatar' => (string) ($u['avatar'] ?? ''), 'phone' => (string) ($u['phone'] ?? ''), 'email' => (string) ($u['email'] ?? ''), 'access' => array_values((array) (json_decode((string) ($u['access'] ?? ''), true) ?: [])), 'admin' => in_array($u['role'], ['owner', 'manager'], true)];
}
function needAdmin(array $me): void { if (!$me['admin']) fail('এই কাজের অনুমতি আপনার নেই।'); }
// ---------------- audit log ----------------
function audit(?array $me, string $action, string $detail = ''): void {
  try {
    $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? ($_SERVER['REMOTE_ADDR'] ?? '');
    if (is_string($ip)) $ip = trim(explode(',', $ip)[0]);
    q('INSERT INTO k_audit (ts, uid, name, action, detail, ip) VALUES (?,?,?,?,?,?)',
      [now_()['ts'], (string) ($me['id'] ?? ''), (string) ($me['name'] ?? ''), mb_substr($action, 0, 80), mb_substr((string) $detail, 0, 500), (string) $ip]);
    // পুরনো লগ ছেঁটে রাখা — সর্বশেষ ~5000 এন্ট্রি
    try { q('DELETE FROM k_audit WHERE seq <= (SELECT m FROM (SELECT MAX(seq)-5000 m FROM k_audit) x)'); } catch (Throwable $e) {}
  } catch (Throwable $e) {}
}
function auditLog($t) {
  needAdmin(session_($t));
  $rows = q('SELECT ts, name, action, detail, ip FROM k_audit ORDER BY seq DESC LIMIT 300')->fetchAll();
  return array_map(fn($r) => ['ts' => (int) $r['ts'], 'name' => (string) $r['name'], 'action' => (string) $r['action'], 'detail' => (string) $r['detail'], 'ip' => (string) $r['ip']], $rows);
}
// ক্লায়েন্ট থেকে ব্যবসায়িক ঘটনা লগ করা (পেমেন্ট, অনুমোদন ইত্যাদি)
function logAudit($t, $action, $detail = '') { $me = session_($t); audit($me, 'app:' . mb_substr((string) $action, 0, 70), (string) $detail); return ['ok' => true]; }
// রিস্টোরের আগে অ্যাডমিন পাসওয়ার্ড যাচাই (+ লগ)
function verifyAdmin($t, $pass) { $me = session_($t); needAdmin($me); adminPassOk($me, $pass); audit($me, 'app:restore', 'ব্যাকআপ থেকে রিস্টোর শুরু'); return ['ok' => true]; }
// গুরুত্বপূর্ণ (ধ্বংসাত্মক) কাজের আগে অ্যাডমিন পাসওয়ার্ড যাচাই
function adminPassOk(array $me, $pass): void {
  $u = q('SELECT pin_hash FROM k_users WHERE id=?', [$me['id']])->fetch();
  if (!$u || !$u['pin_hash'] || !password_verify((string) $pass, $u['pin_hash'])) { usleep(500000); fail('অ্যাডমিন পাসওয়ার্ড ভুল।'); }
}

function seed(): void {
  if (q('SELECT 1 FROM k_config LIMIT 1')->fetch()) return;
  $d = [
    'projects' => ['puja campaign'], 'categories' => ['মালামাল','শ্রমিক মজুরি','যাতায়াত','খাবার','ভাড়া','মেরামত','অন্যান্য'],
    'banks' => [['name' => 'Green Tools (NRBC)', 'opening' => 5000], ['name' => 'ORIGIN', 'opening' => 3000], ['name' => 'Trend', 'opening' => 10000], ['name' => 'Axis', 'opening' => 5000]],
    'parties' => [], 'opening' => 0, 'limit' => 0, 'minCash' => 0, 'autoApprove' => 0, 'workerLimit' => 0, 'requirePhoto' => true,
    'workStart' => '09:00', 'leavePool' => 20, 'offFridays' => [1, 3], 'holidays' => [],
  ];
  foreach ($d as $k => $v) setCfg($k, $v);
  // Production seed-এ কোনো কাল্পনিক financial transaction বা project যোগ করা হবে না।
}

// ---------------- API functions ----------------
function appInfo() { global $SETUP_CODE; return ['needsSetup' => !q('SELECT 1 FROM k_users LIMIT 1')->fetch(), 'setupReady' => $SETUP_CODE && strpos($SETUP_CODE, 'PASTE') !== 0]; }

function newSession(string $uid): string {
  $tok = bin2hex(random_bytes(24));
  q('INSERT INTO k_sessions (token, uid, exp) VALUES (?,?,?)', [$tok, $uid, now_()['ts'] + 30 * 86400000]);
  q('DELETE FROM k_sessions WHERE exp < ?', [now_()['ts']]);
  return $tok;
}
function checkPass(string $p): void { if (mb_strlen($p) < 6) fail('পাসওয়ার্ড কমপক্ষে ৬ অক্ষরের দিন।'); }
function cleanEmail($e): string { $e = mb_strtolower(trim((string) $e)); if (!filter_var($e, FILTER_VALIDATE_EMAIL)) fail('সঠিক ইমেইল দিন।'); return $e; }
function findUser(string $idOrEmail): ?array { $k = mb_strtolower(trim($idOrEmail)); foreach (users_() as $u) if ($u['email'] === $k || mb_strtolower($u['name']) === $k) return $u; return null; }

// প্রথমবার: শুধু config.php-র গোপন কোড জানলে মালিক অ্যাকাউন্ট খোলা যাবে
function setup($code, $name, $email, $pass) {
  global $SETUP_CODE;
  if (q('SELECT 1 FROM k_users LIMIT 1')->fetch()) fail('অ্যাপ আগেই চালু হয়েছে — লগইন করুন।');
  if (!$SETUP_CODE || strpos($SETUP_CODE, 'PASTE') === 0) fail('আগে config.php-তে SETUP_CODE বসান।');
  if (!hash_equals((string) $SETUP_CODE, trim((string) $code))) { usleep(800000); fail('সেটআপ কোড ভুল।'); }
  $name = trim((string) $name); if ($name === '') fail('নাম দিন।');
  $email = cleanEmail($email); checkPass((string) $pass);
  $id = rid('U');
  q("INSERT INTO k_users (id, name, pin_hash, role, created_at, email, status) VALUES (?,?,?,?,?,?, 'active')", [$id, $name, password_hash((string) $pass, PASSWORD_DEFAULT), 'owner', now_()['ts'], $email]);
  seed();
  $tok = newSession($id); return ['token' => $tok, 'data' => getData($tok)];
}

function login($idOrEmail, $pass) {
  $idOrEmail = trim((string) $idOrEmail); $pass = (string) $pass;
  if ($idOrEmail === '' || $pass === '') fail('ইমেইল আর পাসওয়ার্ড দিন।');
  $kU = 'login:' . mb_strtolower($idOrEmail); $kI = 'ip:' . clientIp();
  thrCheck($kU, 5); thrCheck($kI, 20);
  $u = findUser($idOrEmail);
  if (!$u || $u['status'] !== 'active' || !$u['pin_hash'] || !password_verify($pass, $u['pin_hash'])) { thrFail($kU); thrFail($kI); usleep(600000); fail('ইমেইল বা পাসওয়ার্ড ভুল।'); }
  thrClear($kU);
  $tok = newSession($u['id']); audit(['id' => $u['id'], 'name' => $u['name']], 'login', 'লগইন (' . ($u['email'] ?? '') . ')'); return ['token' => $tok, 'data' => getData($tok)];
}

// ---------- আমন্ত্রণ (invite) ----------
function siteUrl(): string {
  global $SITE_URL;
  if ($SITE_URL) return rtrim($SITE_URL, '/') . '/';
  $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
  $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
  return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir . '/';
}
function sendMail(string $to, string $subject, string $body): bool {
  global $MAIL_FROM, $APP_NAME;
  if (!$to || !function_exists('mail')) return false;
  $from = $MAIL_FROM ?: ('no-reply@' . preg_replace('/^www\./', '', $_SERVER['HTTP_HOST'] ?? 'localhost'));
  $h = "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n" .
       'From: =?UTF-8?B?' . base64_encode($APP_NAME) . "?= <$from>\r\nReply-To: $from\r\n";
  return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $h, '-f' . $from);
}
function issueLink(array $u, string $kind): array {
  global $APP_NAME;
  $raw = bin2hex(random_bytes(24)); $hours = $kind === 'reset' ? 3 : 7 * 24;
  q('UPDATE k_users SET invite_hash=?, invite_exp=? WHERE id=?', [hash('sha256', $raw), now_()['ts'] + $hours * 3600000, $u['id']]);
  $link = siteUrl() . '?' . ($kind === 'reset' ? 'reset' : 'invite') . '=' . $raw;
  if ($kind === 'reset') {
    $sub = "$APP_NAME — পাসওয়ার্ড রিসেট";
    $body = "প্রিয় {$u['name']},\n\nনতুন পাসওয়ার্ড দিতে নিচের লিংকে যান (৩ ঘণ্টা কাজ করবে):\n$link\n\nআপনি না চাইলে এই ইমেইল উপেক্ষা করুন।";
  } else {
    $sub = "$APP_NAME — আপনাকে যুক্ত করা হয়েছে";
    $body = "প্রিয় {$u['name']},\n\n$APP_NAME-এ আপনাকে যুক্ত করা হয়েছে।\nনিচের লিংকে গিয়ে নিজের পাসওয়ার্ড দিন (লিংকটা ৭ দিন কাজ করবে, একবারই ব্যবহার করা যাবে):\n$link\n\nএরপর থেকে নিজের ইমেইল ({$u['email']}) আর পাসওয়ার্ড দিয়ে যেকোনো সময় লগইন করতে পারবেন:\n" . siteUrl() . "\n\nফোনে অ্যাপের মতো রাখতে: লিংক খুলে ব্রাউজারের মেনু থেকে \"Add to Home screen\" চাপুন।";
  }
  return ['link' => $link, 'mailed' => sendMail($u['email'], $sub, $body)];
}
function inviteUser($t, $d) {
  $me = session_($t); needAdmin($me); $d = (array) $d;
  $name = trim((string) ($d['name'] ?? '')); if ($name === '') fail('নাম দিন।');
  $email = cleanEmail($d['email'] ?? '');
  $role = in_array($d['role'] ?? '', ['owner', 'manager', 'worker'], true) ? $d['role'] : 'worker';
  if ($role === 'owner' && $me['role'] !== 'owner') fail('শুধু মালিক আরেকজন মালিক যোগ করতে পারেন।');
  $num = fn($k) => (isset($d[$k]) && trim((string) $d[$k]) !== '') ? (float) $d[$k] : null;
  $byEmail = null; $byName = null;
  foreach (users_() as $x) { if ($x['email'] === $email) $byEmail = $x; if (mb_strtolower($x['name']) === mb_strtolower($name)) $byName = $x; }
  $ex = $byEmail ?: ($byName && !$byName['email'] ? $byName : null);
  if (!$ex && $byName) fail('এই নামে আরেকজন আছেন — নামের সাথে কিছু যোগ করুন (যেমন: রহিম ২)।');
  if ($ex) {
    if ($ex['role'] === 'owner' && $me['role'] !== 'owner') fail('ম্যানেজিং পার্টনারের তথ্য শুধু আরেকজন ম্যানেজিং পার্টনার বদলাতে পারেন।');
    if ($ex['role'] === 'owner' && $role !== 'owner' && !q("SELECT 1 FROM k_users WHERE role='owner' AND id<>?", [$ex['id']])->fetch()) fail('অন্তত একজন মালিক থাকতে হবে।');
    q('UPDATE k_users SET name=?, email=?, role=?, rate=?, salary=? WHERE id=?', [$name, $email, $role, $num('rate') ?? $ex['rate'], $num('salary') ?? $ex['salary'], $ex['id']]);
    $u = findUser($email);
    if ($u['status'] === 'active' && $u['pin_hash']) return ['users' => usersPublic(), 'updated' => true];
  } else {
    $id = rid('U');
    q("INSERT INTO k_users (id, name, pin_hash, role, rate, salary, created_at, email, status) VALUES (?,?,?,?,?,?,?,?, 'invited')", [$id, $name, '', $role, $num('rate') ?? 0, $num('salary') ?? 0, now_()['ts'], $email]);
    $u = findUser($email);
  }
  $r = issueLink($u, 'invite');
  return ['users' => usersPublic(), 'link' => $r['link'], 'mailed' => $r['mailed'], 'email' => $email];
}
function resendInvite($t, $uid) {
  needAdmin(session_($t)); $u = null; foreach (users_() as $x) if ($x['id'] === $uid) $u = $x;
  if (!$u) fail('পাওয়া যায়নি'); if (!$u['email']) fail('এই সদস্যের ইমেইল নেই — আগে ইমেইল দিয়ে সেভ করুন।');
  $r = issueLink($u, $u['status'] === 'active' && $u['pin_hash'] ? 'reset' : 'invite');
  return ['link' => $r['link'], 'mailed' => $r['mailed'], 'email' => $u['email']];
}
function userByLink($raw): array {
  $h = hash('sha256', (string) $raw);
  $u = q('SELECT * FROM k_users WHERE invite_hash=? AND invite_hash<>\'\'', [$h])->fetch();
  if (!$u || (int) $u['invite_exp'] < now_()['ts']) fail('লিংকটার মেয়াদ শেষ বা আগেই ব্যবহার হয়েছে — অ্যাডমিনকে আবার পাঠাতে বলুন।');
  return $u;
}
function inviteInfo($raw) { $u = userByLink($raw); return ['name' => $u['name'], 'email' => $u['email'], 'reset' => ($u['status'] ?? '') === 'active']; }
function acceptInvite($raw, $pass) {
  $u = userByLink($raw); checkPass((string) $pass);
  q("UPDATE k_users SET pin_hash=?, status='active', invite_hash='', invite_exp=0 WHERE id=?", [password_hash((string) $pass, PASSWORD_DEFAULT), $u['id']]);
  q('DELETE FROM k_sessions WHERE uid=?', [$u['id']]);
  $tok = newSession($u['id']); return ['token' => $tok, 'data' => getData($tok)];
}
function forgotPassword($email) {
  $e = mb_strtolower(trim((string) $email)); usleep(300000);
  foreach (users_() as $u) {
    if ($u['email'] === $e && $u['status'] === 'active') {
      if ($u['invite_exp'] - 3 * 3600000 + 5 * 60000 > now_()['ts']) return true;   // ৫ মিনিটে একবার
      issueLink($u, 'reset'); break;
    }
  }
  return true;   // কারও ইমেইল আছে কি না বাইরে থেকে বোঝা যাবে না
}
function sendSms(string $phone, string $text): bool {
  global $SMS_API_URL, $SMS_API_KEY, $SMS_SENDER;
  $url = $SMS_API_URL ?? ''; if ($url === '' || $phone === '') return false;
  $url = str_replace(['{phone}', '{text}', '{key}', '{sender}'],
    [rawurlencode($phone), rawurlencode($text), rawurlencode($SMS_API_KEY ?? ''), rawurlencode($SMS_SENDER ?? '')], $url);
  if (function_exists('curl_init')) {
    $ch = curl_init($url); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
    curl_exec($ch); $ok = curl_errno($ch) === 0 && (int) curl_getinfo($ch, CURLINFO_HTTP_CODE) < 400; curl_close($ch); return $ok;
  }
  return @file_get_contents($url) !== false;
}
function phoneToUser(string $phone) {
  $dig = fn($x) => substr(preg_replace('/\D/', '', (string) $x), -11);
  $t = $dig($phone); if ($t === '') return null;
  $phones = (array) (cfg()['phones'] ?? []);
  foreach ($phones as $uid => $ph) if ($dig($ph) === $t) { foreach (users_() as $u) if ($u['id'] === $uid) return $u; }
  return null;
}
function sendResetCode($ident, $via) {
  usleep(250000); $ident = trim((string) $ident); $via = ($via === 'phone') ? 'phone' : 'email';
  $u = $via === 'phone' ? phoneToUser($ident) : findUser(mb_strtolower($ident));
  if ($u && ($u['status'] ?? '') === 'active') {
    if ((int) ($u['reset_exp'] ?? 0) - 10 * 60000 + 60000 > now_()['ts']) return ['ok' => true]; // ১ মিনিটে একবার
    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    q('UPDATE k_users SET reset_code=?, reset_exp=? WHERE id=?', [hash('sha256', $code), now_()['ts'] + 10 * 60000, $u['id']]); thrClear('rc:' . $u['id']);
    global $APP_NAME;
    if ($via === 'phone') { $phones = (array) (cfg()['phones'] ?? []); $ph = (string) ($phones[$u['id']] ?? ''); if ($ph) sendSms($ph, "$APP_NAME code: $code (10 min)"); }
    else if (!empty($u['email'])) sendMail($u['email'], "$APP_NAME — রিসেট কোড", "প্রিয় {$u['name']},\n\nআপনার পাসওয়ার্ড রিসেট কোড: $code\nকোডটি ১০ মিনিট কাজ করবে। আপনি না চাইলে উপেক্ষা করুন।");
  }
  return ['ok' => true];
}
function resetWithCode($ident, $code, $pass) {
  $ident = trim((string) $ident); $code = trim((string) $code);
  $u = findUser(mb_strtolower($ident)); if (!$u) $u = phoneToUser($ident);
  thrCheck('ip:' . clientIp(), 20);
  if ($u) thrCheck('rc:' . $u['id'], 5);
  if (!$u || empty($u['reset_code']) || !hash_equals($u['reset_code'], hash('sha256', $code)) || (int) $u['reset_exp'] < now_()['ts']) {
    thrFail('ip:' . clientIp());
    if ($u) { thrFail('rc:' . $u['id']);
      // ৫ বার ভুল হলে কোডটাই বাতিল — নতুন কোড নিতে হবে
      $r = q('SELECT n FROM k_throttle WHERE k=?', ['rc:' . $u['id']])->fetch(); if ($r && (int) $r['n'] >= 5) q("UPDATE k_users SET reset_code='', reset_exp=0 WHERE id=?", [$u['id']]); }
    usleep(400000); fail('কোড ভুল বা মেয়াদ শেষ।');
  }
  thrClear('rc:' . $u['id']);
  checkPass((string) $pass);
  q("UPDATE k_users SET pin_hash=?, status='active', reset_code='', reset_exp=0, invite_hash='', invite_exp=0 WHERE id=?",
    [password_hash((string) $pass, PASSWORD_DEFAULT), $u['id']]);
  q('DELETE FROM k_sessions WHERE uid=?', [$u['id']]);
  $tok = newSession($u['id']); return ['token' => $tok, 'data' => getData($tok)];
}
function saveUser($t, $u) { $u = (array) $u; $r = inviteUser($t, $u); return $r['users']; }
function setAccess($t, $uid, $tabs) {
  $me = session_($t); needAdmin($me);
  $u = q('SELECT * FROM k_users WHERE id=?', [(string) $uid])->fetch(); if (!$u) fail('ইউজার নেই');
  $allow = ['dash','att','add','supp','bills','proj','cbill','inv','report','office','cash','bank','workers'];
  $tabs = array_values(array_unique(array_filter(array_map('strval', (array) $tabs), fn($x) => in_array($x, $allow, true))));
  q('UPDATE k_users SET access=? WHERE id=?', [json_encode($tabs), (string) $uid]);
  audit($me, 'user:access', ($u['name'] ?? '') . ' → ' . (count($tabs) ? implode(',', $tabs) : 'default'));
  return usersPublic();
}
function removeUser($t, $id) {
  $me = session_($t); needAdmin($me);
  if ($id === $me['id']) fail('নিজেকে সরানো যাবে না।');
  $target = q('SELECT role, name FROM k_users WHERE id=?', [(string) $id])->fetch(); if (!$target) fail('ইউজার নেই');
  if ($target['role'] === 'owner' && $me['role'] !== 'owner') fail('ম্যানেজিং পার্টনারকে শুধু আরেকজন ম্যানেজিং পার্টনার সরাতে পারেন।');
  if (!q("SELECT 1 FROM k_users WHERE role='owner' AND id<>?", [(string) $id])->fetch()) fail('অন্তত একজন মালিক থাকতে হবে।');
  q('DELETE FROM k_users WHERE id=?', [(string) $id]); q('DELETE FROM k_sessions WHERE uid=?', [(string) $id]);
  audit($me, 'user:remove', 'ইউজার সরানো: ' . $target['name'] . ' (' . $id . ')');
  return usersPublic();
}
// ---------- হিসাব (Finance) ----------
// xlsx-ই মূল হিসাব: প্রতিবার ইমপোর্টে আগের সব ফিনান্স ডেটা মুছে xlsx-এর পুরো ছবিটা বসে (ফাইলে কিছু লেখা হয় না)
function finSave($t, $d, $opts = []) {
  $me = session_($t); needAdmin($me); $d = (array) $d; $opts = (array) $opts;
  $acc = (array) ($d['accounts'] ?? []); $par = (array) ($d['parties'] ?? []); $sub = (array) ($d['subheads'] ?? []); $ent = (array) ($d['entries'] ?? []); $meta = (array) ($d['meta'] ?? []);
  if (!$acc || !$ent) fail('xlsx থেকে কোনো হিসাব বা এন্ট্রি পাওয়া যায়নি।');
  if (count($ent) > 100000) fail('এন্ট্রি অনেক বেশি।');
  $s = fn($v, $n) => mb_substr(trim((string) ($v ?? '')), 0, $n);
  $m = fn($v) => round(is_numeric($v) ? (float) $v : 0, 2);
  $books = ['opening', 'cash', 'bank', 'credit', 'journal'];
  db()->beginTransaction();
  try {
    foreach (['k_fin_accounts', 'k_fin_parties', 'k_fin_subheads', 'k_fin_entries'] as $tb) q("DELETE FROM $tb");
    $i = 0; foreach ($acc as $a) { $a = (array) $a; $n = $s($a['name'] ?? '', 190); if ($n === '') continue;
      q('INSERT INTO k_fin_accounts (name, code, grp, type, sort) VALUES (?,?,?,?,?)', [$n, $s($a['code'] ?? '', 20), $s($a['grp'] ?? '', 60), $s($a['type'] ?? '', 20), $i++]); }
    foreach ($par as $p) { $p = (array) $p; $n = $s($p['name'] ?? '', 190); if ($n === '') continue;
      q('INSERT INTO k_fin_parties (name, type, phone, address) VALUES (?,?,?,?)', [$n, $s($p['type'] ?? '', 40), $s($p['phone'] ?? '', 60), $s($p['address'] ?? '', 255)]); }
    foreach ($sub as $x) { $x = (array) $x; q('INSERT INTO k_fin_subheads (head, name) VALUES (?,?)', [$s($x['head'] ?? '', 190), $s($x['name'] ?? '', 190)]); }
    $ins = db()->prepare('INSERT INTO k_fin_entries (book,row_no,date,vno,ctype,acc,head,sub,party,note,rec,pay,amount) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach ($ent as $e) { $e = (array) $e; $b = (string) ($e['book'] ?? ''); $dt = (string) ($e['date'] ?? '');
      if (!in_array($b, $books, true) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dt)) continue;
      $ins->execute([$b, (int) ($e['row'] ?? 0), $dt, $s($e['vno'] ?? '', 60), $s($e['ctype'] ?? '', 30), $s($e['acc'] ?? '', 190), $s($e['head'] ?? '', 190), $s($e['sub'] ?? '', 190), $s($e['party'] ?? '', 190), $s($e['note'] ?? '', 1000), $m($e['rec'] ?? 0), $m($e['pay'] ?? 0), $m($e['amount'] ?? 0)]); }
    $meta['importedAt'] = now_()['ts']; $meta['importedBy'] = $me['name']; $meta['counts'] = ['accounts' => count($acc), 'parties' => count($par), 'entries' => count($ent)];
    setCfg('finMeta', $meta);
    // সদস্যরা পার্টি পেমেন্ট দেওয়ার সময় xlsx-এর পার্টির নাম বাছতে পারবে; ম্যানেজমেন্টের নাম অফিস খরচে
    $pn = []; foreach ($par as $p) { $p = (array) $p; $n = trim((string) ($p['name'] ?? '')); if ($n !== '') $pn[] = $n; }
    setCfg('finParties', $pn); setCfg('finOwners', array_values(array_filter(array_map('strval', (array) ($meta['owners'] ?? [])))));
    // কোম্পানির নাম (রিপোর্টে) — xlsx-এর Setup থেকে
    if (!empty($opts['company']) && !empty($meta['company'])) { setCfg('company', (string) $meta['company']); if (!empty($meta['address'])) setCfg('companyAddr', (string) $meta['address']); }
    // বিল জমার খাত = xlsx-এর খরচের খাত (হুবহু)
    if (!empty($opts['categories'])) { $cats = []; foreach ($acc as $a) { $a = (array) $a; if (($a['type'] ?? '') === 'Expense' && trim((string) ($a['name'] ?? '')) !== '') $cats[] = trim((string) $a['name']); }
      if ($cats) setCfg('categories', $cats); }
    db()->commit();
  } catch (Throwable $e) { db()->rollBack(); throw $e; }
  audit($me, 'fin:import', ($meta['file'] ?? 'xlsx') . ' — ' . count($ent) . ' এন্ট্রি');
  return ['ok' => true, 'entries' => (int) q('SELECT COUNT(*) c FROM k_fin_entries')->fetch()['c']];
}
function finData($t) {
  $me = session_($t); needAdmin($me);
  $meta = cfg()['finMeta'] ?? null; if (!$meta) return ['empty' => true];
  $ent = array_map(function ($r) { foreach (['rec', 'pay', 'amount'] as $k) $r[$k] = (float) $r[$k]; $r['row'] = (int) $r['row_no']; unset($r['row_no'], $r['id']); return $r; },
    q('SELECT * FROM k_fin_entries ORDER BY date, id')->fetchAll());
  return ['meta' => $meta, 'accounts' => q('SELECT name, code, grp, type, sort FROM k_fin_accounts ORDER BY sort')->fetchAll(),
    'parties' => q('SELECT name, type, phone, address FROM k_fin_parties ORDER BY name')->fetchAll(),
    'subheads' => q('SELECT head, name FROM k_fin_subheads ORDER BY id')->fetchAll(), 'entries' => $ent];
}
function logout($t) {
  if (is_string($t) && $t !== '') {
    try { $me = session_($t); audit($me, 'logout', 'লগআউট'); } catch (Throwable $e) {}
    try { q('DELETE FROM k_sessions WHERE token=?', [$t]); } catch (Throwable $e) {}
  }
  return true;
}
function listUsers($t) { needAdmin(session_($t)); return usersPublic(); }
// প্রজেক্টের নাম বদল / দুটো প্রজেক্ট মেলানো — সব বিল, হাজিরা, জমা ইত্যাদিতেও নাম বদলে যায়
function renameProject($t, $old, $new) {
  $me = session_($t); needAdmin($me);
  $old = trim((string) $old); $new = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $new)));
  if ($old === '' || $new === '' || mb_strlen($new) > 80) fail('সঠিক প্রজেক্টের নাম দিন (৮০ অক্ষরের মধ্যে)।');
  if ($old === $new) return ['changed' => 0];
  $c = cfg(); $list = array_values((array) ($c['projects'] ?? []));
  if (!in_array($old, $list, true) && !array_filter(rows('Projects'), fn($p) => ($p['name'] ?? '') === $old)) fail('প্রজেক্ট পাওয়া যায়নি।');
  $merge = in_array($new, $list, true);
  db()->beginTransaction();
  try {
    $n = 0;
    foreach (TABLES as $tbl) {
      if ($tbl === 'Projects') continue;
      foreach (rows($tbl) as $r) { if (($r['project'] ?? null) === $old) { $r['project'] = $new; putRec($tbl, $r); $n++; } }
    }
    $pOld = null; $pNew = null;
    foreach (rows('Projects') as $p) { if (($p['name'] ?? '') === $old) $pOld = $p; if (($p['name'] ?? '') === $new) $pNew = $p; }
    if ($pOld && $pNew) {
      // মেলানো: নতুনটার খালি ঘরগুলো পুরনোটা থেকে পূরণ, তারপর পুরনোটা মুছে ফেলা
      foreach ($pOld as $k => $v) if ($k !== 'id' && $k !== 'name' && (!isset($pNew[$k]) || $pNew[$k] === '' || $pNew[$k] === 0 || $pNew[$k] === null)) $pNew[$k] = $v;
      putRec('Projects', $pNew); delRec('Projects', (string) $pOld['id']);
    } elseif ($pOld) { $pOld['name'] = $new; putRec('Projects', $pOld); }
    $list = array_values(array_filter($list, fn($x) => $x !== $old));
    if (!in_array($new, $list, true)) $list[] = $new;
    setCfg('projects', $list);
    db()->commit();
  } catch (Throwable $e) { db()->rollBack(); throw $e; }
  audit($me, 'project:' . ($merge ? 'merge' : 'rename'), $old . ' → ' . $new . ' (' . $n . ' রেকর্ড)');
  return ['changed' => $n, 'merged' => $merge];
}
function getData($t) {
  global $GEMINI_API_KEY;
  $me = session_($t); $adm = $me['admin']; $c = cfg();
  $supN = array_values(array_map(fn($p) => (string) ($p['name'] ?? ''), array_filter((array) ($c['parties'] ?? []), fn($p) => (($p['type'] ?? '') === 'supplier') && !empty($p['name']))));
  if (!$adm) { foreach (PRIV_KEYS as $k) unset($c[$k]); $c['supplierNames'] = $supN; }
  $mine = fn($list) => $adm ? $list : array_values(array_filter($list, fn($r) => ($r['userId'] ?? '') === $me['id']));
  return [
    'me' => $me, 'config' => (object) $c, 'now' => now_(), 'ai' => (bool) $GEMINI_API_KEY,
    'bills' => $adm ? rows('Bills') : array_values(array_filter(rows('Bills'), fn($b) => ($b['worker'] ?? '') === $me['name'] || ($b['createdBy'] ?? '') === $me['name'])),
    'myAdvances' => $adm ? [] : array_values(array_map(fn($a) => ['date' => $a['date'] ?? '', 'amount' => $a['amount'] ?? 0, 'kind' => $a['kind'] ?? '', 'note' => $a['note'] ?? ''],
        array_filter(rows('Advances'), fn($a) => ($a['worker'] ?? '') === $me['name']))),
    'pinfo' => $adm ? rows('Projects') : array_values(array_map(fn($p) => array_intersect_key($p, array_flip(cbCan($me) ? ['id', 'name', 'status', 'dueDate', 'deliveredDate', 'company', 'client', 'woNo', 'billStatus', 'billNo'] : ['id', 'name', 'status', 'dueDate', 'deliveredDate'])), rows('Projects'))),
    'cbills' => cbCan($me) ? rows('CBills') : [],
    'cashins' => $adm ? rows('Receipts') : [], 'advances' => $adm ? rows('Advances') : [], 'transfers' => $adm ? rows('Transfers') : [],
    'officeExp' => $adm ? rows('OfficeExp') : [],
    'ledger' => $adm ? rows('Ledger') : [],
    'inventory' => $adm ? rows('Inventory') : [],
    'stockMoves' => $adm ? rows('StockMove') : [],
    'attendance' => $mine(rows('Attendance')), 'leaves' => $mine(rows('Leaves')), 'payroll' => $mine(rows('Payroll')),
    'users' => $adm ? usersPublic() : [],
    'track' => $adm ? rows('Track') : [], 'gpsLive' => $adm ? gpsLive($t) : [],
    'worklog' => $adm ? rows('WorkLog') : array_values(array_filter(rows('WorkLog'), fn($w) => ($w['worker'] ?? '') === $me['name'] || ($w['userId'] ?? '') === $me['id'])),
    'wa' => $adm && waReady(), 'cronUrl' => $me['role'] === 'owner' ? siteUrl() . 'api.php?cron=' . cronKey() : '',
  ];
}
// যেকোনো সদস্য বিল দেওয়ার সময় নতুন প্রজেক্ট যোগ করতে পারবে (শুধু নাম — টাকার তথ্য অ্যাডমিন দেবেন)
function addProject($t, $name, $company = '') {
  $me = session_($t); $name = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $name)));
  if (!$me['admin'] && (cfg()['membersAddProject'] ?? true) === false) fail('নতুন প্রজেক্ট শুধু অ্যাডমিন যোগ করতে পারেন — ম্যানেজারকে বলুন।');
  if ($name === '' || mb_strlen($name) > 80) fail('সঠিক প্রজেক্টের নাম দিন (৮০ অক্ষরের মধ্যে)।');
  $c = cfg(); $list = (array) ($c['projects'] ?? []);
  foreach ($list as $x) if (mb_strtolower((string) $x) === mb_strtolower($name)) return ['projects' => $list];
  // কোন কোম্পানির প্রজেক্ট (Greentools / Axis / Trend / Origin) — Sales/Purchase কোম্পানি অনুযায়ী হিসাবের জন্য
  $co = trim((string) $company); $cos = (array) ($c['companies'] ?? ['Greentools', 'Axis', 'Trend', 'Origin']);
  if ($co === '' || !in_array($co, $cos, true)) fail('প্রজেক্টটা কোন কোম্পানির — বাছাই করুন।');
  $list[] = $name; setCfg('projects', $list);
  $pi = ['id' => rid('P'), 'name' => $name, 'company' => $co, 'status' => 'pending', 'billStatus' => 'none', 'addedBy' => $me['name'], 'createdAt' => now_()['ts']];
  putRec('Projects', $pi);
  return ['projects' => $list, 'pinfo' => $me['admin'] ? $pi : array_intersect_key($pi, array_flip(['id', 'name', 'status', 'company']))];
}
function savePhotos(array $o): array {
  foreach (['photo', 'billPhoto'] as $f) {
    $v = $o[$f] ?? null;
    if (is_string($v) && strpos($v, 'data:') === 0) {
      if (!preg_match('/^data:(image\/[a-z0-9.+-]+);base64,([A-Za-z0-9+\/=]+)$/', $v, $m)) { $o[$f] = ''; continue; }
      if (strlen($m[2]) > 4000000) fail('ছবিটা খুব বড়।');
      $pid = rid('PH'); q('INSERT INTO k_photos (id, mime, b64, created_at) VALUES (?,?,?,?)', [$pid, $m[1], $m[2], now_()['ts']]);
      $o[$f] = 'db:' . $pid;
    }
  }
  return $o;
}
function getPhoto($t, $id) { session_($t); $r = q('SELECT mime, b64 FROM k_photos WHERE id=?', [(string) $id])->fetch(); return $r ? 'data:' . $r['mime'] . ';base64,' . $r['b64'] : null; }
// নিজের (বা অ্যাডমিন হলে যেকারো) প্রোফাইল ছবি/ফোন সেভ
function saveProfile($t, $d) {
  $me = session_($t); $d = (array) $d;
  $uid = $me['id'];
  if (!empty($d['id']) && $me['admin']) $uid = (string) $d['id'];
  $set = []; $args = []; $newAvatar = null;
  if (array_key_exists('avatar', $d)) {
    $av = (string) $d['avatar'];
    if (strpos($av, 'data:') === 0) {
      if (!preg_match('/^data:(image\/[a-z0-9.+-]+);base64,([A-Za-z0-9+\/=]+)$/', $av, $m)) fail('ছবি ঠিক নেই।');
      if (strlen($m[2]) > 4000000) fail('ছবিটা খুব বড়।');
      $pid = rid('PH'); q('INSERT INTO k_photos (id, mime, b64, created_at) VALUES (?,?,?,?)', [$pid, $m[1], $m[2], now_()['ts']]);
      $av = 'db:' . $pid;
    }
    $set[] = 'avatar=?'; $args[] = $av; $newAvatar = $av;
  }
  if (array_key_exists('phone', $d)) { $set[] = 'phone=?'; $args[] = mb_substr(trim((string) $d['phone']), 0, 40); }
  if ($set) { $args[] = $uid; q('UPDATE k_users SET ' . implode(',', $set) . ' WHERE id=?', $args); }
  return ['ok' => true, 'id' => $uid, 'avatar' => $newAvatar];
}
// আপলোড করা এক ফাইলের (ব্যাচের) সব তথ্য মুছুন
function deleteImport($t, $batch, $pass = '') {
  $me = session_($t); needAdmin($me); adminPassOk($me, $pass);
  $batch = (string) $batch; if ($batch === '') fail('ভুল ব্যাচ।');
  $n = 0;
  foreach (TABLES as $tbl) { foreach (rows($tbl) as $r) { if ((string) ($r['imp'] ?? '') === $batch) { delRec($tbl, (string) ($r['id'] ?? '')); $n++; } } }
  $c = cfg(); $imp = array_values(array_filter((array) ($c['imports'] ?? []), fn($x) => (string) ($x['id'] ?? '') !== $batch)); setCfg('imports', $imp);
  audit($me, 'deleteImport', 'ইম্পোর্ট মুছে ফেলা: ' . $batch . ' (' . $n . ' রেকর্ড)');
  return ['ok' => true, 'deleted' => $n, 'imports' => $imp];
}
// নিজের পাসওয়ার্ড বদলানো (বর্তমান পাসওয়ার্ড লাগবে)
function changePassword($t, $old, $new) {
  $me = session_($t);
  $u = q('SELECT * FROM k_users WHERE id=?', [$me['id']])->fetch();
  if (!$u || !$u['pin_hash'] || !password_verify((string) $old, $u['pin_hash'])) { usleep(400000); fail('বর্তমান পাসওয়ার্ড ভুল।'); }
  checkPass((string) $new);
  q('UPDATE k_users SET pin_hash=? WHERE id=?', [password_hash((string) $new, PASSWORD_DEFAULT), $me['id']]);
  audit($me, 'changePassword', 'পাসওয়ার্ড বদল');
  return ['ok' => true];
}
function autoOk(array $b): bool {
  $c = cfg(); $A = (float) ($c['autoApprove'] ?? 0); $L = (float) ($c['workerLimit'] ?? 0); $amt = (float) ($b['amount'] ?? 0);
  if (!($A > 0) || $amt > $A) return false;
  if (!empty($b['supplier'])) return false;
  if (($c['requirePhoto'] ?? true) !== false && preg_match('/মালামাল|material|purchase|কুরিয়ার|কুরিয়ার|courier/iu', (string) ($b['category'] ?? '')) && empty($b['photo'])) return false;
  if ($L > 0) {
    $done = 0; foreach (rows('Bills') as $x) if (($x['worker'] ?? '') === ($b['worker'] ?? '') && ($x['date'] ?? '') === ($b['date'] ?? '') && ($x['status'] ?? '') !== 'rejected') $done += (float) ($x['amount'] ?? 0);
    if ($done + $amt > $L) return false;
  }
  return true;
}
function upsert($t, $table, $o) {
  $me = session_($t); $o = (array) $o;
  if (!in_array($table, TABLES, true)) fail('ভুল টেবিল');
  if (empty($o['id'])) fail('ID নেই');
  if (!$me['admin'] && $table === 'WorkLog') {
    $old = getRec('WorkLog', (string) $o['id']);
    if ($old && ($old['userId'] ?? '') !== $me['id']) fail('এই কাজের অনুমতি আপনার নেই।');
    $o['userId'] = $me['id']; $o['worker'] = $me['name']; putRec('WorkLog', $o); return $o;
  }
  if (!$me['admin']) {
    if ($table !== 'Bills' || getRec('Bills', (string) $o['id'])) fail('এই কাজের অনুমতি আপনার নেই।');
    // সদস্য শুধু নিজের নামে বিল দিতে পারবে, টাকার পরিমাণ সঠিক হতে হবে
    $o['worker'] = $me['name'];
    $amt = $o['amount'] ?? null;
    if (!is_numeric($amt) || (float) $amt <= 0 || (float) $amt > 10000000) fail('সঠিক টাকার পরিমাণ দিন।');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($o['date'] ?? ''))) fail('সঠিক তারিখ দিন।');
    unset($o['autoApproved'], $o['approvedBy']);
    $ok = autoOk($o); $o['status'] = $ok ? 'approved' : 'pending'; $o['autoApproved'] = $ok; $o['createdBy'] = $me['name'];
  }
  if ($table === 'Bills' && $me['admin'] && !empty($o['worker'])) {
    $old = getRec('Bills', (string) $o['id']);
    $oldSt = $old['status'] ?? ''; $newSt = $o['status'] ?? '';
    if ($newSt !== $oldSt && ($newSt === 'approved' || $newSt === 'rejected')) {
      $amt = number_format((float) ($o['amount'] ?? 0), 0);
      if ($newSt === 'approved') pushNotif($o['worker'], 'বিল অনুমোদিত', 'আপনার ৳' . $amt . ' টাকার বিল অনুমোদন হয়েছে।');
      else pushNotif($o['worker'], 'বিল বাতিল', 'আপনার ৳' . $amt . ' টাকার বিল বাতিল হয়েছে।');
      audit($me, $newSt === 'approved' ? 'bill:approve' : 'bill:reject', $o['worker'] . ' — ৳' . $amt);
    }
  }
  $o = savePhotos($o); putRec($table, $o); return $o;
}
function pushNotif($workerName, $title, $body) {
  putRec('Notif', ['id' => 'NT' . now_()['ts'] . random_int(100, 999), 'userName' => $workerName, 'title' => $title, 'body' => $body, 'createdAt' => now_()['ts']]);
}
function pendingNotes($t) {
  $me = session_($t); $n = now_(); $out = [];
  foreach (rows('Notif') as $r) {
    if (($r['userName'] ?? '') === $me['name']) { $out[] = ['id' => $r['id'], 'title' => $r['title'] ?? '', 'body' => $r['body'] ?? '']; delRec('Notif', (string) $r['id']); }
  }
  // off-tomorrow reminder (all users): আগামীকাল ছুটি হলে আজ জানানো
  $c = cfg(); $tm = date('Y-m-d', strtotime($n['date'] . ' +1 day'));
  if (isOff($tm, $c)) {
    $hn = 'সাপ্তাহিক ছুটি'; foreach (($c['holidays'] ?? []) as $h) if (($h['date'] ?? '') === $tm) { $hn = $h['name'] ?: 'সরকারি ছুটি'; break; }
    $out[] = ['id' => 'off-' . $tm, 'title' => 'আগামীকাল ছুটি', 'body' => 'আগামীকাল ' . $hn . ' — ' . $tm . '. আপনার সাপ্তাহিক/সরকারি ছুটি নির্ধারিত।'];
  }
  if (!$me['admin']) {
    $c = cfg(); $hour = (int) date('H'); $today = $n['date'];
    $aH = (int) ($c['attnRemindHour'] ?? 10);
    if (getRec('Attendance', 'AT' . $me['id'] . str_replace('-', '', $today)) === null && $hour >= $aH)
      $out[] = ['id' => 'rem-att-' . $today, 'title' => 'হাজিরা দিন', 'body' => 'আজ এখনও হাজিরা দেননি। অ্যাপে “কাজে এলাম” দিন।'];
    $bH = (int) ($c['billRemindHour'] ?? 18);
    $hasBill = false; foreach (rows('Bills') as $b) if (($b['worker'] ?? '') === $me['name'] && ($b['date'] ?? '') === $today) { $hasBill = true; break; }
    if (!$hasBill && $hour >= $bH)
      $out[] = ['id' => 'rem-bill-' . $today, 'title' => 'বিল জমা দিন', 'body' => 'আজ এখনও কোনো বিল জমা দেননি।'];
  }
  return $out;
}
function remove($t, $table, $id) { $me = session_($t); if (!$me['admin'] && $table === 'WorkLog') { $r = getRec('WorkLog', (string) $id); if (!$r || ($r['userId'] ?? '') !== $me['id']) fail('এই কাজের অনুমতি আপনার নেই।'); delRec('WorkLog', (string) $id); return true; } needAdmin($me); if (!in_array($table, TABLES, true)) fail('ভুল টেবিল'); delRec($table, (string) $id); audit($me, 'delete', $table . ' #' . $id); return true; }
function wipeData($t, $confirm, $pass = '') {
  $me = session_($t); needAdmin($me);
  if ($confirm !== 'মুছে ফেলুন') fail('নিশ্চিতকরণ মেলেনি');
  adminPassOk($me, $pass);
  db()->beginTransaction();
  try {
    q('DELETE FROM k_records');
    q('DELETE FROM k_photos');
    setCfg('opening', 0); setCfg('banks', []); setCfg('parties', []); setCfg('projects', []);
    setCfg('monthVno', (object) []);
    q("DELETE FROM k_config WHERE k IN ('remind','remindLast','remindDone')");
    db()->commit();
  } catch (Throwable $e) { db()->rollBack(); throw $e; }
  audit($me, 'wipeData', 'সব ডেটা মুছে ফেলা হয়েছে');
  return true;
}
function saveConfig($t, $c) { needAdmin(session_($t)); foreach ((array) $c as $k => $v) setCfg((string) $k, $v); return true; }
function importRows($t, $table, $rowsIn, $mode) {
  needAdmin(session_($t)); if (!in_array($table, TABLES, true)) fail('ভুল টেবিল');
  db()->beginTransaction();
  try {
    if ($mode === 'replace') q('DELETE FROM k_records WHERE tbl=?', [$table]);
    foreach ((array) $rowsIn as $r) { $r = (array) $r; if (empty($r['id'])) continue; $old = getRec($table, (string) $r['id']); putRec($table, $old ? array_merge($old, $r) : $r); }
    db()->commit();
  } catch (Throwable $e) { db()->rollBack(); throw $e; }
  return (int) q('SELECT COUNT(*) c FROM k_records WHERE tbl=?', [$table])->fetch()['c'];
}

// ---------------- Native GPS tracking ----------------
function gpsStart($t, $d): array {
  $me = session_($t); $d = (array) $d; $n = now_();
  $attendanceId = trim((string) ($d['attendanceId'] ?? ('AT' . $me['id'] . str_replace('-', '', $n['date']))));
  $att = getRec('Attendance', $attendanceId);
  if (!$att || ($att['userId'] ?? '') !== $me['id'] || !empty($att['outTime'])) fail('সক্রিয় হাজিরা পাওয়া যায়নি। আগে Check-in করুন।');
  $active = q("SELECT id, attendance_id, started_at FROM k_gps_sessions WHERE user_id=? AND status='active' ORDER BY started_at DESC LIMIT 1", [$me['id']])->fetch();
  if ($active) {
    if ($active['attendance_id'] === $attendanceId) return ['sessionId' => $active['id'], 'startedAt' => (int) $active['started_at'], 'existing' => true];
    // আগের দিনের session বন্ধ হয়নি (যেমন Check-out ভুলে গেছে) — সেটা শেষ GPS point-এর সময়ে বন্ধ করে নতুনটা শুরু
    $old = q('SELECT last_ts, started_at FROM k_gps_sessions WHERE id=?', [$active['id']])->fetch();
    $endAt = (int) ($old['last_ts'] ?: $old['started_at']);
    q("UPDATE k_gps_sessions SET status='ended', ended_at=? WHERE id=?", [$endAt, $active['id']]);
    audit($me, 'gps:autoend', 'পুরনো GPS session নিজে থেকে বন্ধ: ' . $active['id']);
  }
  $id = rid('GS');
  q("INSERT INTO k_gps_sessions (id,user_id,attendance_id,started_at,status) VALUES (?,?,?,?, 'active')", [$id, $me['id'], $attendanceId, $n['ts']]);
  audit($me, 'gps:start', 'GPS tracking শুরু');
  return ['sessionId' => $id, 'startedAt' => $n['ts'], 'existing' => false];
}
function gpsSync($t, $sessionId, $points): array {
  $me = session_($t); $sessionId = (string) $sessionId;
  $sess = q('SELECT * FROM k_gps_sessions WHERE id=?', [$sessionId])->fetch();
  if (!$sess || $sess['user_id'] !== $me['id']) fail('GPS session পাওয়া যায়নি।');
  // Ended sessions still accept delayed offline batches, bounded by ended_at below.
  $points = (array) $points; if (count($points) > 250) fail('একবারে সর্বোচ্চ ২৫০টি GPS point পাঠানো যাবে।');
  $accepted = 0; $latest = null; $now = now_()['ts'];
  db()->beginTransaction();
  try {
    foreach ($points as $raw) {
      $p = (array) $raw; $id = trim((string) ($p['id'] ?? ''));
      $lat = filter_var($p['lat'] ?? null, FILTER_VALIDATE_FLOAT); $lng = filter_var($p['lng'] ?? null, FILTER_VALIDATE_FLOAT);
      $acc = filter_var($p['accuracy'] ?? 0, FILTER_VALIDATE_FLOAT); $ts = (int) ($p['ts'] ?? 0);
      if ($id === '' || strlen($id) > 80 || $lat === false || $lng === false || $acc === false || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || $acc < 0 || $acc > 1000 || $ts < (int) $sess['started_at'] - 300000 || $ts > $now + 300000 || (!empty($sess['ended_at']) && $ts > (int) $sess['ended_at'] + 300000)) continue;
      $speed = isset($p['speed']) && is_numeric($p['speed']) ? max(0, min(150, (float) $p['speed'])) : null;
      $bearing = isset($p['bearing']) && is_numeric($p['bearing']) ? fmod(max(0, (float) $p['bearing']), 360) : null;
      $mocked = !empty($p['mocked']) ? 1 : 0;
      try {
        q('INSERT INTO k_gps_points (id,session_id,user_id,ts,lat,lng,accuracy,speed,bearing,mocked,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
          [$id, $sessionId, $me['id'], $ts, $lat, $lng, $acc, $speed, $bearing, $mocked, $now]);
        $accepted++;
      } catch (PDOException $e) {
        // Duplicate client point IDs are expected when retrying offline batches.
        if (!str_contains(strtolower($e->getMessage()), 'duplicate') && !str_contains(strtolower($e->getMessage()), 'unique')) throw $e;
      }
      if (!$latest || $ts > $latest['ts']) $latest = ['ts' => $ts, 'lat' => $lat, 'lng' => $lng, 'accuracy' => $acc];
    }
    if ($latest && (!$sess['last_ts'] || $latest['ts'] > (int) $sess['last_ts'])) {
      q('UPDATE k_gps_sessions SET last_lat=?,last_lng=?,last_accuracy=?,last_ts=? WHERE id=?', [$latest['lat'], $latest['lng'], $latest['accuracy'], $latest['ts'], $sessionId]);
    }
    db()->commit();
  } catch (Throwable $e) { db()->rollBack(); throw $e; }
  return ['accepted' => $accepted, 'received' => count($points), 'serverTime' => $now, 'sessionStatus' => (string) $sess['status']];
}
function gpsEnd($t, $sessionId, $d = []): array {
  $me = session_($t); $sessionId = (string) $sessionId; $d = (array) $d;
  $sess = q('SELECT * FROM k_gps_sessions WHERE id=?', [$sessionId])->fetch();
  if (!$sess || $sess['user_id'] !== $me['id']) fail('GPS session পাওয়া যায়নি।');
  if ($sess['status'] === 'ended') return ['ok' => true, 'alreadyEnded' => true];
  $ended = (int) ($d['endedAt'] ?? now_()['ts']); $now = now_()['ts'];
  if ($ended < (int) $sess['started_at'] || $ended > $now + 300000) $ended = $now;
  q("UPDATE k_gps_sessions SET status='ended',ended_at=? WHERE id=? AND user_id=?", [$ended, $sessionId, $me['id']]);
  audit($me, 'gps:end', 'GPS tracking বন্ধ');
  return ['ok' => true, 'endedAt' => $ended];
}
function gpsGap($t, $sessionId, $d): array {
  $me = session_($t); $d = (array) $d; $sessionId = (string) $sessionId;
  $sess = q('SELECT * FROM k_gps_sessions WHERE id=?', [$sessionId])->fetch();
  if (!$sess || $sess['user_id'] !== $me['id']) fail('GPS session পাওয়া যায়নি।');
  $from = (int) ($d['from'] ?? 0); $to = (int) ($d['to'] ?? 0); $now = now_()['ts'];
  if ($from <= 0 || $to <= $from || $to > $now + 300000) fail('ভুল সময়');
  $id = 'GG' . $sessionId . '-' . $from;
  if (!q('SELECT 1 FROM k_gps_gaps WHERE id=?', [$id])->fetch()) q('INSERT INTO k_gps_gaps (id, session_id, user_id, from_ts, to_ts) VALUES (?,?,?,?,?)', [$id, $sessionId, $me['id'], $from, $to]);
  return ['ok' => true];
}
function gpsLive($t): array {
  $me = session_($t); needAdmin($me);
  $r = q("SELECT s.id AS sessionId,s.user_id AS userId,u.name,s.attendance_id AS attendanceId,s.started_at AS startedAt,s.last_lat AS lat,s.last_lng AS lng,s.last_accuracy AS accuracy,s.last_ts AS lastTs,s.status FROM k_gps_sessions s LEFT JOIN k_users u ON u.id=s.user_id WHERE s.status='active' ORDER BY s.started_at DESC")->fetchAll();
  return array_map(function($x) { foreach (['startedAt','lastTs'] as $k) $x[$k] = $x[$k] === null ? null : (int) $x[$k]; foreach (['lat','lng','accuracy'] as $k) $x[$k] = $x[$k] === null ? null : (float) $x[$k]; return $x; }, $r);
}
function gpsSessionsForDay($t, $uid, $date): array {
  $me = session_($t); needAdmin($me);
  $uid = (string) $uid; $date = (string) $date;
  if (!q('SELECT 1 FROM k_users WHERE id=?', [$uid])->fetch()) fail('ইউজার পাওয়া যায়নি।');
  if (!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $date)) fail('সঠিক তারিখ দিন।');
  $from = (int) (strtotime($date . ' 00:00:00 Asia/Dhaka') * 1000);
  $to = $from + 86400000 - 1;
  $rows = q('SELECT id AS sessionId,user_id AS userId,attendance_id AS attendanceId,started_at AS startedAt,ended_at AS endedAt,status FROM k_gps_sessions WHERE user_id=? AND started_at<=? AND (ended_at IS NULL OR ended_at>=?) ORDER BY started_at ASC', [$uid, $to, $from])->fetchAll();
  return array_map(function($x) { $x['startedAt']=(int)$x['startedAt']; $x['endedAt']=$x['endedAt']===null?null:(int)$x['endedAt']; return $x; }, $rows);
}
function gpsRoute($t, $sessionId, $fromTs = 0, $toTs = 0): array {
  $me = session_($t); $sess = q('SELECT * FROM k_gps_sessions WHERE id=?', [(string) $sessionId])->fetch();
  if (!$sess) fail('GPS session পাওয়া যায়নি।');
  if (!$me['admin'] && $sess['user_id'] !== $me['id']) fail('এই route দেখার অনুমতি নেই।');
  $fromTs = (int) $fromTs; $toTs = (int) $toTs;
  if ($fromTs <= 0) $fromTs = max(0, (int) $sess['started_at'] - 300000);   // 0 = session শুরু থেকে (আগে এখানে ৯০ দিনের এরর হত)
  if ($toTs <= 0) $toTs = (int) ($sess['ended_at'] ?: now_()['ts']);
  if ($toTs < $fromTs || $toTs - $fromTs > 90 * 86400000) fail('Route date range সর্বোচ্চ ৯০ দিন হতে পারবে।');
  $pts = q('SELECT id,ts,lat,lng,accuracy,speed,bearing,mocked FROM k_gps_points WHERE session_id=? AND ts BETWEEN ? AND ? ORDER BY ts ASC LIMIT 20000', [(string) $sessionId, $fromTs, $toTs])->fetchAll();
  foreach ($pts as &$p) { foreach (['ts'] as $k) $p[$k] = (int) $p[$k]; foreach (['lat','lng','accuracy','speed','bearing'] as $k) $p[$k] = $p[$k] === null ? null : (float) $p[$k]; $p['mocked'] = (bool) $p['mocked']; } unset($p);
  $gaps = array_map(fn($g) => ['from' => (int) $g['from_ts'], 'to' => (int) $g['to_ts']], q('SELECT from_ts, to_ts FROM k_gps_gaps WHERE session_id=? ORDER BY from_ts', [(string) $sessionId])->fetchAll());
  return ['gaps' => $gaps, 'session' => ['id' => $sess['id'], 'userId' => $sess['user_id'], 'attendanceId' => $sess['attendance_id'], 'startedAt' => (int) $sess['started_at'], 'endedAt' => $sess['ended_at'] ? (int) $sess['ended_at'] : null, 'status' => $sess['status']], 'points' => $pts, 'truncated' => count($pts) >= 20000];
}

// ---------------- attendance ----------------
function addTrack($t, $d) {
  $me = session_($t); $d = (array) $d; $n = now_();
  if (empty($d['lat']) || empty($d['lng'])) fail('লোকেশন নেই');
  $rec = ['id' => 'TP' . $me['id'] . $n['ts'] . random_int(10, 99), 'userId' => $me['id'], 'name' => $me['name'],
    'date' => $n['date'], 'ts' => $n['ts'], 'lat' => $d['lat'], 'lng' => $d['lng'], 'acc' => $d['acc'] ?? ''];
  putRec('Track', $rec); return $rec;
}
function checkIn($t, $d) {
  $me = session_($t); $d = (array) $d; $n = now_();
  $id = 'AT' . $me['id'] . str_replace('-', '', $n['date']);
  if (getRec('Attendance', $id)) fail('আজ আগেই হাজিরা দিয়েছেন।');
  $hasGps = !empty($d['lat']) && !empty($d['lng']);
  if (!$hasGps) fail('লোকেশন ছাড়া হাজিরা নেওয়া যাবে না — Location চালু ও Allow করুন।');
  $rec = ['id' => $id, 'date' => $n['date'], 'userId' => $me['id'], 'name' => $me['name'], 'project' => (string) ($d['project'] ?? ''),
    'inTime' => $n['time'], 'inTs' => $n['ts'], 'inLat' => $d['lat'] ?? '', 'inLng' => $d['lng'] ?? '', 'inAcc' => $d['acc'] ?? '',
    'inPlace' => trim((string) ($d['place'] ?? '')), 'gps' => $hasGps ? 'yes' : 'no', 'note' => (string) ($d['note'] ?? '')];
  putRec('Attendance', $rec); return $rec;
}
function checkOut($t, $d) {
  $me = session_($t); $d = (array) $d; $n = now_();
  $id = trim((string) ($d['attendanceId'] ?? ('AT' . $me['id'] . str_replace('-', '', $n['date']))));
  $rec = getRec('Attendance', $id);
  if (!$rec || ($rec['userId'] ?? '') !== $me['id']) fail('আজ এখনও হাজিরা দেননি।');
  // অফলাইনে জমে থাকা Check-out পরে আবার এলে (আগেই Check-out হয়ে গেছে) — এরর না দিয়ে আগের রেকর্ডই ফেরত দাও
  if (!empty($rec['outTime'])) { if (isset($d['clientTs'])) return $rec; fail('আজ আগেই কাজ শেষ করেছেন।'); }
  if (empty($d['lat']) || empty($d['lng'])) fail('লোকেশন ছাড়া কাজ শেষ লেখা যাবে না — Location চালু ও Allow করুন।');
  $outTs = (int) ($d['clientTs'] ?? $n['ts']);
  if ($outTs < (int) ($rec['inTs'] ?? 0) || $outTs > $n['ts'] + 300000) $outTs = $n['ts'];
  $outDate = date('Y-m-d', (int) floor($outTs / 1000));
  $outTime = date('H:i', (int) floor($outTs / 1000));
  $rec = array_merge($rec, ['outTime' => $outTime, 'outTs' => $outTs, 'outDate' => $outDate, 'outLat' => $d['lat'] ?? '', 'outLng' => $d['lng'] ?? '', 'outAcc' => $d['acc'] ?? '',
    'outPlace' => trim((string) ($d['place'] ?? '')), 'hours' => round(($outTs - (int) $rec['inTs']) / 3600000, 1)]);
  if (!empty($d['note'])) $rec['note'] = trim(($rec['note'] ? $rec['note'] . ' | ' : '') . $d['note']);
  putRec('Attendance', $rec);
  q("UPDATE k_gps_sessions SET status='ended', ended_at=? WHERE user_id=? AND attendance_id=? AND status='active'", [$outTs, $me['id'], $id]);
  return $rec;
}

/** অ্যাডমিন: কেউ "কাজ শেষ" চাপতে ভুলে গেলে তার হয়ে কাজ শেষ লেখা। সময় না দিলে — আগের দিনের হলে শেষ GPS পয়েন্টের সময়, আজকের হলে এখন। */
function adminCheckOut($t, $attendanceId, $d = []) {
  $me = session_($t); needAdmin($me); $d = (array) $d; $n = now_();
  $id = (string) $attendanceId; $rec = getRec('Attendance', $id);
  if (!$rec) fail('হাজিরা পাওয়া যায়নি।');
  if (!empty($rec['outTime'])) fail('এই হাজিরায় আগেই কাজ শেষ লেখা আছে।');
  $inTs = (int) ($rec['inTs'] ?? 0);
  if (!$inTs && !empty($rec['inTime'])) $inTs = (int) (strtotime($rec['date'] . ' ' . $rec['inTime'] . ':00') * 1000);
  $uid = (string) ($rec['userId'] ?? '');
  $last = q("SELECT last_ts, last_lat, last_lng, last_accuracy FROM k_gps_sessions WHERE user_id=? AND attendance_id=? AND last_ts IS NOT NULL ORDER BY last_ts DESC LIMIT 1", [$uid, $id])->fetch();
  $time = trim((string) ($d['time'] ?? ''));
  if ($time !== '') {
    $date = (string) ($d['date'] ?? '') ?: (string) $rec['date'];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $time)) fail('সঠিক তারিখ ও সময় দিন।');
    $outTs = (int) (strtotime($date . ' ' . $time . ':00') * 1000);
    $how = 'হাতে দেওয়া সময়';
  } elseif ($last && ($rec['date'] ?? '') < $n['date']) {
    $outTs = (int) $last['last_ts']; $how = 'শেষ GPS পয়েন্টের সময়';
  } else { $outTs = $n['ts']; $how = 'এখনকার সময়'; }
  if ($inTs && $outTs <= $inTs) fail('কাজ শেষের সময় আসার সময়ের পরে হতে হবে।');
  if ($outTs > $n['ts'] + 60000) fail('ভবিষ্যতের সময় দেওয়া যাবে না।');
  $useGps = $last && abs((int) $last['last_ts'] - $outTs) < 3 * 3600000;
  $note = 'কাজ শেষ লিখেছেন অ্যাডমিন ' . $me['name'] . ' (' . $how . ')' . (trim((string) ($d['note'] ?? '')) !== '' ? ': ' . trim((string) $d['note']) : '');
  $rec = array_merge($rec, ['outTime' => date('H:i', intdiv($outTs, 1000)), 'outTs' => $outTs, 'outDate' => date('Y-m-d', intdiv($outTs, 1000)),
    'outLat' => $useGps ? (float) $last['last_lat'] : '', 'outLng' => $useGps ? (float) $last['last_lng'] : '', 'outAcc' => $useGps ? (float) $last['last_accuracy'] : '',
    'outPlace' => $useGps ? 'শেষ GPS অবস্থান' : '', 'hours' => $inTs ? round(($outTs - $inTs) / 3600000, 1) : '',
    'outBy' => $me['name'], 'note' => trim((($rec['note'] ?? '') !== '' ? $rec['note'] . ' | ' : '') . $note)]);
  putRec('Attendance', $rec);
  q("UPDATE k_gps_sessions SET status='ended', ended_at=? WHERE user_id=? AND attendance_id=? AND status='active'", [$outTs, $uid, $id]);
  audit($me, 'att:adminout', ($rec['name'] ?? $uid) . ' — ' . $rec['date'] . ' কাজ শেষ ' . $rec['outTime']);
  return $rec;
}

/** অ্যাডমিন: পুরনো মাসের (জানুয়ারি–অক্টোবর ২০২৬) হাজিরা টিক দিয়ে বসানো। টিক তুলে দিলে শুধু টিক-দিয়ে-বসানো রেকর্ডই মোছে। */
function adminTickAttendance($t, $d) {
  $me = session_($t); needAdmin($me); $d = (array) $d;
  $uid = trim((string) ($d['userId'] ?? '')); if ($uid === '') fail('সদস্য বাছুন।');
  $u = q('SELECT id, name FROM k_users WHERE id=?', [$uid])->fetch();
  $name = $u ? $u['name'] : trim((string) ($d['name'] ?? '')); if ($name === '') fail('সদস্য পাওয়া যায়নি।');
  $mon = (string) ($d['month'] ?? '');
  if (!preg_match('/^2026-(0[1-9]|10)$/', $mon)) fail('শুধু জানুয়ারি থেকে অক্টোবর ২০২৬ পর্যন্ত টিক দিয়ে হাজিরা বসানো যাবে।');
  $in = (string) ($d['in'] ?? '09:00'); $out = (string) ($d['out'] ?? '');
  if (!preg_match('/^\d{2}:\d{2}$/', $in)) fail('আসার সময় ঠিক দিন।');
  if (!preg_match('/^\d{2}:\d{2}$/', $out) || $out <= $in) fail('যাওয়ার সময় দিন (আসার সময়ের পরে)।');
  $project = trim((string) ($d['project'] ?? ''));
  $want = [];
  foreach ((array) ($d['dates'] ?? []) as $ds) { $ds = (string) $ds; if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $ds) && substr($ds, 0, 7) === $mon && checkdate((int) substr($ds, 5, 2), (int) substr($ds, 8, 2), (int) substr($ds, 0, 4))) $want[$ds] = true; }
  $added = []; $removed = []; $kept = 0;
  $last = (int) date('t', strtotime($mon . '-01'));
  for ($i = 1; $i <= $last; $i++) {
    $ds = $mon . '-' . str_pad((string) $i, 2, '0', STR_PAD_LEFT);
    $id = 'AT' . $uid . str_replace('-', '', $ds); $old = getRec('Attendance', $id);
    if (isset($want[$ds])) {
      if ($old) { $kept++; continue; }
      $inTs = (int) (strtotime($ds . ' ' . $in . ':00') * 1000);
      $rec = ['id' => $id, 'date' => $ds, 'userId' => $uid, 'name' => $name, 'project' => $project, 'inTime' => $in, 'inTs' => $inTs,
        'inPlace' => '', 'gps' => 'tick', 'note' => 'টিক দিয়ে বসানো: ' . $me['name']];
      $outTs = (int) (strtotime($ds . ' ' . $out . ':00') * 1000);
      $rec += ['outTime' => $out, 'outTs' => $outTs, 'outDate' => $ds, 'hours' => round(($outTs - $inTs) / 3600000, 1)];
      putRec('Attendance', $rec); $added[] = $rec;
    } elseif ($old && ($old['gps'] ?? '') === 'tick') { delRec('Attendance', $id); $removed[] = $id; }
  }
  if ($added || $removed) audit($me, 'att:tick', $name . ' — ' . $mon . ': যোগ ' . count($added) . ', মোছা ' . count($removed));
  return ['added' => $added, 'removed' => $removed, 'kept' => $kept];
}

// ---------------- leave ----------------
function isOff(string $ds, array $c): bool {
  foreach (($c['holidays'] ?? []) as $h) if (($h['date'] ?? '') === $ds) return true;
  $ts = strtotime($ds . ' 12:00'); $fr = array_map('intval', $c['offFridays'] ?? [1, 3]);
  return (int) date('w', $ts) === 5 && in_array(intdiv((int) date('j', $ts) - 1, 7) + 1, $fr, true);
}
function leaveDays(string $a, string $b, array $c): int { $n = 0; for ($d = strtotime($a . ' 12:00'); $d <= strtotime($b . ' 12:00'); $d += 86400) if (!isOff(date('Y-m-d', $d), $c)) $n++; return $n; }
function requestLeave($t, $d) {
  $me = session_($t); $d = (array) $d; $f = (string) ($d['from'] ?? ''); $to = (string) ($d['to'] ?? '');
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $to < $f) fail('সঠিক তারিখ দিন।');
  $days = leaveDays($f, $to, cfg()); if (!$days) fail('এই সময়ে কোনো কর্মদিবস নেই।');
  $rec = ['id' => rid('L'), 'userId' => $me['id'], 'name' => $me['name'], 'type' => (string) ($d['type'] ?? 'casual'), 'from' => $f, 'to' => $to, 'days' => $days,
    'reason' => (string) ($d['reason'] ?? ''), 'status' => 'pending', 'createdAt' => now_()['ts']];
  putRec('Leaves', $rec); return $rec;
}
/** অ্যাডমিন: যারা আবেদন করতে পারে না / করেনি, তাদের ছুটি সরাসরি বসানো (অনুমোদিত অবস্থায়)। */
function adminSetLeave($t, $d) {
  $me = session_($t); needAdmin($me); $d = (array) $d;
  $uid = trim((string) ($d['userId'] ?? '')); if ($uid === '') fail('কার ছুটি — সদস্য বাছুন।');
  $u = q('SELECT id, name FROM k_users WHERE id=?', [$uid])->fetch();
  $name = $u ? $u['name'] : trim((string) ($d['name'] ?? '')); if ($name === '') fail('সদস্য পাওয়া যায়নি।');
  $f = (string) ($d['from'] ?? ''); $to = (string) ($d['to'] ?? '') ?: $f;
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $to < $f) fail('সঠিক তারিখ দিন।');
  $type = (string) ($d['type'] ?? 'casual'); if (!in_array($type, ['casual', 'sick', 'unpaid', 'weekly', 'govt'], true)) $type = 'casual';
  $existing = array_values(array_filter(rows('Leaves'), fn($l) => ($l['userId'] ?? '') === $uid && in_array($l['status'] ?? '', ['approved', 'pending'], true)));
  $n = now_();
  // সাপ্তাহিক ছুটি: নির্দিষ্ট বার(গুলো) — সময়ের মধ্যে প্রতিটা মিলে যাওয়া দিনের জন্য আলাদা ছুটি
  $wds = array_values(array_unique(array_filter(array_map('intval', (array) ($d['weekdays'] ?? [])), fn($w) => $w >= 0 && $w <= 6)));
  if ($type === 'weekly' && $wds) {
    if ((strtotime($to) - strtotime($f)) / 86400 > 366) fail('সর্বোচ্চ এক বছরের জন্য একবারে বসানো যাবে।');
    $BAR = ['রবি', 'সোম', 'মঙ্গল', 'বুধ', 'বৃহস্পতি', 'শুক্র', 'শনি'];
    $c = cfg(); $items = []; $skipped = 0; $reason = trim((string) ($d['reason'] ?? ''));
    $label = 'সাপ্তাহিক ছুটি — প্রতি ' . implode(', ', array_map(fn($w) => $BAR[$w] . 'বার', $wds));
    for ($ts = strtotime($f . ' 12:00'); $ts <= strtotime($to . ' 12:00'); $ts += 86400) {
      $ds = date('Y-m-d', $ts);
      if (!in_array((int) date('w', $ts), $wds, true)) continue;
      if (isOff($ds, $c)) { $skipped++; continue; }
      $clash = false; foreach ($existing as $l) if (($l['from'] ?? '') <= $ds && ($l['to'] ?? '') >= $ds) { $clash = true; break; }
      if ($clash) { $skipped++; continue; }
      $rec = ['id' => rid('L'), 'userId' => $uid, 'name' => $name, 'type' => 'weekly', 'from' => $ds, 'to' => $ds, 'days' => 1,
        'reason' => $reason !== '' ? $label . ' · ' . $reason : $label, 'status' => 'approved', 'createdAt' => $n['ts'],
        'decidedBy' => $me['name'], 'decidedAt' => $n['date'], 'setBy' => $me['name']];
      putRec('Leaves', $rec); $items[] = $rec;
    }
    if (!$items) fail('এই সময়ে ওই বারে নতুন কোনো দিন পাওয়া যায়নি' . ($skipped ? ' (' . $skipped . ' দিন আগেই ছুটি / অফিস বন্ধ)' : '') . '।');
    audit($me, 'leave:set', $name . ' — ' . $label . ' (' . count($items) . ' দিন, ' . $f . ' থেকে ' . $to . ')');
    return ['items' => $items, 'skipped' => $skipped];
  }
  $days = leaveDays($f, $to, cfg()); if (!$days) fail('এই সময়ে কোনো কর্মদিবস নেই (সব ছুটির দিন)।');
  foreach ($existing as $l) {
    if (($l['from'] ?? '') <= $to && ($l['to'] ?? '') >= $f)
      fail($name . '-এর এই তারিখে আগেই ছুটি আছে (' . $l['from'] . ($l['to'] !== $l['from'] ? ' – ' . $l['to'] : '') . ')।');
  }
  $rec = ['id' => rid('L'), 'userId' => $uid, 'name' => $name, 'type' => $type, 'from' => $f, 'to' => $to, 'days' => $days,
    'reason' => trim((string) ($d['reason'] ?? '')), 'status' => 'approved', 'createdAt' => $n['ts'],
    'decidedBy' => $me['name'], 'decidedAt' => $n['date'], 'setBy' => $me['name']];
  putRec('Leaves', $rec);
  audit($me, 'leave:set', $name . ' — ' . $f . ($to !== $f ? ' থেকে ' . $to : '') . ' ছুটি বসানো');
  return $rec;
}
function decideLeave($t, $id, $st) {
  $me = session_($t); needAdmin($me);
  if (!in_array($st, ['approved', 'rejected', 'pending'], true)) fail('ভুল অবস্থা');
  $rec = getRec('Leaves', (string) $id); if (!$rec) fail('পাওয়া যায়নি');
  $rec = array_merge($rec, ['status' => $st, 'decidedBy' => $me['name'], 'decidedAt' => now_()['date']]); putRec('Leaves', $rec); return $rec;
}
function cancelLeave($t, $id) {
  $me = session_($t); $rec = getRec('Leaves', (string) $id); if (!$rec) fail('পাওয়া যায়নি');
  if (!$me['admin'] && (($rec['userId'] ?? '') !== $me['id'] || ($rec['status'] ?? '') !== 'pending')) fail('এই কাজের অনুমতি আপনার নেই।');
  delRec('Leaves', (string) $id); return true;
}


// ---------------- WhatsApp রিমাইন্ডার ----------------
function waConf(): array {
  return ['token' => (string) ($GLOBALS['WA_TOKEN'] ?? ''), 'phone' => (string) ($GLOBALS['WA_PHONE_ID'] ?? ''),
    'tpl' => (string) ($GLOBALS['WA_TEMPLATE'] ?? 'bill_reminder'), 'tplMgr' => (string) ($GLOBALS['WA_SUMMARY_TEMPLATE'] ?? 'bill_missing_summary'),
    'lang' => (string) ($GLOBALS['WA_LANG'] ?? 'bn')];
}
function waReady(): bool { $c = waConf(); return $c['token'] !== '' && $c['phone'] !== ''; }
function cronKey(): string { $k = (string) ($GLOBALS['CRON_KEY'] ?? ''); return $k !== '' ? $k : substr(hash('sha256', 'cron|' . ($GLOBALS['SETUP_CODE'] ?? '')), 0, 24); }
function bnDigits(string $s): string { return strtr($s, ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯']); }
function waSend(string $to, string $tpl, array $params): array {
  $c = waConf(); if (!waReady()) return ['ok' => false, 'err' => 'API সেটআপ হয়নি'];
  $body = ['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'template', 'template' => ['name' => $tpl, 'language' => ['code' => $c['lang']],
    'components' => [['type' => 'body', 'parameters' => array_map(fn($v) => ['type' => 'text', 'text' => mb_substr(preg_replace('/\s+/u', ' ', (string) $v), 0, 900)], $params)]]]];
  $ch = curl_init((string) ($GLOBALS['WA_API_BASE'] ?? 'https://graph.facebook.com/v21.0/') . rawurlencode($c['phone']) . '/messages');
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $c['token']], CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE)]);
  $raw = curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); $cerr = curl_error($ch); curl_close($ch);
  $j = json_decode((string) $raw, true);
  if ($code >= 200 && $code < 300 && !empty($j['messages'])) return ['ok' => true, 'err' => ''];
  return ['ok' => false, 'err' => (string) ($j['error']['message'] ?? ($cerr ?: 'HTTP ' . $code))];
}
function reminderRun(bool $force): array {
  $c = cfg(); $r = (array) ($c['remind'] ?? []); $n = now_(); $today = $n['date'];
  if (!$force) {
    if (empty($r['on'])) return ['skipped' => 'off'];
    if ($n['time'] < (string) ($r['time'] ?? '20:00')) return ['skipped' => 'time'];
    if (($c['remindDone'] ?? '') === $today) return ['skipped' => 'done'];
    setCfg('remindDone', $today);
  }
  $phones = (array) ($c['phones'] ?? []); $onlyPresent = ($r['onlyPresent'] ?? true) !== false;
  $bills = rows('Bills'); $att = rows('Attendance'); $lv = rows('Leaves'); $missing = []; $log = [];
  $dateTxt = bnDigits(date('d/m/Y', strtotime($today . ' 12:00')));
  foreach (users_() as $u) {
    if ($u['role'] !== 'worker' || $u['status'] !== 'active') continue;
    $present = false; foreach ($att as $a) if (($a['userId'] ?? '') === $u['id'] && ($a['date'] ?? '') === $today) { $present = true; break; }
    if (!$present && isOff($today, $c)) continue;
    $leave = false; foreach ($lv as $l) if (($l['userId'] ?? '') === $u['id'] && ($l['status'] ?? '') === 'approved' && ($l['from'] ?? '') <= $today && ($l['to'] ?? '') >= $today) { $leave = true; break; }
    if ($leave || ($onlyPresent && !$present)) continue;
    $has = false; foreach ($bills as $b) if (($b['date'] ?? '') === $today && (($b['worker'] ?? '') === $u['name']) && ($b['status'] ?? '') !== 'rejected') { $has = true; break; }
    if ($has) continue;
    $missing[] = $u['name']; $ph = (string) ($phones[$u['id']] ?? '');
    $res = $ph ? waSend($ph, waConf()['tpl'], [$u['name'], $dateTxt]) : ['ok' => false, 'err' => 'নম্বর নেই'];
    $log[] = ['name' => $u['name'], 'to' => 'worker', 'ok' => $res['ok'], 'err' => $res['err']];
  }
  if ($missing) foreach ((array) ($r['managers'] ?? []) as $mid) {
    $ph = (string) ($phones[$mid] ?? ''); $nm = $mid; foreach (users_() as $u) if ($u['id'] === $mid) $nm = $u['name'];
    $res = $ph ? waSend($ph, waConf()['tplMgr'], [$dateTxt, implode(', ', $missing)]) : ['ok' => false, 'err' => 'নম্বর নেই'];
    $log[] = ['name' => $nm, 'to' => 'manager', 'ok' => $res['ok'], 'err' => $res['err']];
  }
  $out = ['at' => bnDigits(date('d/m/Y H:i')), 'missing' => $missing, 'log' => $log];
  setCfg('remindLast', $out); return $out;
}
function sendReminders($t) { needAdmin(session_($t)); if (!waReady()) fail('WhatsApp API এখনও সেটআপ হয়নি (config.php)।'); return reminderRun(true); }

// ---------------- AI (optional) ----------------
function gemini(array $parts, bool $json): string {
  global $GEMINI_API_KEY, $GEMINI_MODEL;
  if (!$GEMINI_API_KEY) fail('AI চালু নেই');
  $body = ['contents' => [['parts' => $parts]], 'generationConfig' => $json ? ['responseMimeType' => 'application/json', 'temperature' => 0] : ['temperature' => 0.3]];
  $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models/' . $GEMINI_MODEL . ':generateContent');
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $GEMINI_API_KEY], CURLOPT_POSTFIELDS => json_encode($body)]);
  $j = json_decode((string) curl_exec($ch), true); curl_close($ch);
  $txt = ''; foreach (($j['candidates'][0]['content']['parts'] ?? []) as $p) $txt .= $p['text'] ?? '';
  if ($txt === '') fail('AI উত্তর দেয়নি');
  return $txt;
}
function aiJson($t, $prompt, $img = null) {
  session_($t); $parts = [];
  if (is_string($img) && preg_match('/^data:([^;]+);base64,(.*)$/s', $img, $m)) $parts[] = ['inline_data' => ['mime_type' => $m[1], 'data' => $m[2]]];
  $parts[] = ['text' => (string) $prompt];
  return json_decode(trim(str_replace(['```json', '```'], '', gemini($parts, true))), true);
}
function aiText($t, $prompt) { needAdmin(session_($t)); return gemini([['text' => (string) $prompt]], false); }


// ---------------- ক্লায়েন্ট বিল (Bill / Challan / Measurement) ----------------
// এক প্রজেক্টে একটা বিল। সেভ হলে প্রজেক্টের বিল নম্বর, তারিখ, পরিমাণ নিজে থেকে বসে যায়।
const CB_PREFIX = ['origin' => 'ORG', 'trend' => 'TRD', 'axis' => 'AXS', 'greentools' => 'GRT', 'ivory' => 'IVR', 'page3' => 'PG3'];
function cbCan(array $me): bool { return $me['admin'] || in_array('cbill', (array) ($me['access'] ?? []), true); }
function cbFt(float $inch): float { if ($inch <= 0) return 0; $f = floor($inch / 12 * 100 + 1e-9) / 100; return ceil($f * 2 - 1e-9) / 2; }
function cbCalc(array $o, float $vat): array {
  $lines = []; $sub = 0.0;
  foreach ((array) ($o['lines'] ?? []) as $l) {
    $l = (array) $l; $desc = trim(mb_substr((string) ($l['desc'] ?? ''), 0, 1000));
    if ($desc === '') continue;
    $li = max(0, (float) ($l['lIn'] ?? 0)); $hi = max(0, (float) ($l['hIn'] ?? 0)); $pcs = max(0, (float) ($l['pcs'] ?? 0)); $rate = max(0, (float) ($l['rate'] ?? 0));
    $lf = cbFt($li); $hf = cbFt($hi);
    $qty = ($li > 0 && $hi > 0) ? $lf * $hf * ($pcs > 0 ? $pcs : 1) : $pcs;
    $amt = round($qty * $rate, 2); $sub += $amt;
    $lines[] = ['code' => mb_substr((string) ($l['code'] ?? ''), 0, 40), 'desc' => $desc, 'unit' => mb_substr(trim((string) ($l['unit'] ?? '')), 0, 20),
      'lIn' => $li ?: '', 'hIn' => $hi ?: '', 'pcs' => $pcs ?: '', 'lFt' => $lf ?: '', 'hFt' => $hf ?: '', 'qty' => round($qty, 4), 'rate' => $rate, 'amount' => $amt];
  }
  $sub = round($sub, 2); $v = round($sub * $vat, 2);
  return ['lines' => $lines, 'subTotal' => $sub, 'vatRate' => $vat, 'vat' => $v, 'total' => round($sub + $v, 2)];
}
function cbSave($t, $o) {
  $me = session_($t); if (!cbCan($me)) fail('ক্লায়েন্ট বিল বানানোর অনুমতি আপনার নেই।');
  $o = (array) $o; $c = cfg();
  $project = trim((string) ($o['project'] ?? ''));
  if ($project === '' || !in_array($project, (array) ($c['projects'] ?? []), true)) fail('সঠিক প্রজেক্ট বাছুন।');
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($o['billDate'] ?? ''))) fail('বিলের তারিখ দিন।');
  $all = rows('CBills'); $id = (string) ($o['id'] ?? ''); $old = $id !== '' ? getRec('CBills', $id) : null;
  if ($id !== '' && !$old) fail('বিল পাওয়া যায়নি।');
  foreach ($all as $b) if (($b['project'] ?? '') === $project && ($b['id'] ?? '') !== $id) fail('এই প্রজেক্টের বিল আগেই বানানো আছে (' . ($b['billNo'] ?? '') . ')। একটা প্রজেক্টে একটাই বিল।');
  $pj = null; foreach (rows('Projects') as $p) if (($p['name'] ?? '') === $project) $pj = $p;
  $company = trim((string) (($pj['company'] ?? '') ?: ($o['company'] ?? '')));
  if ($company === '') fail('প্রজেক্টটা কোন কোম্পানির — আগে প্রজেক্টে কোম্পানি বসান।');
  $vat = isset($c['cbVat']) && is_numeric($c['cbVat']) ? (float) $c['cbVat'] : 0.10;
  $calc = cbCalc($o, $vat);
  if (!$calc['lines']) fail('অন্তত একটা আইটেম দিন।');
  $billNo = (string) ($old['billNo'] ?? '');
  if ($billNo === '' || ($old['company'] ?? '') !== $company) {
    $pre = (string) (((array) ($c['cbPrefix'] ?? []))[$company] ?? '');
    if ($pre === '') $pre = CB_PREFIX[mb_strtolower($company)] ?? strtoupper(mb_substr(preg_replace('/[^A-Za-z0-9]/', '', $company), 0, 3) ?: 'BIL');
    $max = 0; foreach ($all as $b) if (preg_match('/^' . preg_quote($pre, '/') . '-(\d+)$/', (string) ($b['billNo'] ?? ''), $m)) $max = max($max, (int) $m[1]);
    $billNo = $pre . '-' . str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
  }
  $s = fn($k, $n = 200) => mb_substr(trim((string) ($o[$k] ?? '')), 0, $n);
  $rec = array_merge($calc, ['id' => $old['id'] ?? rid('CB'), 'billNo' => $billNo, 'project' => $project, 'company' => $company,
    'client' => $s('client'), 'clientAddr' => $s('clientAddr', 300), 'clientTitle' => $s('clientTitle'), 'clientDept' => $s('clientDept'),
    'subject' => $s('subject'), 'poNo' => $s('poNo', 80), 'billDate' => (string) $o['billDate'],
    'challanDate' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($o['challanDate'] ?? '')) ? (string) $o['challanDate'] : (string) $o['billDate'],
    'note' => $s('note', 500), 'createdBy' => $old['createdBy'] ?? $me['name'], 'createdAt' => $old['createdAt'] ?? now_()['ts'],
    'updatedBy' => $me['name'], 'updatedAt' => now_()['ts']]);
  db()->beginTransaction();
  try {
    putRec('CBills', $rec);
    if (!$pj) { $pj = ['id' => rid('P'), 'name' => $project, 'company' => $company, 'status' => 'pending', 'createdAt' => now_()['ts']]; }
    $pj = array_merge($pj, ['billStatus' => 'submitted', 'billNo' => $billNo, 'billDate' => $rec['billDate'], 'billAmount' => $rec['total'], 'cbillId' => $rec['id'], 'updatedAt' => now_()['ts']]);
    putRec('Projects', $pj);
    db()->commit();
  } catch (Throwable $e) { db()->rollBack(); throw $e; }
  audit($me, $old ? 'cbill:edit' : 'cbill:new', $billNo . ' — ' . $project . ' ৳' . $rec['total']);
  return $rec;
}
function cbDelete($t, $id) {
  $me = session_($t); needAdmin($me);
  $b = getRec('CBills', (string) $id); if (!$b) fail('বিল পাওয়া যায়নি।');
  delRec('CBills', (string) $id);
  foreach (rows('Projects') as $p) if (($p['name'] ?? '') === ($b['project'] ?? '') && ($p['billNo'] ?? '') === ($b['billNo'] ?? '')) {
    $p['billStatus'] = 'none'; $p['billNo'] = ''; $p['billDate'] = ''; $p['billAmount'] = 0; unset($p['cbillId']); putRec('Projects', $p);
  }
  audit($me, 'cbill:delete', ($b['billNo'] ?? '') . ' — ' . ($b['project'] ?? ''));
  return true;
}

// ---------------- dispatcher ----------------
$ALLOWED = ['appInfo','setup','inviteUser','resendInvite','inviteInfo','acceptInvite','forgotPassword','sendResetCode','resetWithCode','wipeData','login','logout','getData','listUsers','saveUser','removeUser','upsert','remove','saveConfig','importRows','getPhoto','saveProfile','changePassword','deleteImport','auditLog','logAudit','verifyAdmin','setAccess',
  'checkIn','checkOut','addTrack','pendingNotes','requestLeave','decideLeave','cancelLeave','adminCheckOut','adminSetLeave','adminTickAttendance','aiJson','aiText','sendReminders','addProject','renameProject','gpsStart','gpsSync','gpsEnd','gpsLive','gpsRoute','gpsSessionsForDay','gpsGap','finSave','finData','cbSave','cbDelete'];
// cron: cPanel Cron Jobs থেকে  →  wget -q -O /dev/null "https://SITE/api.php?cron=KEY"   অথবা   php api.php cron
if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === 'cron') { try { db(); echo json_encode(reminderRun(false), JSON_UNESCAPED_UNICODE), "\n"; } catch (Throwable $e) { echo 'error: ', $e->getMessage(), "\n"; } exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['cron'])) {
  if (!hash_equals(cronKey(), (string) $_GET['cron'])) { http_response_code(403); echo '{"ok":false}'; exit; }
  try { db(); echo json_encode(['ok' => true, 'result' => reminderRun(false)], JSON_UNESCAPED_UNICODE); } catch (Throwable $e) { http_response_code(500); error_log('khata cron: ' . $e); echo '{"ok":false}'; }
  exit;
}
try {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST only');
  $in = json_decode((string) file_get_contents('php://input'), true);
  $fn = $in['fn'] ?? ''; $args = is_array($in['args'] ?? null) ? array_values($in['args']) : [];
  if (!in_array($fn, $ALLOWED, true)) fail('অজানা কাজ');
  db();
  echo json_encode(['ok' => true, 'result' => $fn(...$args)], JSON_UNESCAPED_UNICODE);
} catch (AppErr $e) {
  http_response_code(400); echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
  http_response_code(500); error_log('khata: ' . $e);
  $m = $e instanceof PDOException ? 'ডেটাবেসে সংযোগ হয়নি — config.php-র তথ্য দেখুন।' : 'সার্ভারে সমস্যা হয়েছে।';
  echo json_encode(['ok' => false, 'error' => $m], JSON_UNESCAPED_UNICODE);
}
