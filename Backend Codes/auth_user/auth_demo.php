
<?php
declare(strict_types=1);
/**
 * ==============================================================
 *  QR + TOTP Authentication API (single file, JSON only)
 *  Place as: /public_html/auth_demo.php
 *
 *  Endpoints (use query param e=...):
 *    POST  ?e=qr.new            body: {"web_session_id":"tab-123"}
 *    GET   ?e=qr.status&c=...   poll challenge status
 *    POST  ?e=qr.claim          body: {"challenge_id":"...", "user_handle":"+91... or user@mail.com"}
 *    POST  ?e=totp.verify       body: {"challenge_id":"...", "code":"123456"}
 *    POST  ?e=qr.consume        body: {"challenge_id":"...", "web_session_id":"tab-123"}  // optional: browser fetches JWT after VERIFIED
 *
 *  DB tables required (run once):
 *
 *    CREATE DATABASE IF NOT EXISTS auth_demo CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
 *    USE auth_demo;
 *    CREATE TABLE IF NOT EXISTS users (
 *      id INT AUTO_INCREMENT PRIMARY KEY,
 *      phone VARCHAR(20) UNIQUE,
 *      email VARCHAR(255) UNIQUE,
 *      totp_secret VARCHAR(64) NULL,
 *      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
 *    );
 *    CREATE TABLE IF NOT EXISTS qr_challenges (
 *      id CHAR(36) PRIMARY KEY,
 *      web_session_id VARCHAR(64) NOT NULL,
 *      status ENUM('NEW','CLAIMED','VERIFIED','EXPIRED') DEFAULT 'NEW',
 *      created_at DATETIME NOT NULL,
 *      expires_at DATETIME NOT NULL,
 *      claimed_by_user_id INT NULL,
 *      FOREIGN KEY (claimed_by_user_id) REFERENCES users(id),
 *      INDEX (status), INDEX (expires_at)
 *    );
 *
 *  IMPORTANT:
 *   - Serve over HTTPS.
 *   - Tighten CORS to your real origin in production.
 *   - Keep server time correct (TOTP depends on time).
 * ==============================================================
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *'); // TODO: set to https://dashboard.herin.in (or your app origin)
header('Access-Control-Allow-Headers: Origin, X-Requested-With, Content-Type, Accept, Authorization');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

date_default_timezone_set('Asia/Kolkata');

/* ===================== Config ===================== */
const DB_DSN  = 'mysql:host=127.0.0.1;dbname=auth_demo;charset=utf8mb4';
const DB_USER = 'herin';           // TODO: your MySQL user
const DB_PASS = 'Herin@23';     // TODO: your MySQL password

const JWT_SECRET  = 'CHANGE_ME_SUPER_SECRET_256BIT'; // put in env in prod
const QR_TTL_SEC  = 120;     // QR validity (seconds)
const TOTP_PERIOD = 30;     // 30s window
const TOTP_DIGITS = 6;      // 6-digit codes
const TOTP_SKEW   = 1;      // accept +/-1 window
const TOTP_ISSUER = 'HerinAuth'; // shows in authenticator app

// This is the mobile web page the phone opens when scanning the QR
// Create /public_html/auth_user/bind.html as provided earlier
const MOBILE_CLAIM_URL = 'https://herin.in/auth_user/bind.html?c=';

/* ===================== DB ===================== */
try {
  $pdo = new PDO(DB_DSN, DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
  ]);
} catch (Throwable $e) {
  respond(500, ['ok'=>false,'error'=>'db_connect_failed']);
}

/* ===================== Helpers ===================== */
function respond(int $code, array $data): void {
  http_response_code($code);
  echo json_encode($data, JSON_UNESCAPED_SLASHES);
  exit;
}
function now(): DateTimeImmutable { return new DateTimeImmutable('now'); }
function dt_add(DateTimeImmutable $t, int $sec): string { return $t->modify("+{$sec} seconds")->format('Y-m-d H:i:s'); }
function dt_str(DateTimeImmutable $t): string { return $t->format('Y-m-d H:i:s'); }
function uuid4(): string {
  $d = random_bytes(16);
  $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
  $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
  return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
}
function json_input(): array {
  $raw = file_get_contents('php://input') ?: '';
  $j = json_decode($raw, true);
  return is_array($j) ? $j : [];
}
function jwt_sign(array $payload, string $secret): string {
  $h = ['alg'=>'HS256','typ'=>'JWT'];
  $b64 = fn($x)=>rtrim(strtr(base64_encode(json_encode($x)), '+/', '-_'), '=');
  $hs = $b64($h); $ps = $b64($payload);
  $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', "$hs.$ps", $secret, true)), '+/', '-_'), '=');
  return "$hs.$ps.$sig";
}

/* ===================== TOTP (RFC 6238) ===================== */
function b32enc(string $data): string {
  $A='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits='';
  foreach (str_split($data) as $c) $bits .= str_pad(decbin(ord($c)),8,'0',STR_PAD_LEFT);
  $out=''; foreach (str_split($bits,5) as $chunk) { if (strlen($chunk)<5) $chunk=str_pad($chunk,5,'0',STR_PAD_RIGHT); $out .= $A[bindec($chunk)]; }
  return $out;
}
function b32dec(string $b32): string {
  $map = array_flip(str_split('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'));
  $b32 = strtoupper(preg_replace('/[^A-Z2-7]/','',$b32));
  $bits=''; foreach (str_split($b32) as $ch) $bits .= str_pad(decbin($map[$ch]),5,'0',STR_PAD_LEFT);
  $out=''; foreach (str_split($bits,8) as $oct) if (strlen($oct)===8) $out .= chr(bindec($oct));
  return $out;
}
function make_totp_secret_b32(int $bytes=20): string { return b32enc(random_bytes($bytes)); }
function hotp(string $secret_raw, int $counter, int $digits=6): string {
  $ctr = pack('N*', 0) . pack('N*', $counter);
  $h = hash_hmac('sha1', $ctr, $secret_raw, true);
  $o = ord($h[19]) & 0x0F;
  $bin = ((ord($h[$o]) & 0x7F) << 24) | ((ord($h[$o+1]) & 0xFF) << 16) | ((ord($h[$o+2]) & 0xFF) << 8) | (ord($h[$o+3]) & 0xFF);
  $code = $bin % (10 ** $digits);
  return str_pad((string)$code, $digits, '0', STR_PAD_LEFT);
}
function totp_at(string $secret_b32, int $time, int $period=TOTP_PERIOD, int $digits=TOTP_DIGITS): string {
  return hotp(b32dec($secret_b32), intdiv($time, $period), $digits);
}
function totp_verify(string $secret_b32, string $code, int $period=TOTP_PERIOD, int $digits=TOTP_DIGITS, int $skew=TOTP_SKEW): bool {
  $t = time();
  for ($w=-$skew; $w <= $skew; $w++) {
    if (hash_equals(totp_at($secret_b32, $t + $w*$period, $period, $digits), $code)) return true;
  }
  return false;
}
function otpauth_uri(string $issuer, string $account, string $secret_b32, int $digits=TOTP_DIGITS, int $period=TOTP_PERIOD): string {
  $label = rawurlencode("$issuer:$account");
  $qs = http_build_query(['secret'=>$secret_b32,'issuer'=>$issuer,'algorithm'=>'SHA1','digits'=>$digits,'period'=>$period]);
  return "otpauth://totp/$label?$qs";
}

/* ===================== DB helpers ===================== */
function fetch_challenge(PDO $pdo, string $cid, bool $lock=false): ?array {
  $sql = "SELECT * FROM qr_challenges WHERE id=:id";
  if ($lock) $sql .= " FOR UPDATE";
  $st = $pdo->prepare($sql); $st->execute([':id'=>$cid]); $r = $st->fetch();
  return $r ?: null;
}
function find_user_by_phone(PDO $pdo, string $phone): ?array {
  $st = $pdo->prepare("SELECT * FROM users WHERE phone=:p");
  $st->execute([':p'=>$phone]); $r = $st->fetch();
  return $r ?: null;
}
function find_user_by_email(PDO $pdo, string $email): ?array {
  $st = $pdo->prepare("SELECT * FROM users WHERE email=:e");
  $st->execute([':e'=>$email]); $r = $st->fetch();
  return $r ?: null;
}
function make_login_token(int $uid): string {
  $now = time();
  return jwt_sign(['sub'=>$uid,'iat'=>$now,'exp'=>$now+86400,'iss'=>'auth.herin.in'], JWT_SECRET);
}

/* ===================== Router ===================== */
$e = strtolower(trim($_GET['e'] ?? $_POST['e'] ?? ''));

try {
  switch ($e) {
    /* ---------- 1) Create QR challenge ---------- */
    case 'qr.new': {
      if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(405, ['ok'=>false,'error'=>'method_not_allowed']);
      $in = json_input();
      $ws = trim((string)($in['web_session_id'] ?? ''));
      if ($ws === '') respond(400, ['ok'=>false,'error'=>'missing_web_session_id']);

      $cid = uuid4(); $now = now(); $exp = dt_add($now, QR_TTL_SEC);
      $pdo->prepare("INSERT INTO qr_challenges (id,web_session_id,status,created_at,expires_at) VALUES (:id,:ws,'NEW',:c,:e)")
          ->execute([':id'=>$cid, ':ws'=>$ws, ':c'=>dt_str($now), ':e'=>$exp]);

      // IMPORTANT: QR payload is a mobile web URL the phone opens directly
      $qr_payload = MOBILE_CLAIM_URL . urlencode($cid);

      respond(200, [
        'ok'=>true,
        'challenge_id'=>$cid,
        'qr_payload'=>$qr_payload,
        'expires_in'=>QR_TTL_SEC
      ]);
    }

    /* ---------- 2) Poll status ---------- */
    case 'qr.status': {
      if ($_SERVER['REQUEST_METHOD'] !== 'GET') respond(405, ['ok'=>false,'error'=>'method_not_allowed']);
      $cid = (string)($_GET['c'] ?? '');
      if ($cid === '') respond(400, ['ok'=>false,'error'=>'missing_challenge_id']);

      $row = fetch_challenge($pdo, $cid);
      if (!$row) respond(404, ['ok'=>false,'status'=>'EXPIRED']);

      if (new DateTimeImmutable($row['expires_at']) < now() && $row['status'] !== 'VERIFIED') {
        $pdo->prepare("UPDATE qr_challenges SET status='EXPIRED' WHERE id=:id")->execute([':id'=>$cid]);
        $row['status'] = 'EXPIRED';
      }
      respond(200, ['ok'=>true,'status'=>$row['status']]);
    }

    /* ---------- 3) Claim (after scanning on phone) ---------- */
    case 'qr.claim': {
      if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(405, ['ok'=>false,'error'=>'method_not_allowed']);
      $in = json_input();
      $cid    = trim((string)($in['challenge_id'] ?? ''));
      $handle = trim((string)($in['user_handle'] ?? ($in['phone'] ?? $in['email'] ?? '')));
      if ($cid === '' || $handle === '') respond(400, ['ok'=>false,'error'=>'missing_params']);

      $row = fetch_challenge($pdo, $cid, lock:true);
      if (!$row) respond(404, ['ok'=>false,'error'=>'challenge_not_found']);
      if ($row['status'] === 'VERIFIED') respond(409, ['ok'=>false,'error'=>'already_verified']);

      if (new DateTimeImmutable($row['expires_at']) < now()) {
        $pdo->prepare("UPDATE qr_challenges SET status='EXPIRED' WHERE id=:id")->execute([':id'=>$cid]);
        respond(410, ['ok'=>false,'error'=>'challenge_expired']);
      }

      // Find or create user by phone/email
      $user = preg_match('/^\+?\d+$/',$handle) ? find_user_by_phone($pdo, $handle) : null;
      if (!$user && filter_var($handle, FILTER_VALIDATE_EMAIL)) $user = find_user_by_email($pdo, $handle);
      if (!$user) {
        $pdo->prepare("INSERT INTO users (phone,email) VALUES (:p,:e)")
            ->execute([':p'=>preg_match('/^\+?\d+$/',$handle)?$handle:null, ':e'=>filter_var($handle,FILTER_VALIDATE_EMAIL)?$handle:null]);
        $user = preg_match('/^\+?\d+$/',$handle) ? find_user_by_phone($pdo,$handle) : find_user_by_email($pdo,$handle);
      }

      // Mark claimed
      $pdo->prepare("UPDATE qr_challenges SET status='CLAIMED', claimed_by_user_id=:u WHERE id=:c")
          ->execute([':u'=>$user['id'], ':c'=>$cid]);

      // If first time: enroll TOTP and return provisioning link + secret
      if (empty($user['totp_secret'])) {
        $secret = make_totp_secret_b32();
        $pdo->prepare("UPDATE users SET totp_secret=:s WHERE id=:u")->execute([':s'=>$secret, ':u'=>$user['id']]);
        $account = $user['phone'] ?? $user['email'] ?? ('user'.$user['id']);
        $uri = otpauth_uri(TOTP_ISSUER, $account, $secret);
        respond(200, ['ok'=>true, 'need_enroll'=>true, 'otpauth_uri'=>$uri, 'secret_b32'=>$secret, 'period'=>TOTP_PERIOD, 'digits'=>TOTP_DIGITS]);
      }

      // Already enrolled → just ask for TOTP
      respond(200, ['ok'=>true, 'need_totp'=>true, 'period'=>TOTP_PERIOD, 'digits'=>TOTP_DIGITS]);
    }

    /* ---------- 4) Verify TOTP on phone ---------- */
    case 'totp.verify': {
      if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(405, ['ok'=>false,'error'=>'method_not_allowed']);
      $in = json_input();
      $cid  = trim((string)($in['challenge_id'] ?? ''));
      $code = trim((string)($in['code'] ?? ''));
      if ($cid === '' || !preg_match('/^\d{6}$/',$code)) respond(400, ['ok'=>false,'error'=>'invalid_params']);

      $row = fetch_challenge($pdo, $cid, lock:true);
      if (!$row) respond(404, ['ok'=>false,'error'=>'challenge_not_found']);
      if ($row['status'] === 'EXPIRED') respond(410, ['ok'=>false,'error'=>'challenge_expired']);
      $uid = (int)$row['claimed_by_user_id']; if ($uid <= 0) respond(400, ['ok'=>false,'error'=>'not_claimed']);

      $st = $pdo->prepare("SELECT totp_secret FROM users WHERE id=:u"); $st->execute([':u'=>$uid]); $u = $st->fetch();
      if (!$u || empty($u['totp_secret'])) respond(400, ['ok'=>false,'error'=>'not_enrolled']);

      if (!totp_verify($u['totp_secret'], $code)) respond(401, ['ok'=>false,'error'=>'invalid_code']);

      // Mark verified
      $pdo->prepare("UPDATE qr_challenges SET status='VERIFIED' WHERE id=:id")->execute([':id'=>$cid]);

      // Return a JWT (mobile may store it if needed)
      $token = make_login_token($uid);
      respond(200, ['ok'=>true, 'token'=>$token, 'expires_in'=>86400]);
    }

    /* ---------- 5) (Optional) Browser consumes token after status=VERIFIED ---------- */
    case 'qr.consume': {
      if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(405, ['ok'=>false,'error'=>'method_not_allowed']);
      $in = json_input();
      $cid = trim((string)($in['challenge_id'] ?? ''));
      $ws  = trim((string)($in['web_session_id'] ?? ''));
      if ($cid === '' || $ws === '') respond(400, ['ok'=>false,'error'=>'missing_params']);

      $row = fetch_challenge($pdo, $cid, lock:true);
      if (!$row) respond(404, ['ok'=>false,'error'=>'challenge_not_found']);
      if ($row['web_session_id'] !== $ws) respond(403, ['ok'=>false,'error'=>'session_mismatch']);
      if ($row['status'] !== 'VERIFIED') respond(409, ['ok'=>false,'error'=>'not_verified']);

      $uid = (int)$row['claimed_by_user_id']; if ($uid <= 0) respond(400, ['ok'=>false,'error'=>'not_claimed']);

      $token = make_login_token($uid);

      // Optionally set a cookie (uncomment + configure CORS credentials on client)
      // setcookie('herin_token', $token, [
      //   'expires'  => time()+86400,
      //   'path'     => '/',
      //   'secure'   => true,
      //   'httponly' => true,
      //   'samesite' => 'Lax',
      // ]);

      respond(200, ['ok'=>true, 'token'=>$token, 'expires_in'=>86400]);
    }

    default:
      respond(404, ['ok'=>false,'error'=>'not_found']);
  }

} catch (Throwable $e) {
  error_log($e);
  respond(500, ['ok'=>false,'error'=>'server_error']);
}
