<?php
// bootstrap.php
declare(strict_types=1);

require_once __DIR__ . '/shared/translations.php';
require_once __DIR__ . '/shared/signatures.php';
require_once __DIR__ . '/shared/mail.php';
require_once __DIR__ . '/shared/competency_codes.php';
require_once __DIR__ . '/shared/competency_child_texts.php';
require_once __DIR__ . '/shared/ai_help.php';

$configPath = getenv('APP_CONFIG_FILE') ?: (__DIR__ . '/config.php');
if (!defined('APP_CONFIG_PATH')) define('APP_CONFIG_PATH', $configPath);
if (!file_exists(APP_CONFIG_PATH)) {
  // install not completed
  header('Location: install.php');
  exit;
}
$config = require APP_CONFIG_PATH;

// Harden session cookie: secure, HTTP-only, and scoped to the app base path.
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443');
$cookiePath = (string)($config['app']['base_path'] ?? '/');
$cookiePath = '/' . ltrim($cookiePath, '/');
$cookiePath = rtrim($cookiePath, '/') ?: '/';
if (session_status() === PHP_SESSION_NONE) {
  if (!headers_sent()) {
    session_set_cookie_params([
      'lifetime' => 0,
      'path' => $cookiePath,
      'domain' => '',
      'secure' => $https,
      'httponly' => true,
      'samesite' => 'Lax',
    ]);
    session_name($config['app']['session_name'] ?? 'legtool_sess');
  }
  @session_start();
}

// Application-level idle timeout. The lightweight heartbeat must not extend this
// timer; otherwise an open edit tab would keep a session alive forever.
$sessionIdleTimeout = (int)($config['app']['session_idle_timeout_seconds'] ?? (int)ini_get('session.gc_maxlifetime'));
if ($sessionIdleTimeout > 0) {
  $requestPath = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');
  $isSessionStatusRequest = str_ends_with($requestPath, '/ajax/session_status.php');
  $hasAuthenticatedPrincipal = isset($_SESSION['user']) || isset($_SESSION['student']);
  if ($hasAuthenticatedPrincipal) {
    $now = time();
    $lastActivity = isset($_SESSION['_last_activity']) ? (int)$_SESSION['_last_activity'] : $now;
    if (($now - $lastActivity) > $sessionIdleTimeout) {
      $_SESSION = [];
      if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'] ?? '/', $params['domain'] ?? '', (bool)($params['secure'] ?? false), (bool)($params['httponly'] ?? true));
      }
      session_destroy();
      if (session_status() === PHP_SESSION_NONE) {
        @session_start();
      }
    } elseif (!$isSessionStatusRequest) {
      $_SESSION['_last_activity'] = $now;
    }
  }
}

// Add the site-wide session guard to authenticated HTML pages and prevent the
// browser's "confirm form resubmission" prompt by replacing history state.
ob_start(function (string $buffer): string {
  if (is_ajax_request()) return $buffer;
  $bodyClosePos = strripos($buffer, '</body>');
  if ($bodyClosePos === false) return $buffer;

  $header = '';
  foreach (headers_list() as $item) {
    if (stripos($item, 'Content-Type:') === 0) {
      $header = $item;
      break;
    }
  }
  if ($header && stripos($header, 'text/html') === false) return $buffer;

  $injection = '';
  if ((isset($_SESSION['user']) || isset($_SESSION['student'])) && strpos($buffer, 'data-session-guard-config') === false) {
    $injection .= render_session_guard_markup();
  }
  if (strpos($buffer, 'data-history-replace-state') === false) {
    $injection .= "\n  <script data-history-replace-state>\n" .
      "    if (window.history && window.history.replaceState) {\n" .
      "      window.history.replaceState(null, document.title, window.location.href);\n" .
      "    }\n" .
      "  </script>\n";
  }
  if ($injection === '') return $buffer;
  return substr($buffer, 0, $bodyClosePos) . $injection . substr($buffer, $bodyClosePos);
});


// --- UI language (only affects dynamic field labels/group titles) ---
function ui_lang(): string {
  $lang = (string)($_SESSION['ui_lang'] ?? 'de');
  $lang = strtolower(trim($lang));
  return in_array($lang, ['de','en'], true) ? $lang : 'de';
}

function ui_lang_set(string $lang): void {
  $lang = strtolower(trim($lang));
  if (!in_array($lang, ['de','en'], true)) return;
  $_SESSION['ui_lang'] = $lang;
}

function is_ajax_request(): bool {
  $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
  if (strpos($uri, '/ajax/') !== false) return true;
  $xrw = (string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '');
  if (strtolower($xrw) === 'xmlhttprequest') return true;
  $accept = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
  $contentType = (string)($_SERVER['CONTENT_TYPE'] ?? '');
  return stripos($accept, 'application/json') !== false || stripos($contentType, 'application/json') !== false;
}

/**
 * Build current URL with lang=... (keeps other query params)
 */
function url_with_lang(string $lang): string {
  $lang = strtolower(trim($lang));
  if (!in_array($lang, ['de','en'], true)) $lang = 'de';
  $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
  $parts = parse_url($uri);
  $path = (string)($parts['path'] ?? '');
  $qs = (string)($parts['query'] ?? '');
  parse_str($qs, $q);
  $q['lang'] = $lang;
  $newQs = http_build_query($q);
  return $path . ($newQs ? ('?' . $newQs) : '');
}

function normalize_class_period_label(?string $s): string {
  $s = trim((string)$s);
  return $s !== '' ? $s : 'Standard';
}

function active_school_period(PDO $pdo): ?array {
  if (!db_has_table($pdo, 'school_periods')) return null;
  $st = $pdo->query(
    "SELECT school_year, period_label
     FROM school_periods
     WHERE is_active=1
     ORDER BY school_year DESC,
              CASE period_label WHEN 'H2' THEN 2 ELSE 1 END DESC,
              id DESC
     LIMIT 1"
  );
  $row = $st->fetch(PDO::FETCH_ASSOC);
  if (!$row) return null;
  $schoolYear = trim((string)($row['school_year'] ?? ''));
  if ($schoolYear === '') return null;
  return [
    'school_year' => $schoolYear,
    'period_label' => normalize_class_period_label($row['period_label'] ?? 'Standard'),
  ];
}

function class_report_period_label(int $classId, ?string $periodLabel = null): string {
  $periodLabel = normalize_class_period_label($periodLabel);
  if ($periodLabel === 'Standard') return '__class__:' . $classId;
  return '__class__:' . $classId . ':' . $periodLabel;
}

function class_id_from_report_period_label(?string $label): int {
  $label = (string)$label;
  if (strpos($label, '__class__:') !== 0) return 0;
  $rest = substr($label, strlen('__class__:'));
  $parts = explode(':', $rest);
  $id = (int)($parts[0] ?? 0);
  return $id > 0 ? $id : 0;
}

function app_canonical_student_id(PDO $pdo, int $studentId): int {
  if ($studentId <= 0) return 0;
  $st = $pdo->prepare("SELECT id, master_student_id FROM students WHERE id=? LIMIT 1");
  $st->execute([$studentId]);
  $row = $st->fetch(PDO::FETCH_ASSOC);
  if (!$row) return 0;
  $masterId = (int)($row['master_student_id'] ?? 0);
  return $masterId > 0 ? $masterId : (int)$row['id'];
}

function student_identity_hash(string $firstName, string $lastName, string $dateOfBirth): string {
  $normalize = static function(string $value): string {
    $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    return mb_strtolower($value, 'UTF-8');
  };
  return hash('sha256', $normalize($firstName) . "\n" . $normalize($lastName) . "\n" . trim($dateOfBirth));
}

function find_student_by_identity(PDO $pdo, string $firstName, string $lastName, string $dateOfBirth): int {
  $hash = student_identity_hash($firstName, $lastName, $dateOfBirth);
  $st = $pdo->prepare("SELECT id FROM students WHERE identity_hash=? LIMIT 1");
  $st->execute([$hash]);
  $studentId = (int)($st->fetchColumn() ?: 0);
  if ($studentId > 0) return $studentId;

  $st = $pdo->prepare(
    "SELECT id, master_student_id, first_name, last_name, date_of_birth
     FROM students
     WHERE date_of_birth=?
     ORDER BY id ASC"
  );
  $st->execute([$dateOfBirth]);
  $matches = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
    $candidateHash = student_identity_hash(
      (string)($row['first_name'] ?? ''),
      (string)($row['last_name'] ?? ''),
      (string)($row['date_of_birth'] ?? '')
    );
    if (!hash_equals($hash, $candidateHash)) continue;
    $matches[] = (int)(($row['master_student_id'] ?? 0) ?: ($row['id'] ?? 0));
  }
  $matches = array_values(array_unique(array_filter($matches, static fn(int $id): bool => $id > 0)));
  if (count($matches) > 1) {
    throw new RuntimeException('Mehrere unabhängige Schüler haben denselben Namen und dasselbe Geburtsdatum. Bitte Dublette prüfen und Zuordnung bestätigen.');
  }
  return $matches[0] ?? 0;
}

function assign_student_to_class(PDO $pdo, int $studentId, int $classId, bool $isActive = true): void {
  $studentId = app_canonical_student_id($pdo, $studentId);
  if ($studentId <= 0 || $classId <= 0) throw new InvalidArgumentException('Invalid student/class assignment.');
  $pdo->prepare(
    "INSERT INTO student_class_assignments (student_id, class_id, is_active)
     VALUES (?, ?, ?)
     ON DUPLICATE KEY UPDATE is_active=VALUES(is_active), updated_at=CURRENT_TIMESTAMP"
  )->execute([$studentId, $classId, $isActive ? 1 : 0]);
}

function student_is_assigned_to_class(PDO $pdo, int $studentId, int $classId, bool $activeOnly = false): bool {
  $studentId = app_canonical_student_id($pdo, $studentId);
  if ($studentId <= 0 || $classId <= 0) return false;
  $sql = "SELECT 1 FROM student_class_assignments WHERE student_id=? AND class_id=?";
  if ($activeOnly) $sql .= " AND is_active=1";
  $sql .= " LIMIT 1";
  $st = $pdo->prepare($sql);
  $st->execute([$studentId, $classId]);
  return (bool)$st->fetchColumn();
}

function unassign_student_from_class(PDO $pdo, int $studentId, int $classId): void {
  $studentId = app_canonical_student_id($pdo, $studentId);
  if ($studentId <= 0 || $classId <= 0) return;
  $pdo->prepare("DELETE FROM student_class_assignments WHERE student_id=? AND class_id=?")
    ->execute([$studentId, $classId]);
}

function primary_student_class_id(PDO $pdo, int $studentId, bool $activeOnly = false): int {
  $studentId = app_canonical_student_id($pdo, $studentId);
  if ($studentId <= 0) return 0;
  $sql =
    "SELECT sca.class_id
     FROM student_class_assignments sca
     INNER JOIN classes c ON c.id=sca.class_id
     WHERE sca.student_id=?";
  if ($activeOnly) $sql .= " AND sca.is_active=1 AND c.is_active=1";
  $sql .= " ORDER BY c.is_active DESC, c.school_year DESC, CASE c.period_label WHEN 'H2' THEN 2 ELSE 1 END DESC, c.id DESC LIMIT 1";
  $st = $pdo->prepare($sql);
  $st->execute([$studentId]);
  return (int)($st->fetchColumn() ?: 0);
}

// One-shot: allow switching language via ?lang=de|en
if (isset($_GET['lang'])) {
  ui_lang_set((string)$_GET['lang']);

  // Avoid breaking fetch/ajax calls. For normal GET navigations, strip ?lang=... and redirect.
  if (!is_ajax_request() && (string)($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
    $parts = parse_url($uri);
    $path = (string)($parts['path'] ?? '');
    $qs = (string)($parts['query'] ?? '');
    parse_str($qs, $q);
    unset($q['lang']);
    $newQs = http_build_query($q);
    header('Location: ' . $path . ($newQs ? ('?' . $newQs) : ''));
    exit;
  }
}


// Base path comes from config (prevents /admin/admin/... issues)
$basePath = (string)($config['app']['base_path'] ?? '');
$basePath = '/' . ltrim($basePath, '/');
$basePath = rtrim($basePath, '/');
if ($basePath === '/') $basePath = '';
define('APP_BASE_URL', $basePath);

function app_config(bool $forceReload = false): array {
  global $config;
  static $cfg = null;
  if ($cfg === null) $cfg = is_array($config ?? null) ? $config : (require APP_CONFIG_PATH);
  if ($forceReload) $cfg = require APP_CONFIG_PATH;
  return $cfg;
}

function brand(): array {
  $cfg = app_config();
  return $cfg['app']['brand'] ?? [
    'primary' => '#0b57d0',
    'secondary' => '#111111',
    'logo_path' => '',
    'org_name' => 'LEG Tool',
  ];
}

function url(string $path): string {
  $path = '/' . ltrim($path, '/');
  return APP_BASE_URL . $path;
}

function safe_login_next_path(string $nextRaw): string {
  $nextRaw = trim($nextRaw);
  if ($nextRaw === '' || preg_match('/[\x00-\x1F\x7F]/', $nextRaw)) return '';
  if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $nextRaw) || str_starts_with($nextRaw, '//')) return '';
  $parts = parse_url($nextRaw);
  if ($parts === false || isset($parts['host']) || isset($parts['scheme']) || isset($parts['user']) || isset($parts['pass'])) return '';
  $path = (string)($parts['path'] ?? '');
  $decodedPath = rawurldecode($path);
  if ($path === '' || $path[0] !== '/' || str_contains($decodedPath, '\\') || preg_match('~(?:^|/)\.\.(?:/|$)~', $decodedPath)) return '';
  if (APP_BASE_URL !== '' && $path !== APP_BASE_URL && !str_starts_with($path, APP_BASE_URL . '/')) return '';
  $query = (string)($parts['query'] ?? '');
  $fragment = (string)($parts['fragment'] ?? '');
  return $path . ($query !== '' ? ('?' . $query) : '') . ($fragment !== '' ? ('#' . $fragment) : '');
}

function redirect_to_full_login(string $nextRaw = '', string $requestedRole = '', ?bool $studentLogin = null): never {
  $next = safe_login_next_path($nextRaw);
  if ($next === '') {
    $requestUri = (string)($_SERVER['REQUEST_URI'] ?? '');
    $path = (string)(parse_url($requestUri, PHP_URL_PATH) ?? '');
    $query = (string)(parse_url($requestUri, PHP_URL_QUERY) ?? '');
    $next = safe_login_next_path($path . ($query !== '' ? ('?' . $query) : ''));
  }

  if ($studentLogin === null) {
    $requestPath = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');
    $studentPrefix = url('student/');
    $studentLogin = current_user() === null
      && (current_student() !== null || str_starts_with($requestPath, $studentPrefix));
  }

  $params = ['csrf_expired' => '1'];
  if ($next !== '') $params['next'] = $next;
  if (!$studentLogin && in_array($requestedRole, ['admin', 'teacher'], true)) {
    $params['role'] = $requestedRole;
  }

  $loginPath = $studentLogin ? 'student/login.php' : 'login.php';
  header('Location: ' . url($loginPath) . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986));
  exit;
}

/**
 * Outputs favicon link tags.
 *
 * Centralized so all areas (admin/teacher/student) render the same favicon(s)
 * and it keeps working when the app is installed in a subfolder (APP_BASE_URL).
 */
function render_favicons(): void {
  // Existing files in assets/icons
  $ico16 = url('assets/icons/favicon-16x16.png');
  $ico32 = url('assets/icons/favicon-32x32.png');
  $icoIco = url('assets/icons/lebtool-icon-big.ico');
  $apple = url('assets/icons/lebtool-icon-512x512.png');

  echo "\n    <!-- Favicons -->\n";
  echo '    <link rel="icon" href="' . h($icoIco) . '" sizes="any">' . "\n";
  echo '    <link rel="icon" type="image/png" sizes="32x32" href="' . h($ico32) . '">' . "\n";
  echo '    <link rel="icon" type="image/png" sizes="16x16" href="' . h($ico16) . '">' . "\n";
  // iOS / iPadOS home screen icon (best available size in repo)
  echo '    <link rel="apple-touch-icon" href="' . h($apple) . '">' . "\n";
}

function redirect(string $path): never {
  header('Location: ' . url($path));
  exit;
}

function absolute_url(string $path): string {
  $cfg = app_config();
  $override = $cfg['app']['public_base_url'] ?? '';
  if ($override) {
    return rtrim($override, '/') . '/' . ltrim($path, '/');
  }
  $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443');
  $scheme = $https ? 'https' : 'http';
  $host = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? 'localhost');
  return $scheme . '://' . $host . url($path);
}

function db(): PDO {
  static $pdo = null;
  if ($pdo) return $pdo;

  $cfg = app_config();
  $db = $cfg['db'];
  $driver = $db['driver'] ?? 'mysql';

  if ($driver === 'sqlite') {
    $dbPath = (string)($db['path'] ?? ':memory:');
    $pdo = new PDO('sqlite:' . $dbPath, null, null, [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
      PDO::ATTR_EMULATE_PREPARES => false,
    ]);
  } else {
    $port = $db['port'] ?? 3306;
    $charset = $db['charset'] ?? 'utf8mb4';
    $dsn = "mysql:host={$db['host']};port={$port};dbname={$db['name']};charset={$charset}";

    $pdo = new PDO($dsn, $db['user'], $db['pass'], [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
      PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    // Lightweight, additive schema migrations (shared-hosting friendly).
    // We only add missing columns / indexes that newer features rely on.
    // If DB user lacks ALTER privileges, the app will still run (features may be limited).
    ensure_schema($pdo);
  }
  return $pdo;
}

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

function session_guard_base64url_encode(string $value): string {
  return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function session_guard_base64url_decode(string $value): string|false {
  $padding = strlen($value) % 4;
  if ($padding !== 0) $value .= str_repeat('=', 4 - $padding);
  return base64_decode(strtr($value, '-_', '+/'), true);
}

function session_guard_signing_secret(): string {
  $cfg = app_config();
  return (string)($cfg['app']['password_pepper'] ?? '');
}

function session_guard_reauth_token(): string {
  $secret = session_guard_signing_secret();
  if ($secret === '') return '';

  $cfg = app_config();
  $timeout = max(0, (int)($cfg['app']['session_idle_timeout_seconds'] ?? (int)ini_get('session.gc_maxlifetime')));
  $claims = [
    'v' => 1,
    'iat' => time(),
    'exp' => time() + min(7 * 86400, max(12 * 3600, $timeout * 4)),
  ];
  if (isset($_SESSION['user']['id'])) {
    $claims['kind'] = 'user';
    $claims['id'] = (int)$_SESSION['user']['id'];
    $claims['role'] = (string)($_SESSION['user']['role'] ?? '');
    $claims['actual_role'] = (string)($_SESSION['user']['actual_role'] ?? $_SESSION['user']['role'] ?? '');
  } elseif (isset($_SESSION['student']['id'])) {
    $claims['kind'] = 'student';
    $claims['id'] = (int)$_SESSION['student']['id'];
  } else {
    return '';
  }

  $payload = session_guard_base64url_encode((string)json_encode($claims, JSON_UNESCAPED_SLASHES));
  $signature = session_guard_base64url_encode(hash_hmac('sha256', $payload, $secret, true));
  return $payload . '.' . $signature;
}

function session_guard_verify_reauth_token(string $token): ?array {
  $secret = session_guard_signing_secret();
  if ($secret === '' || substr_count($token, '.') !== 1) return null;
  [$payload, $signature] = explode('.', $token, 2);
  $expected = session_guard_base64url_encode(hash_hmac('sha256', $payload, $secret, true));
  if (!hash_equals($expected, $signature)) return null;
  $decoded = session_guard_base64url_decode($payload);
  if ($decoded === false) return null;
  $claims = json_decode($decoded, true);
  if (!is_array($claims) || (int)($claims['v'] ?? 0) !== 1) return null;
  if ((int)($claims['id'] ?? 0) <= 0 || (int)($claims['exp'] ?? 0) < time()) return null;
  if (!in_array((string)($claims['kind'] ?? ''), ['user', 'student'], true)) return null;
  return $claims;
}

function session_guard_idle_state(): array {
  $cfg = app_config();
  $timeout = max(0, (int)($cfg['app']['session_idle_timeout_seconds'] ?? (int)ini_get('session.gc_maxlifetime')));
  $lastActivity = isset($_SESSION['_last_activity']) ? (int)$_SESSION['_last_activity'] : time();
  $remaining = $timeout > 0 ? max(0, $timeout - max(0, time() - $lastActivity)) : 0;
  $warning = max(30, (int)($cfg['app']['session_warning_seconds'] ?? 300));
  if ($timeout > 0) $warning = min($warning, $timeout);
  return [
    'idle_timeout_seconds' => $timeout,
    'idle_remaining_seconds' => $remaining,
    'warning_seconds' => $warning,
    'server_time' => time(),
  ];
}

function render_session_guard_markup(): string {
  $kind = isset($_SESSION['user']['id']) ? 'user' : (isset($_SESSION['student']['id']) ? 'student' : '');
  if ($kind === '') return '';
  $reauthToken = session_guard_reauth_token();
  if ($reauthToken === '') return '';

  $idle = session_guard_idle_state();
  $config = [
    'statusUrl' => url('ajax/session_status.php'),
    'reauthUrl' => url('ajax/session_reauth.php'),
    'loginUrl' => $kind === 'student' ? url('student/login.php') : url('login.php'),
    'principalKind' => $kind,
    'principalLabel' => $kind === 'user'
      ? (string)($_SESSION['user']['email'] ?? $_SESSION['user']['display_name'] ?? '')
      : t('session.student_account', 'Schülerkonto'),
    'reauthToken' => $reauthToken,
    'csrfToken' => csrf_token(),
    'idleTimeoutSeconds' => $idle['idle_timeout_seconds'],
    'idleRemainingSeconds' => $idle['idle_remaining_seconds'],
    'warningSeconds' => $idle['warning_seconds'],
    'pollSeconds' => 30,
    'i18n' => [
      'warningTitle' => t('session.warning.title', 'Deine Sitzung läuft bald ab.'),
      'warningMessage' => t('session.warning.message', 'Ohne Aktivität wirst du in {time} abgemeldet.'),
      'staySignedIn' => t('session.stay_signed_in', 'Angemeldet bleiben'),
      'extending' => t('session.extending', 'Sitzung wird verlängert …'),
      'extended' => t('session.extended', 'Du bleibst angemeldet.'),
      'expiredTitle' => t('session.expired.title', 'Deine Sitzung ist abgelaufen.'),
      'expiredMessage' => t('session.inline_reauth.message', 'Melde dich hier erneut an. Deine Eingaben und die geöffnete Seite bleiben erhalten.'),
      'account' => t('session.account', 'Konto'),
      'password' => t('session.password', 'Passwort'),
      'loginCode' => t('session.login_code', 'Login-Code'),
      'signIn' => t('session.sign_in', 'Weiterarbeiten'),
      'signingIn' => t('session.signing_in', 'Anmeldung wird geprüft …'),
      'authFailed' => t('session.auth_failed', 'Die Anmeldung war nicht erfolgreich.'),
      'connectionFailed' => t('session.connection_failed', 'Die Verbindung konnte nicht geprüft werden. Bitte versuche es erneut.'),
    ],
  ];
  $json = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
  if (!is_string($json)) return '';
  $asset = __DIR__ . '/assets/session_guard.js';
  $version = is_file($asset) ? (string)filemtime($asset) : '1';
  return "\n  <script type=\"application/json\" data-session-guard-config>" . $json . "</script>\n" .
    '  <script src="' . h(url('assets/session_guard.js')) . '?v=' . rawurlencode($version) . '" defer data-session-guard-script></script>' . "\n";
}

function user_timezone_name(?string $override = null): string {
  $tz = $override ?? '';
  if (!is_string($tz) || trim($tz) === '') {
    $cfg = app_config();
    $tz = (string)($cfg['app']['timezone'] ?? '');
  }
  $tz = trim((string)$tz);
  if ($tz === '') return 'America/New_York';
  $normalized = normalize_db_timezone_string($tz, 'America/New_York');
  if (preg_match('/^[+-]\d{2}:\d{2}$/', $normalized)) return $normalized;
  try {
    return (new DateTimeZone($normalized))->getName();
  } catch (Throwable $e) {
    return 'America/New_York';
  }
}

function user_timezone(): DateTimeZone {
  return new DateTimeZone(user_timezone_name());
}

function normalize_db_timezone_string(string $tz, string $fallback = 'UTC'): string {
  $tz = trim($tz);
  if ($tz === '') return $fallback;
  if (preg_match('/^[+-]\d{2}:\d{2}$/', $tz)) return $tz;
  if ($tz === 'SYSTEM') return $fallback;
  try {
    return (new DateTimeZone($tz))->getName();
  } catch (Throwable $e) {
    // continue with abbreviation lookup
  }

  $abbr = strtolower($tz);
  $abbrs = timezone_abbreviations_list();
  $candidates = $abbrs[$abbr] ?? [];
  $candidates = array_values(array_filter($candidates, static function ($item): bool {
    return is_array($item) && !empty($item['timezone_id']);
  }));
  usort($candidates, static function (array $a, array $b): int {
    return strcmp((string)$a['timezone_id'], (string)$b['timezone_id']);
  });

  $preferredPrefixes = ['America/', 'Europe/', 'UTC', 'Etc/', 'Australia/', 'Asia/', 'Africa/'];
  $selected = '';
  foreach ($preferredPrefixes as $prefix) {
    foreach ($candidates as $candidate) {
      $id = (string)$candidate['timezone_id'];
      if ($id === '') continue;
      if ($prefix === 'UTC') {
        if ($id === 'UTC') {
          $selected = $id;
          break 2;
        }
      } elseif (str_starts_with($id, $prefix)) {
        $selected = $id;
        break 2;
      }
    }
  }
  if ($selected === '' && $candidates) {
    $selected = (string)$candidates[0]['timezone_id'];
  }

  if ($selected !== '') {
    try {
      return (new DateTimeZone($selected))->getName();
    } catch (Throwable $e) {
      return $fallback;
    }
  }
  return $fallback;
}

function persist_config_define(string $key, string $value): bool {
  $path = APP_CONFIG_PATH;
  if (!is_file($path) || !is_writable($path)) return false;

  $contents = file_get_contents($path);
  if ($contents === false) return false;

  $escapedValue = addcslashes($value, "\\'");
  $defineLine = "define('" . $key . "', '" . $escapedValue . "');";
  $pattern = '~define\\(\\s*[\'"]' . preg_quote($key, '~') . '[\'"]\\s*,\\s*[\'"].*?[\'"]\\s*\\)\\s*;~s';
  $newContents = $contents;
  if (preg_match($pattern, $contents)) {
    $newContents = preg_replace($pattern, $defineLine, $contents, 1) ?? $contents;
  } else {
    if (preg_match('/<\\?php\\s*/', $contents, $m, PREG_OFFSET_CAPTURE)) {
      $pos = $m[0][1] + strlen($m[0][0]);
      $newContents = substr_replace($contents, "\n" . $defineLine . "\n", $pos, 0);
    } else {
      $newContents = "<?php\n" . $defineLine . "\n" . $contents;
    }
  }

  $dir = dirname($path);
  $tmp = tempnam($dir, 'cfg');
  if ($tmp !== false) {
    if (file_put_contents($tmp, $newContents) !== false) {
      if (@rename($tmp, $path)) return true;
    }
    @unlink($tmp);
  }
  return file_put_contents($path, $newContents) !== false;
}

function db_detect_timezone(PDO $pdo, string $fallback = 'UTC'): string {
  static $cached = null;
  if (is_string($cached) && $cached !== '') return $cached;

  if (defined('DB_DATETIME_TZ') && DB_DATETIME_TZ !== '') {
    $tz = normalize_db_timezone_string((string)DB_DATETIME_TZ, $fallback);
    $cached = $tz;
    return $tz;
  }

  $detected = $fallback;
  try {
    $row = $pdo->query(
      "SELECT\n" .
      "  @@global.time_zone   AS global_tz,\n" .
      "  @@session.time_zone  AS session_tz,\n" .
      "  @@system_time_zone   AS system_tz"
    )->fetch(PDO::FETCH_ASSOC) ?: [];
    $session = trim((string)($row['session_tz'] ?? ''));
    $global = trim((string)($row['global_tz'] ?? ''));
    $system = trim((string)($row['system_tz'] ?? ''));

    $candidate = '';
    if ($session !== '' && strtoupper($session) !== 'SYSTEM') {
      $candidate = $session;
    } elseif ($global !== '' && strtoupper($global) !== 'SYSTEM') {
      $candidate = $global;
    } elseif ($system !== '') {
      $candidate = $system;
    }

    $detected = normalize_db_timezone_string($candidate, $fallback);
  } catch (Throwable $e) {
    $detected = $fallback;
  }

  $cached = $detected;
  persist_config_define('DB_DATETIME_TZ', $detected);
  return $detected;
}

function db_datetime_to_user_datetime(?string $dbDateTime, ?string $userTz = null): ?DateTimeImmutable {
  if ($dbDateTime === null) return null;
  $dbDateTime = trim((string)$dbDateTime);
  if ($dbDateTime === '' || $dbDateTime === '0000-00-00 00:00:00') return null;
  try {
    $pdo = db();
    $dbTz = db_detect_timezone($pdo);
    $userTz = user_timezone_name($userTz);
    $dt = new DateTimeImmutable($dbDateTime, new DateTimeZone($dbTz));
    return $dt->setTimezone(new DateTimeZone($userTz));
  } catch (Throwable $e) {
    return null;
  }
}

function db_datetime_to_user_local(?string $dbDateTime, ?string $userTz = null, string $format = 'd.m.Y H:i'): ?string {
  $dt = db_datetime_to_user_datetime($dbDateTime, $userTz);
  return $dt ? $dt->format($format) : null;
}

function db_datetime_to_user_date(?string $dbDateTime, ?string $userTz = null, string $format = 'd.m.Y'): ?string {
  return db_datetime_to_user_local($dbDateTime, $userTz, $format);
}

function user_local_datetime_to_db(?DateTimeImmutable $localDateTime, ?string $userTz = null): ?DateTimeImmutable {
  if (!$localDateTime) return null;
  try {
    $pdo = db();
    $dbTz = db_detect_timezone($pdo);
    $userTz = user_timezone_name($userTz);
    $localized = $localDateTime->setTimezone(new DateTimeZone($userTz));
    return $localized->setTimezone(new DateTimeZone($dbTz));
  } catch (Throwable $e) {
    return null;
  }
}

function render_local_datetime(?string $value, string $format = 'd.m.Y H:i', string $empty = '–'): string {
  $dt = db_datetime_to_user_datetime($value);
  if (!$dt) return h($empty);
  $iso = $dt->format('c');
  $formatted = $dt->format($format);
  return '<time data-dt="' . h($iso) . '">' . h($formatted) . '</time>';
}

function render_local_datetime_title_attr(?string $value, string $format = 'd.m.Y H:i'): string {
  $dt = db_datetime_to_user_datetime($value);
  if (!$dt) return '';
  $iso = $dt->format('c');
  $formatted = $dt->format($format);
  return ' data-dt-title="' . h($iso) . '" title="' . h($formatted) . '"';
}

function end_of_day_after_days(int $days, ?DateTimeImmutable $base = null): string {
  if ($days < 0) $days = 0;
  $tz = user_timezone();
  $base = $base ? $base->setTimezone($tz) : new DateTimeImmutable('today', $tz);
  $start = $base->setTime(0, 0, 0);
  $target = $start->modify('+' . $days . ' days')->setTime(23, 59, 59);
  $dbTarget = user_local_datetime_to_db($target);
  return ($dbTarget ?? $target)->format('Y-m-d H:i:s');
}

function submission_deadline_types(): array {
  return [
    'student' => ['label' => t('deadline.type.student', 'Schüler-Abgabe')],
    'delegation' => ['label' => t('deadline.type.delegation', 'Delegations-Abgabe')],
    'teacher' => ['label' => t('deadline.type.teacher', 'Lehrkraft-Abgabe')],
  ];
}

function fetch_submission_deadlines(PDO $pdo, string $schoolYear, ?string $periodLabel = null): array {
  $schoolYear = trim($schoolYear);
  if ($schoolYear === '') return [];
  if (!db_has_table($pdo, 'submission_deadlines')) return [];
  $periodLabel = normalize_class_period_label($periodLabel);
  $st = $pdo->prepare("SELECT deadline_key, due_at FROM submission_deadlines WHERE school_year=? AND period_label=?");
  $st->execute([$schoolYear, $periodLabel]);
  $rows = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $key = (string)($row['deadline_key'] ?? '');
    if ($key === '') continue;
    $rows[$key] = $row;
  }
  return $rows;
}

function parse_user_datetime_local(?string $input): ?DateTimeImmutable {
  $value = trim((string)$input);
  if ($value === '') return null;
  $tz = user_timezone();
  $formats = ['Y-m-d\TH:i', 'Y-m-d H:i'];
  foreach ($formats as $format) {
    $dt = DateTimeImmutable::createFromFormat($format, $value, $tz);
    if ($dt instanceof DateTimeImmutable) return $dt;
  }
  try {
    return new DateTimeImmutable($value, $tz);
  } catch (Throwable $e) {
    return null;
  }
}

function deadline_remaining_info(?string $dbDateTime, ?DateTimeImmutable $now = null): ?array {
  $dt = db_datetime_to_user_datetime($dbDateTime);
  if (!$dt) return null;
  $now = $now ?: new DateTimeImmutable('now', user_timezone());
  $diffSeconds = $dt->getTimestamp() - $now->getTimestamp();
  $absSeconds = abs($diffSeconds);
  if ($absSeconds < 60) {
    $value = 1;
    $unit = 'minute';
  } elseif ($absSeconds < 3600) {
    $value = (int)ceil($absSeconds / 60);
    $unit = 'minute';
  } elseif ($absSeconds < 86400) {
    $value = (int)ceil($absSeconds / 3600);
    $unit = 'hour';
  } else {
    $value = (int)ceil($absSeconds / 86400);
    $unit = 'day';
  }
  $unitKey = $value === 1 ? 'deadline.unit.' . $unit : 'deadline.unit.' . $unit . '_plural';
  $unitLabel = t($unitKey, $unit);
  $timeLabel = $value . ' ' . $unitLabel;
  $template = $diffSeconds >= 0
    ? t('deadline.remaining.in', 'noch {time}')
    : t('deadline.remaining.overdue', '{time} überfällig');
  $label = str_replace('{time}', $timeLabel, $template);
  if ($diffSeconds <= 0) {
    $status = 'red';
  } elseif ($diffSeconds <= 3 * 86400) {
    $status = 'red';
  } elseif ($diffSeconds <= 7 * 86400) {
    $status = 'yellow';
  } else {
    $status = 'green';
  }
  return [
    'label' => $label,
    'status' => $status,
    'seconds' => $diffSeconds,
  ];
}

function render_history_replace_state_script(): void {
  echo "\n  <script data-history-replace-state>\n";
  echo "    if (window.history && window.history.replaceState) {\n";
  echo "      window.history.replaceState(null, document.title, window.location.href);\n";
  echo "    }\n";
  echo "  </script>\n";
}

function report_cleanup_delete_instances(PDO $pdo, array $reportIds): void {
  $reportIds = array_values(array_unique(array_filter(array_map('intval', $reportIds), fn($v) => $v > 0)));
  if (!$reportIds) return;
  $in = implode(',', array_fill(0, count($reportIds), '?'));
  $pdo->prepare("DELETE FROM field_values WHERE report_instance_id IN ($in)")->execute($reportIds);
  if (db_has_table($pdo, 'field_value_history')) {
    $pdo->prepare("DELETE FROM field_value_history WHERE report_instance_id IN ($in)")->execute($reportIds);
  }
  $pdo->prepare("DELETE FROM report_instances WHERE id IN ($in)")->execute($reportIds);
}

function cleanup_report_instances_missing_period(PDO $pdo): void {
  if (!db_has_table($pdo, 'report_instances') || !db_has_table($pdo, 'students') || !db_has_table($pdo, 'classes')) return;

  $pdo->exec(
    "UPDATE report_instances ri
     JOIN students s ON s.id=ri.student_id
     JOIN classes c ON c.id=s.class_id
     SET ri.school_year = CASE WHEN COALESCE(TRIM(ri.school_year), '')='' THEN c.school_year ELSE ri.school_year END,
         ri.period_label = CASE WHEN COALESCE(TRIM(ri.period_label), '')='' THEN c.period_label ELSE ri.period_label END
     WHERE ri.student_id IS NOT NULL
       AND (COALESCE(TRIM(ri.school_year), '')='' OR COALESCE(TRIM(ri.period_label), '')='')"
  );

  $st = $pdo->query(
    "SELECT id
     FROM report_instances
     WHERE student_id IS NOT NULL
       AND (COALESCE(TRIM(school_year), '')='' OR COALESCE(TRIM(period_label), '')='')"
  );
  $reportIds = array_map(fn($r) => (int)$r['id'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
  report_cleanup_delete_instances($pdo, $reportIds);
}

function cleanup_duplicate_student_report_instances(PDO $pdo): void {
  if (!db_has_table($pdo, 'report_instances') || !db_has_table($pdo, 'students')) return;

  $st = $pdo->query(
    "SELECT COALESCE(s.master_student_id, s.id) AS canonical_student_id,
            ri.school_year,
            ri.period_label,
            GROUP_CONCAT(ri.id ORDER BY ri.updated_at DESC, ri.id DESC SEPARATOR ',') AS report_ids,
            COUNT(*) AS cnt
     FROM report_instances ri
     JOIN students s ON s.id=ri.student_id
     WHERE ri.student_id IS NOT NULL
       AND COALESCE(TRIM(ri.school_year), '')<>''
       AND COALESCE(TRIM(ri.period_label), '')<>''
     GROUP BY canonical_student_id, ri.school_year, ri.period_label
     HAVING COUNT(*) > 1"
  );

  $deleteIds = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
    $ids = array_values(array_filter(array_map('intval', explode(',', (string)($row['report_ids'] ?? ''))), fn($v) => $v > 0));
    if (count($ids) <= 1) continue;
    $deleteIds = array_merge($deleteIds, array_slice($ids, 1));
  }

  report_cleanup_delete_instances($pdo, $deleteIds);
}

function report_status_supports_final(PDO $pdo): bool {
  if (!db_has_table($pdo, 'report_instances') || !db_has_column($pdo, 'report_instances', 'status')) return false;
  $st = $pdo->prepare(
    "SELECT COLUMN_TYPE
     FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='report_instances' AND COLUMN_NAME='status'
     LIMIT 1"
  );
  $st->execute();
  $columnType = strtolower((string)($st->fetchColumn() ?: ''));
  return $columnType !== '' && strpos($columnType, "'final'") !== false;
}

function ensure_report_final_status(PDO $pdo): bool {
  if (report_status_supports_final($pdo)) return true;
  try {
    $pdo->exec(
      "ALTER TABLE report_instances
       MODIFY COLUMN status ENUM('draft','submitted','locked','final')
       COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'draft'"
    );
  } catch (Throwable $e) {
    return false;
  }
  return report_status_supports_final($pdo);
}

function finalize_reports_for_class(PDO $pdo, int $classId, int $finalizedByUserId = 0): int {
  if ($classId <= 0 || !report_status_supports_final($pdo)) return 0;
  $stClass = $pdo->prepare(
    "SELECT id, school_year, period_label
     FROM classes
     WHERE id=?
     LIMIT 1"
  );
  $stClass->execute([$classId]);
  $class = $stClass->fetch(PDO::FETCH_ASSOC);
  if (!$class) return 0;

  $schoolYear = trim((string)($class['school_year'] ?? ''));
  $periodLabel = normalize_class_period_label((string)($class['period_label'] ?? 'Standard'));
  if ($schoolYear === '') return 0;

  $stStudents = $pdo->prepare(
    "UPDATE report_instances ri
     INNER JOIN students s ON s.id=ri.student_id
     INNER JOIN student_class_assignments sca
       ON sca.student_id=COALESCE(NULLIF(s.master_student_id, 0), s.id) AND sca.class_id=?
     SET ri.status='final',
         ri.locked_by_user_id=IF(? > 0, ?, ri.locked_by_user_id),
         ri.locked_at=COALESCE(ri.locked_at, NOW()),
         ri.updated_at=ri.updated_at
     WHERE ri.school_year=? AND ri.period_label=? AND ri.status<>'final'
       AND NOT EXISTS (
         SELECT 1
         FROM student_class_assignments active_sca
         INNER JOIN classes active_c
           ON active_c.id=active_sca.class_id
          AND active_c.is_active=1
          AND active_c.school_year=ri.school_year
          AND active_c.period_label=ri.period_label
         LEFT JOIN school_periods active_sp
           ON active_sp.school_year=active_c.school_year
          AND active_sp.period_label=active_c.period_label
         WHERE active_sca.student_id=COALESCE(NULLIF(s.master_student_id, 0), s.id)
           AND active_sca.is_active=1
           AND (active_sp.id IS NULL OR active_sp.is_active=1)
       )"
  );
  $stStudents->execute([$classId, $finalizedByUserId, $finalizedByUserId, $schoolYear, $periodLabel]);
  $changed = $stStudents->rowCount();

  $stClassReport = $pdo->prepare(
    "UPDATE report_instances
     SET status='final',
         locked_by_user_id=IF(? > 0, ?, locked_by_user_id),
         locked_at=COALESCE(locked_at, NOW()),
         updated_at=updated_at
     WHERE student_id IS NULL AND school_year=? AND period_label=? AND status<>'final'"
  );
  $stClassReport->execute([
    $finalizedByUserId,
    $finalizedByUserId,
    $schoolYear,
    class_report_period_label($classId, $periodLabel),
  ]);

  return $changed + $stClassReport->rowCount();
}

function finalize_reports_for_archived_classes(PDO $pdo, int $finalizedByUserId = 0): int {
  if (!report_status_supports_final($pdo)) return 0;
  $st = $pdo->query(
    "SELECT DISTINCT c.id
     FROM classes c
     LEFT JOIN school_periods sp
       ON sp.school_year=c.school_year AND sp.period_label=c.period_label
     WHERE (c.is_active=0 OR (sp.id IS NOT NULL AND sp.is_active=0))
       AND (
         EXISTS (
           SELECT 1
           FROM student_class_assignments sca
           INNER JOIN students s
             ON COALESCE(NULLIF(s.master_student_id, 0), s.id)=sca.student_id
           INNER JOIN report_instances ri
             ON ri.student_id=s.id
            AND ri.school_year=c.school_year
            AND ri.period_label=c.period_label
            AND ri.status<>'final'
           WHERE sca.class_id=c.id
             AND NOT EXISTS (
               SELECT 1
               FROM student_class_assignments active_sca
               INNER JOIN classes active_c
                 ON active_c.id=active_sca.class_id
                AND active_c.is_active=1
                AND active_c.school_year=ri.school_year
                AND active_c.period_label=ri.period_label
               LEFT JOIN school_periods active_sp
                 ON active_sp.school_year=active_c.school_year
                AND active_sp.period_label=active_c.period_label
               WHERE active_sca.student_id=COALESCE(NULLIF(s.master_student_id, 0), s.id)
                 AND active_sca.is_active=1
                 AND (active_sp.id IS NULL OR active_sp.is_active=1)
             )
         )
         OR EXISTS (
           SELECT 1
           FROM report_instances class_ri
           WHERE class_ri.student_id IS NULL
             AND class_ri.school_year=c.school_year
             AND class_ri.status<>'final'
             AND class_ri.period_label IN (
               CONCAT('__class__:', c.id),
               CONCAT('__class__:', c.id, ':', c.period_label)
             )
         )
       )
     ORDER BY c.id ASC"
  );
  $changed = 0;
  foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $classId) {
    $changed += finalize_reports_for_class($pdo, (int)$classId, $finalizedByUserId);
  }
  return $changed;
}

function delete_student_report_permanently(PDO $pdo, int $reportId, int $reviewedByUserId = 0): ?array {
  if ($reportId <= 0) return null;
  $stReport = $pdo->prepare(
    "SELECT ri.id, ri.template_id, ri.school_year, ri.period_label,
            COALESCE(NULLIF(s.master_student_id, 0), s.id) AS canonical_student_id,
            s.first_name, s.last_name, t.name AS template_name
     FROM report_instances ri
     INNER JOIN students s ON s.id=ri.student_id
     LEFT JOIN templates t ON t.id=ri.template_id
     WHERE ri.id=? AND ri.student_id IS NOT NULL
     LIMIT 1"
  );
  $stReport->execute([$reportId]);
  $report = $stReport->fetch(PDO::FETCH_ASSOC);
  if (!$report) return null;

  if (db_has_table($pdo, 'report_deletion_requests')) {
    $pdo->prepare(
      "UPDATE report_deletion_requests
       SET reviewed_by_user_id=CASE WHEN status='pending' AND ? > 0 THEN ? ELSE reviewed_by_user_id END,
           reviewed_at=CASE WHEN status='pending' THEN NOW() ELSE reviewed_at END,
           status=CASE WHEN status='pending' THEN 'approved' ELSE status END,
           report_instance_id=NULL,
           updated_at=NOW()
       WHERE report_instance_id=?"
    )->execute([$reviewedByUserId, $reviewedByUserId, $reportId]);
  }

  $linkIds = [];
  if (db_has_table($pdo, 'parent_portal_links')) {
    $stLinks = $pdo->prepare("SELECT id FROM parent_portal_links WHERE report_instance_id=?");
    $stLinks->execute([$reportId]);
    $linkIds = array_values(array_filter(array_map('intval', $stLinks->fetchAll(PDO::FETCH_COLUMN) ?: []), fn($id) => $id > 0));
  }
  if ($linkIds) {
    $in = implode(',', array_fill(0, count($linkIds), '?'));
    if (db_has_table($pdo, 'parent_feedback')) {
      $pdo->prepare("DELETE FROM parent_feedback WHERE link_id IN ($in)")->execute($linkIds);
    }
    if (db_has_table($pdo, 'parent_meeting_feedback') && db_has_column($pdo, 'parent_meeting_feedback', 'link_id')) {
      $pdo->prepare("DELETE FROM parent_meeting_feedback WHERE link_id IN ($in)")->execute($linkIds);
    }
  }
  if (db_has_table($pdo, 'parent_portal_links')) {
    $pdo->prepare("DELETE FROM parent_portal_links WHERE report_instance_id=?")->execute([$reportId]);
  }
  if (db_has_table($pdo, 'field_value_history')) {
    $pdo->prepare("DELETE FROM field_value_history WHERE report_instance_id=?")->execute([$reportId]);
  }
  $pdo->prepare("DELETE FROM field_values WHERE report_instance_id=?")->execute([$reportId]);
  $stDelete = $pdo->prepare("DELETE FROM report_instances WHERE id=? AND student_id IS NOT NULL");
  $stDelete->execute([$reportId]);
  if ($stDelete->rowCount() !== 1) return null;
  return $report;
}

// --------------------
// Schema (additive migrations)
// --------------------

function ensure_ag_tables(PDO $pdo): void {
  if (!db_has_table($pdo, 'ag_catalog')) {
    $pdo->exec(
      "CREATE TABLE ag_catalog (
" .
      "  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
" .
      "  school_year VARCHAR(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
" .
      "  period_label VARCHAR(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Standard',
" .
      "  ag_name VARCHAR(190) COLLATE utf8mb4_unicode_ci NOT NULL,
" .
      "  is_active TINYINT(1) NOT NULL DEFAULT 1,
" .
      "  sort_order INT NOT NULL DEFAULT 0,
" .
      "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
" .
      "  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
" .
      "  PRIMARY KEY (id),
" .
      "  UNIQUE KEY uq_ag_catalog_name (ag_name),
" .
      "  KEY idx_ag_catalog_name (ag_name)
" .
      ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    );
  }

  if (!db_has_table($pdo, 'ag_catalog_semester')) {
    $pdo->exec(
      "CREATE TABLE ag_catalog_semester (
" .
      "  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
" .
      "  ag_id BIGINT UNSIGNED NOT NULL,
" .
      "  school_year VARCHAR(20) COLLATE utf8mb4_unicode_ci NOT NULL,
" .
      "  period_label VARCHAR(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Standard',
" .
      "  is_active TINYINT(1) NOT NULL DEFAULT 1,
" .
      "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
" .
      "  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
" .
      "  PRIMARY KEY (id),
" .
      "  UNIQUE KEY uq_ag_catalog_semester_scope (ag_id, school_year, period_label),
" .
      "  KEY idx_ag_catalog_semester_lookup (school_year, period_label, is_active),
" .
      "  KEY idx_ag_catalog_semester_ag (ag_id)
" .
      ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    );
  }

  if (!db_has_index($pdo, 'ag_catalog', 'uq_ag_catalog_name')) {
    try {
      if (db_has_index($pdo, 'ag_catalog', 'uq_ag_catalog_scope_name')) {
        $pdo->exec("DROP INDEX uq_ag_catalog_scope_name ON ag_catalog");
      }
    } catch (Throwable $e) {
      // ignore
    }
    try {
      $pdo->exec("CREATE UNIQUE INDEX uq_ag_catalog_name ON ag_catalog (ag_name)");
    } catch (Throwable $e) {
      // ignore on hosts without ALTER privileges
    }
  }

  if (db_has_table($pdo, 'ag_catalog_semester') && db_has_table($pdo, 'ag_catalog')) {
    try {
      $rows = $pdo->query("SELECT id, school_year, period_label, ag_name, is_active FROM ag_catalog ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
      $canonicalByName = [];
      foreach ($rows as $r) {
        $id = (int)($r['id'] ?? 0);
        $name = trim((string)($r['ag_name'] ?? ''));
        if ($id <= 0 || $name === '') continue;
        if (!isset($canonicalByName[$name])) $canonicalByName[$name] = $id;
      }

      if ($canonicalByName) {
        $insSem = $pdo->prepare(
          "INSERT INTO ag_catalog_semester (ag_id, school_year, period_label, is_active) VALUES (?,?,?,?)
" .
          "ON DUPLICATE KEY UPDATE is_active=VALUES(is_active), updated_at=NOW()"
        );
        foreach ($rows as $r) {
          $name = trim((string)($r['ag_name'] ?? ''));
          $sy = trim((string)($r['school_year'] ?? ''));
          if ($name === '' || $sy === '') continue;
          $canonicalId = (int)$canonicalByName[$name];
          $pl = normalize_class_period_label((string)($r['period_label'] ?? 'Standard'));
          $insSem->execute([$canonicalId, $sy, $pl, ((int)($r['is_active'] ?? 0) === 1 ? 1 : 0)]);
        }

        if (db_has_table($pdo, 'student_ag_assignments')) {
          $mapStmt = $pdo->query("SELECT id, ag_name FROM ag_catalog");
          $nameById = [];
          foreach ($mapStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $nameById[(int)$r['id']] = trim((string)($r['ag_name'] ?? ''));
          }
          $upd = $pdo->prepare("UPDATE student_ag_assignments SET ag_id=? WHERE ag_id=?");
          foreach ($nameById as $oldId => $name) {
            if ($name === '' || !isset($canonicalByName[$name])) continue;
            $newId = (int)$canonicalByName[$name];
            if ($newId !== (int)$oldId) $upd->execute([$newId, (int)$oldId]);
          }
        }

        $canonicalIds = array_values(array_unique(array_map('intval', array_values($canonicalByName))));
        if ($canonicalIds) {
          $in = implode(',', array_map('intval', $canonicalIds));
          $pdo->exec("DELETE FROM ag_catalog WHERE id NOT IN ($in)");
        }
      }
    } catch (Throwable $e) {
      // ignore best-effort migration
    }
  }

  if (!db_has_table($pdo, 'student_ag_assignments')) {
    $pdo->exec(
      "CREATE TABLE student_ag_assignments (
" .
      "  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
" .
      "  student_id BIGINT UNSIGNED NOT NULL,
" .
      "  class_id BIGINT UNSIGNED NOT NULL,
" .
      "  ag_id BIGINT UNSIGNED NOT NULL,
" .
      "  school_year VARCHAR(20) COLLATE utf8mb4_unicode_ci NOT NULL,
" .
      "  period_label VARCHAR(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Standard',
" .
      "  created_by_user_id BIGINT UNSIGNED DEFAULT NULL,
" .
      "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
" .
      "  PRIMARY KEY (id),
" .
      "  UNIQUE KEY uq_student_ag_scope (student_id, ag_id, school_year, period_label),
" .
      "  KEY idx_student_ag_lookup (class_id, school_year, period_label)
" .
      ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    );
  }
}


function ensure_schema(PDO $pdo): void {
  static $did = false;
  if ($did) return;
  $did = true;

  try {
    // Subgroup delegation keys contain "main group::subgroup" and therefore
    // need more room than the historic main-group-only value.
    if (db_has_table($pdo, 'class_group_delegations') && db_column_character_length($pdo, 'class_group_delegations', 'group_key') < 190) {
      try {
        $pdo->exec("ALTER TABLE class_group_delegations MODIFY COLUMN group_key VARCHAR(190) COLLATE utf8mb4_unicode_ci NOT NULL");
      } catch (Throwable $e) {
        // Keep the rest of the additive migrations available on restricted hosting.
      }
    }
    if (db_has_table($pdo, 'class_group_delegations')) {
      $delegationReopenColumns = [
        'reopen_requested_at' => "DATETIME DEFAULT NULL AFTER note",
        'reopen_requested_by_user_id' => "BIGINT UNSIGNED DEFAULT NULL AFTER reopen_requested_at",
        'reopen_reviewer_user_id' => "BIGINT UNSIGNED DEFAULT NULL AFTER reopen_requested_by_user_id",
        'reopen_token_hash' => "CHAR(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER reopen_reviewer_user_id",
        'reopen_token_expires_at' => "DATETIME DEFAULT NULL AFTER reopen_token_hash",
      ];
      foreach ($delegationReopenColumns as $column => $definition) {
        if (db_has_column($pdo, 'class_group_delegations', $column)) continue;
        try {
          $pdo->exec("ALTER TABLE class_group_delegations ADD COLUMN {$column} {$definition}");
        } catch (Throwable $e) {
          // Keep unrelated migrations available if a shared host rejects this ALTER.
        }
      }
      if (!db_has_index($pdo, 'class_group_delegations', 'uq_class_group_deleg_reopen_token')) {
        try {
          $pdo->exec("CREATE UNIQUE INDEX uq_class_group_deleg_reopen_token ON class_group_delegations (reopen_token_hash)");
        } catch (Throwable $e) {
          // The request still remains safe because random token hashes are checked with the delegation id.
        }
      }
    }
    if (db_has_table($pdo, 'class_child_group_unlocks') && db_column_character_length($pdo, 'class_child_group_unlocks', 'group_key') < 190) {
      try {
        $pdo->exec("ALTER TABLE class_child_group_unlocks MODIFY COLUMN group_key VARCHAR(190) COLLATE utf8mb4_unicode_ci NOT NULL");
      } catch (Throwable $e) {
        // Keep the rest of the additive migrations available on restricted hosting.
      }
    }

    // --- classes: add period_label + grade_level + label (keeps legacy `name`)
    if (!db_has_column($pdo, 'classes', 'period_label')) {
      $pdo->exec("ALTER TABLE classes ADD COLUMN period_label VARCHAR(50) NOT NULL DEFAULT 'Standard' AFTER school_year");
    }
    if (!db_has_column($pdo, 'classes', 'grade_level')) {
      $pdo->exec("ALTER TABLE classes ADD COLUMN grade_level INT NULL AFTER school_year");
    }
    if (!db_has_column($pdo, 'classes', 'label')) {
      $pdo->exec("ALTER TABLE classes ADD COLUMN label VARCHAR(10) NULL AFTER grade_level");
    }

    // Helpful unique indexes: allow multiple half-years per class
    if (db_has_index($pdo, 'classes', 'uq_classes_year_name')) {
      try {
        $pdo->exec("DROP INDEX uq_classes_year_name ON classes");
      } catch (Throwable $e) {
        // ignore (shared hosting without ALTER privilege)
      }
    }
    if (!db_has_index($pdo, 'classes', 'uq_classes_year_name_period')) {
      try {
        $pdo->exec("CREATE UNIQUE INDEX uq_classes_year_name_period ON classes (school_year, period_label, name)");
      } catch (Throwable $e) {
        // ignore (shared hosting without ALTER privilege)
      }
    }
    if (db_has_index($pdo, 'classes', 'uq_classes_year_grade_label')) {
      try {
        $pdo->exec("DROP INDEX uq_classes_year_grade_label ON classes");
      } catch (Throwable $e) {
        // ignore (shared hosting without ALTER privilege)
      }
    }
    if (!db_has_index($pdo, 'classes', 'uq_classes_year_grade_label_period')) {
      try {
        $pdo->exec("CREATE UNIQUE INDEX uq_classes_year_grade_label_period ON classes (school_year, period_label, grade_level, label)");
      } catch (Throwable $e) {
        // ignore (shared hosting without ALTER privilege)
      }
    }

    // --- students: add master_student_id to support rollover/copy without re-entry
    if (!db_has_column($pdo, 'students', 'master_student_id')) {
      $pdo->exec("ALTER TABLE students ADD COLUMN master_student_id BIGINT UNSIGNED NULL AFTER id");
    }
    if (!db_has_index($pdo, 'students', 'idx_students_master')) {
      $pdo->exec("CREATE INDEX idx_students_master ON students (master_student_id)");
    }

    // Canonical student identity: first name + last name + date of birth.
    // Legacy semester copies remain available for historical foreign keys, but
    // only the canonical row receives an identity hash and class assignments.
    $identityMigrationNeeded = !db_has_column($pdo, 'students', 'identity_hash');
    if ($identityMigrationNeeded) {
      $pdo->exec("ALTER TABLE students ADD COLUMN identity_hash CHAR(64) NULL AFTER master_student_id");
    }
    $identityMigrationNeeded = $identityMigrationNeeded || !db_has_index($pdo, 'students', 'uq_students_identity_hash');
    if ($identityMigrationNeeded) {
      $identityRows = $pdo->query(
        "SELECT id, master_student_id, first_name, last_name, date_of_birth
         FROM students
         ORDER BY id ASC"
      )->fetchAll(PDO::FETCH_ASSOC) ?: [];
      $rowsById = [];
      foreach ($identityRows as $identityRow) $rowsById[(int)$identityRow['id']] = $identityRow;

      // Existing master links are explicit identity decisions. Equal data in
      // independent rows is a conflict and must not be merged automatically.
      $canonicalHashes = [];
      foreach ($identityRows as $identityRow) {
        $studentId = (int)($identityRow['id'] ?? 0);
        $masterId = (int)($identityRow['master_student_id'] ?? 0);
        $canonicalId = $masterId > 0 && isset($rowsById[$masterId]) ? $masterId : $studentId;
        if (isset($canonicalHashes[$canonicalId])) continue;
        $canonicalRow = $rowsById[$canonicalId] ?? $identityRow;
        $canonicalHashes[$canonicalId] = student_identity_hash(
          (string)($canonicalRow['first_name'] ?? ''),
          (string)($canonicalRow['last_name'] ?? ''),
          (string)($canonicalRow['date_of_birth'] ?? '')
        );
      }

      $canonicalIdsByHash = [];
      foreach ($canonicalHashes as $canonicalId => $identityHash) {
        $canonicalIdsByHash[$identityHash][] = (int)$canonicalId;
      }
      $pdo->exec("UPDATE students SET identity_hash=NULL WHERE identity_hash IS NOT NULL");
      $setCanonicalIdentity = $pdo->prepare("UPDATE students SET identity_hash=? WHERE id=?");
      foreach ($canonicalIdsByHash as $identityHash => $canonicalIds) {
        if (count($canonicalIds) !== 1) continue;
        $setCanonicalIdentity->execute([$identityHash, $canonicalIds[0]]);
      }
    }
    if (!db_has_index($pdo, 'students', 'uq_students_identity_hash')) {
      $pdo->exec("CREATE UNIQUE INDEX uq_students_identity_hash ON students (identity_hash)");
    }

    // Students are stored once and linked to one or more classes here.
    if (!db_has_table($pdo, 'student_class_assignments')) {
      $pdo->exec(
        "CREATE TABLE student_class_assignments (\n" .
        "  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\n" .
        "  student_id BIGINT UNSIGNED NOT NULL,\n" .
        "  class_id BIGINT UNSIGNED NOT NULL,\n" .
        "  is_active TINYINT(1) NOT NULL DEFAULT 1,\n" .
        "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n" .
        "  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n" .
        "  PRIMARY KEY (id),\n" .
        "  UNIQUE KEY uq_student_class_assignment (student_id, class_id),\n" .
        "  KEY idx_student_class_lookup (class_id, is_active, student_id),\n" .
        "  KEY idx_student_assignment_lookup (student_id, is_active, class_id)\n" .
        ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    }
    $pdo->exec(
      "INSERT INTO student_class_assignments (student_id, class_id, is_active)\n" .
      "SELECT COALESCE(NULLIF(s.master_student_id, 0), s.id), s.class_id, s.is_active\n" .
      "FROM students s\n" .
      "WHERE s.class_id IS NOT NULL AND s.class_id>0\n" .
      "ON DUPLICATE KEY UPDATE is_active=GREATEST(student_class_assignments.is_active, VALUES(is_active))"
    );

    // --- classes: add is_active + inactive_at for archiving/hiding old school years
    if (!db_has_column($pdo, 'classes', 'is_active')) {
      $pdo->exec("ALTER TABLE classes ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER name");
    }
    if (!db_has_column($pdo, 'classes', 'tts_enabled')) {
      $pdo->exec("ALTER TABLE classes ADD COLUMN tts_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER template_id");
    }
    if (!db_has_column($pdo, 'classes', 'student_intro_html_en')) {
      $pdo->exec("ALTER TABLE classes ADD COLUMN student_intro_html_en TEXT NULL AFTER student_intro_html");
    }
    if (!db_has_column($pdo, 'classes', 'syllable_coloring_enabled')) {
      $pdo->exec("ALTER TABLE classes ADD COLUMN syllable_coloring_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER tts_enabled");
    }
    if (!db_has_column($pdo, 'classes', 'inactive_at')) {
      $pdo->exec("ALTER TABLE classes ADD COLUMN inactive_at DATETIME NULL AFTER is_active");
    }
    if (!db_has_index($pdo, 'classes', 'idx_classes_active_year')) {
      $pdo->exec("CREATE INDEX idx_classes_active_year ON classes (is_active, school_year)");
    }

    // Browser-generated TTS audio is cached on the server and linked to classes.
    if (!db_has_table($pdo, 'tts_audio_files')) {
      $pdo->exec(
        "CREATE TABLE tts_audio_files (\n" .
        "  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\n" .
        "  cache_key CHAR(64) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  language VARCHAR(8) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  voice_id VARCHAR(190) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  text_content MEDIUMTEXT COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  storage_path VARCHAR(500) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  mime_type VARCHAR(100) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,\n" .
        "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n" .
        "  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n" .
        "  PRIMARY KEY (id),\n" .
        "  UNIQUE KEY uq_tts_audio_cache_key (cache_key),\n" .
        "  KEY idx_tts_audio_language (language, voice_id),\n" .
        "  KEY idx_tts_audio_created (created_at)\n" .
        ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    }
    if (!db_has_table($pdo, 'tts_audio_class_links')) {
      $pdo->exec(
        "CREATE TABLE tts_audio_class_links (\n" .
        "  class_id BIGINT UNSIGNED NOT NULL,\n" .
        "  audio_id BIGINT UNSIGNED NOT NULL,\n" .
        "  source_type VARCHAR(40) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'runtime',\n" .
        "  source_key VARCHAR(190) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',\n" .
        "  source_label VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',\n" .
        "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n" .
        "  PRIMARY KEY (class_id, audio_id),\n" .
        "  KEY idx_tts_audio_link_audio (audio_id),\n" .
        "  KEY idx_tts_audio_link_source (class_id, source_type, source_key)\n" .
        ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    }

    // --- school_periods: school years/terms must also exist without classes
    if (!db_has_table($pdo, 'school_periods')) {
      $pdo->exec(
        "CREATE TABLE school_periods (\n" .
        "  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\n" .
        "  school_year VARCHAR(20) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  period_label VARCHAR(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Standard',\n" .
        "  is_active TINYINT(1) NOT NULL DEFAULT 0,\n" .
        "  created_by_user_id BIGINT UNSIGNED DEFAULT NULL,\n" .
        "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n" .
        "  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n" .
        "  PRIMARY KEY (id),\n" .
        "  UNIQUE KEY uq_school_periods_scope (school_year, period_label),\n" .
        "  KEY idx_school_periods_active (is_active, school_year, period_label)\n" .
        ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    }
    if (db_has_table($pdo, 'school_periods')) {
      $pdo->exec(
        "INSERT IGNORE INTO school_periods (school_year, period_label, is_active)\n" .
        "SELECT TRIM(school_year),\n" .
        "       CASE WHEN COALESCE(TRIM(period_label), '')='' THEN 'Standard' ELSE period_label END,\n" .
        "       0\n" .
        "FROM classes\n" .
        "WHERE COALESCE(TRIM(school_year), '')<>''\n" .
        "GROUP BY TRIM(school_year), CASE WHEN COALESCE(TRIM(period_label), '')='' THEN 'Standard' ELSE period_label END"
      );

      $hasActivePeriod = (int)$pdo->query("SELECT COUNT(*) FROM school_periods WHERE is_active=1")->fetchColumn() > 0;
      if (!$hasActivePeriod) {
        $stActiveClassPeriod = $pdo->query(
          "SELECT school_year, period_label
           FROM classes
           WHERE is_active=1 AND COALESCE(TRIM(school_year), '')<>''
           GROUP BY school_year, period_label
           ORDER BY school_year DESC,
                    CASE period_label WHEN 'H2' THEN 2 ELSE 1 END DESC
           LIMIT 1"
        );
        $activeClassPeriod = $stActiveClassPeriod->fetch(PDO::FETCH_ASSOC);
        if (!$activeClassPeriod) {
          $defaultSchoolYear = trim((string)(app_config()['app']['default_school_year'] ?? ''));
          if ($defaultSchoolYear !== '') {
            $pdo->prepare(
              "INSERT IGNORE INTO school_periods (school_year, period_label, is_active)
               VALUES (?, 'Standard', 0)"
            )->execute([$defaultSchoolYear]);
            $activeClassPeriod = [
              'school_year' => $defaultSchoolYear,
              'period_label' => 'Standard',
            ];
          } else {
            $stLatestPeriod = $pdo->query(
              "SELECT school_year, period_label
               FROM school_periods
               ORDER BY school_year DESC,
                        CASE period_label WHEN 'H2' THEN 2 ELSE 1 END DESC,
                        id DESC
               LIMIT 1"
            );
            $activeClassPeriod = $stLatestPeriod->fetch(PDO::FETCH_ASSOC) ?: null;
          }
        }
        if ($activeClassPeriod) {
          $pdo->prepare(
            "UPDATE school_periods
             SET is_active = CASE WHEN school_year=? AND period_label=? THEN 1 ELSE 0 END"
          )->execute([
            trim((string)$activeClassPeriod['school_year']),
            normalize_class_period_label($activeClassPeriod['period_label'] ?? 'Standard'),
          ]);
        }
      }
    }

    // --- students: add qr_token + login_code for QR and manual login
    if (!db_has_column($pdo, 'students', 'qr_token')) {
      $pdo->exec("ALTER TABLE students ADD COLUMN qr_token VARCHAR(80) NULL AFTER external_ref");
    }
    if (!db_has_column($pdo, 'students', 'email_student')) {
      $pdo->exec("ALTER TABLE students ADD COLUMN email_student VARCHAR(255) NULL AFTER external_ref");
    }
    if (!db_has_column($pdo, 'students', 'email_parent1')) {
      $pdo->exec("ALTER TABLE students ADD COLUMN email_parent1 VARCHAR(255) NULL AFTER email_student");
    }
    if (!db_has_column($pdo, 'students', 'email_parent2')) {
      $pdo->exec("ALTER TABLE students ADD COLUMN email_parent2 VARCHAR(255) NULL AFTER email_parent1");
    }
    if (!db_has_column($pdo, 'students', 'login_code')) {
      $pdo->exec("ALTER TABLE students ADD COLUMN login_code VARCHAR(20) NULL AFTER qr_token");
    }
    if (!db_has_index($pdo, 'students', 'uq_students_qr_token')) {
      $pdo->exec("CREATE UNIQUE INDEX uq_students_qr_token ON students (qr_token)");
    }
    if (!db_has_index($pdo, 'students', 'idx_students_login_code')) {
      $pdo->exec("CREATE INDEX idx_students_login_code ON students (login_code)");
    }

    // --- report_instances: completed reports for archived classes/terms
    // Add the final state first, then bring older archived data up to date.
    if (ensure_report_final_status($pdo)) {
      finalize_reports_for_archived_classes($pdo);
    }

    if (!db_has_table($pdo, 'report_deletion_requests')) {
      $pdo->exec(
        "CREATE TABLE report_deletion_requests (
          id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
          report_instance_id BIGINT UNSIGNED DEFAULT NULL,
          report_id_snapshot BIGINT UNSIGNED NOT NULL,
          student_id BIGINT UNSIGNED DEFAULT NULL,
          student_name VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL,
          school_year VARCHAR(20) COLLATE utf8mb4_unicode_ci NOT NULL,
          period_label VARCHAR(50) COLLATE utf8mb4_unicode_ci NOT NULL,
          template_name VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
          requested_by_user_id BIGINT UNSIGNED NOT NULL,
          reason TEXT COLLATE utf8mb4_unicode_ci NOT NULL,
          status ENUM('pending','approved','rejected','missing') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
          reviewed_by_user_id BIGINT UNSIGNED DEFAULT NULL,
          reviewed_at DATETIME DEFAULT NULL,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (id),
          KEY idx_report_delete_request_status (status, created_at),
          KEY idx_report_delete_request_report (report_instance_id, status),
          KEY idx_report_delete_request_requester (requested_by_user_id, created_at)
        ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    }
    if (!db_has_table($pdo, 'report_access_requests')) {
      $pdo->exec(
        "CREATE TABLE report_access_requests (
          id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
          requester_user_id BIGINT UNSIGNED NOT NULL,
          class_id BIGINT UNSIGNED NOT NULL,
          student_id BIGINT UNSIGNED DEFAULT NULL,
          scope_type ENUM('student','class') COLLATE utf8mb4_unicode_ci NOT NULL,
          reason TEXT COLLATE utf8mb4_unicode_ci NOT NULL,
          status ENUM('pending','approved','rejected','revoked') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
          reviewed_by_user_id BIGINT UNSIGNED DEFAULT NULL,
          reviewed_at DATETIME DEFAULT NULL,
          expires_at DATETIME DEFAULT NULL,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (id),
          KEY idx_report_access_request_status (status, created_at),
          KEY idx_report_access_request_requester (requester_user_id, status),
          KEY idx_report_access_request_class (class_id, status),
          KEY idx_report_access_request_student (student_id, status)
        ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    }
    if (db_has_table($pdo, 'report_access_requests') && !db_has_column($pdo, 'report_access_requests', 'expires_at')) {
      $pdo->exec("ALTER TABLE report_access_requests ADD COLUMN expires_at DATETIME DEFAULT NULL AFTER reviewed_at");
    }
    if (db_has_table($pdo, 'report_access_requests') && db_has_column($pdo, 'report_access_requests', 'status')) {
      $stAccessStatusType = $pdo->prepare(
        "SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='report_access_requests' AND COLUMN_NAME='status' LIMIT 1"
      );
      $stAccessStatusType->execute();
      $accessStatusType = strtolower((string)($stAccessStatusType->fetchColumn() ?: ''));
      if ($accessStatusType !== '' && strpos($accessStatusType, "'revoked'") === false) {
        $pdo->exec(
          "ALTER TABLE report_access_requests
           MODIFY COLUMN status ENUM('pending','approved','rejected','revoked')
           COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending'"
        );
      }
    }
    if (!db_has_table($pdo, 'report_access_approval_tokens')) {
      $pdo->exec(
        "CREATE TABLE report_access_approval_tokens (
          id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
          request_id BIGINT UNSIGNED NOT NULL,
          reviewer_user_id BIGINT UNSIGNED NOT NULL,
          token_hash CHAR(64) COLLATE utf8mb4_unicode_ci NOT NULL,
          expires_at DATETIME NOT NULL,
          used_at DATETIME DEFAULT NULL,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (id),
          UNIQUE KEY uq_report_access_approval_token (token_hash),
          KEY idx_report_access_approval_request (request_id, used_at),
          KEY idx_report_access_approval_reviewer (reviewer_user_id, expires_at)
        ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    }

    // --- report_instances: normalize invalid rows and remove duplicates by canonical student + semester
    cleanup_report_instances_missing_period($pdo);
    cleanup_duplicate_student_report_instances($pdo);

    // The many-to-many assignment table is authoritative from this point on.
    // Clear the former one-class pointer so removed assignments cannot be
    // recreated by the legacy migration on a later request.
    $pdo->exec("UPDATE students SET class_id=NULL WHERE class_id IS NOT NULL");

    // --- report_instances: prevent duplicate reports for the same student+semester
    if (!db_has_index($pdo, 'report_instances', 'uq_report_student_period')) {
      try {
        $pdo->exec("CREATE UNIQUE INDEX uq_report_student_period ON report_instances (student_id, school_year, period_label)");
      } catch (Throwable $e) {
        // ignore when existing data still contains duplicates; runtime logic prevents creating new ones
      }
    }

    // --- field_values: ensure SOURCE-AWARE unique key so child + teacher values coexist safely
    if (!db_has_index($pdo, 'field_values', 'uq_field_values_instance_field_source')) {
      // drop legacy unique index if present (would block separate child/teacher rows)
      if (db_has_index($pdo, 'field_values', 'uq_field_values_instance_field')) {
        try {
          $pdo->exec("ALTER TABLE field_values DROP INDEX uq_field_values_instance_field");
        } catch (Throwable $e) {
          // ignore (shared hosting without ALTER privilege)
        }
      }

      try {
        $pdo->exec(
          "CREATE UNIQUE INDEX uq_field_values_instance_field_source " .
          "ON field_values (report_instance_id, template_field_id, source)"
        );
      } catch (Throwable $e) {
        // ignore silently; without this index, child+teacher cannot coexist but app keeps working
      }
    }
    if (!db_has_index($pdo, 'field_values', 'idx_field_values_instance')) {
      $pdo->exec("CREATE INDEX idx_field_values_instance ON field_values (report_instance_id)");
    }
    if (!db_has_index($pdo, 'field_values', 'idx_field_values_field')) {
      $pdo->exec("CREATE INDEX idx_field_values_field ON field_values (template_field_id)");
    }

    // --- student_fields: configurable metadata for students (labels, defaults, bilingual)
    if (!db_has_table($pdo, 'student_fields')) {
      $pdo->exec(
        "CREATE TABLE student_fields (\n" .
        "  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\n" .
        "  field_key VARCHAR(100) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  label VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  label_en VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT '',\n" .
        "  default_value TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL,\n" .
        "  sort_order INT NOT NULL DEFAULT 0,\n" .
        "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n" .
        "  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n" .
        "  PRIMARY KEY (id),\n" .
        "  UNIQUE KEY uq_student_fields_key (field_key),\n" .
        "  KEY idx_student_fields_sort (sort_order, id)\n" .
        ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    }

    // --- student_field_values: per-student values for custom fields
    if (!db_has_table($pdo, 'student_field_values')) {
      $pdo->exec(
        "CREATE TABLE student_field_values (\n" .
        "  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\n" .
        "  student_id BIGINT UNSIGNED NOT NULL,\n" .
        "  field_id BIGINT UNSIGNED NOT NULL,\n" .
        "  value_text TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL,\n" .
        "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n" .
        "  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n" .
        "  PRIMARY KEY (id),\n" .
        "  UNIQUE KEY uq_student_field_values (student_id, field_id),\n" .
        "  KEY idx_student_field_values_student (student_id),\n" .
        "  KEY idx_student_field_values_field (field_id)\n" .
        ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    }

    if (!db_has_table($pdo, 'student_period_absences')) {
      $pdo->exec(
        "CREATE TABLE student_period_absences (\n" .
        "  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\n" .
        "  student_id BIGINT UNSIGNED NOT NULL,\n" .
        "  class_id BIGINT UNSIGNED NOT NULL,\n" .
        "  school_year VARCHAR(20) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  period_label VARCHAR(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Standard',\n" .
        "  absence_days_total INT UNSIGNED NOT NULL DEFAULT 0,\n" .
        "  absence_days_unexcused INT UNSIGNED NOT NULL DEFAULT 0,\n" .
        "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n" .
        "  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n" .
        "  PRIMARY KEY (id),\n" .
        "  UNIQUE KEY uq_student_period_absence (student_id, school_year, period_label),\n" .
        "  KEY idx_student_period_absence_class (class_id, school_year, period_label),\n" .
        "  KEY idx_student_period_absence_student (student_id)\n" .
        ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    }

    // --- text_snippets: helpers for reusable Bausteine
    if (!db_has_table($pdo, 'text_snippets')) {
      $pdo->exec(
        "CREATE TABLE text_snippets (\n" .
        "  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\n" .
        "  title VARCHAR(190) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  category VARCHAR(190) COLLATE utf8mb4_unicode_ci DEFAULT '',\n" .
        "  content TEXT COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  created_by BIGINT UNSIGNED DEFAULT NULL,\n" .
        "  is_generated TINYINT(1) NOT NULL DEFAULT '0',\n" .
        "  is_deleted TINYINT(1) NOT NULL DEFAULT '0',\n" .
        "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n" .
        "  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n" .
        "  PRIMARY KEY (id),\n" .
        "  KEY idx_text_snippets_category (category),\n" .
        "  KEY idx_text_snippets_created (created_at)\n" .
        ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    }

    
    if (!db_has_table($pdo, 'latex_layout_templates')) {
      $pdo->exec(
        "CREATE TABLE latex_layout_templates (
" .
        "  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
" .
        "  key_name VARCHAR(120) COLLATE utf8mb4_unicode_ci NOT NULL,
" .
        "  display_name VARCHAR(190) COLLATE utf8mb4_unicode_ci NOT NULL,
" .
        "  file_path VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL,
" .
        "  is_default TINYINT(1) NOT NULL DEFAULT 0,
" .
        "  is_active TINYINT(1) NOT NULL DEFAULT 1,
" .
        "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
" .
        "  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
" .
        "  PRIMARY KEY (id),
" .
        "  UNIQUE KEY uq_latex_layout_templates_key (key_name),
" .
        "  KEY idx_latex_layout_templates_default_active (is_default, is_active)
" .
        ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    }

    if (!db_has_table($pdo, 'latex_template_packages')) {
      $pdo->exec(
        "CREATE TABLE latex_template_packages (
" .
        "  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
" .
        "  name VARCHAR(190) COLLATE utf8mb4_unicode_ci NOT NULL,
" .
        "  description TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL,
" .
        "  status ENUM('active','inactive') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active',
" .
        "  is_default TINYINT(1) NOT NULL DEFAULT 0,
" .
        "  main_file VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'main.tex',
" .
        "  storage_path VARCHAR(1024) COLLATE utf8mb4_unicode_ci NOT NULL,
" .
        "  manifest_json LONGTEXT COLLATE utf8mb4_unicode_ci NOT NULL,
" .
        "  package_hash CHAR(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
" .
        "  version_label VARCHAR(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
" .
        "  created_by_user_id BIGINT UNSIGNED DEFAULT NULL,
" .
        "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
" .
        "  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
" .
        "  deleted_at DATETIME DEFAULT NULL,
" .
        "  PRIMARY KEY (id),
" .
        "  KEY idx_latex_template_packages_status (status, is_default),
" .
        "  KEY idx_latex_template_packages_deleted (deleted_at)
" .
        ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    }

    if (!db_has_table($pdo, 'generated_template_packages')) {
      $pdo->exec(
        "CREATE TABLE generated_template_packages (
" .
        "  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
" .
        "  token VARCHAR(96) COLLATE utf8mb4_unicode_ci NOT NULL,
" .
        "  created_by_user_id BIGINT UNSIGNED NOT NULL,
" .
        "  created_by_role ENUM('admin','teacher') COLLATE utf8mb4_unicode_ci NOT NULL,
" .
        "  status ENUM('draft','submitted','imported','expired') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'draft',
" .
        "  title VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL,
" .
        "  pdf_path VARCHAR(1024) COLLATE utf8mb4_unicode_ci NOT NULL,
" .
        "  pdf_filename VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL,
" .
        "  pdf_sha256 CHAR(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
" .
        "  rcff_json LONGTEXT COLLATE utf8mb4_unicode_ci NOT NULL,
" .
        "  rcff_filename VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'report.rcff',
" .
        "  metadata_json LONGTEXT COLLATE utf8mb4_unicode_ci NOT NULL,
" .
        "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
" .
        "  expires_at DATETIME NOT NULL,
" .
        "  submitted_to_admin_at DATETIME DEFAULT NULL,
" .
        "  imported_template_id BIGINT UNSIGNED DEFAULT NULL,
" .
        "  imported_at DATETIME DEFAULT NULL,
" .
        "  PRIMARY KEY (id),
" .
        "  UNIQUE KEY uq_generated_template_packages_token (token),
" .
        "  KEY idx_generated_template_packages_creator (created_by_user_id, status, created_at),
" .
        "  KEY idx_generated_template_packages_status_expires (status, expires_at),
" .
        "  KEY idx_generated_template_packages_imported (imported_template_id)
" .
        ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    }
    if (db_has_table($pdo, 'generated_template_packages') && !db_has_column($pdo, 'generated_template_packages', 'imported_at')) {
      $pdo->exec("ALTER TABLE generated_template_packages ADD COLUMN imported_at DATETIME DEFAULT NULL AFTER imported_template_id");
    }
// --- parent_portal_links: admin-approved, time-boxed Eltern-Zugänge
    if (!db_has_table($pdo, 'parent_portal_links')) {
      $pdo->exec(
        "CREATE TABLE parent_portal_links (\n" .
        "  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\n" .
        "  student_id BIGINT UNSIGNED NOT NULL,\n" .
        "  report_instance_id BIGINT UNSIGNED NOT NULL,\n" .
        "  token VARCHAR(120) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  status ENUM('requested','approved','revoked','expired') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'requested',\n" .
        "  requested_by_user_id BIGINT UNSIGNED NOT NULL,\n" .
        "  approved_by_user_id BIGINT UNSIGNED DEFAULT NULL,\n" .
        "  approved_at DATETIME DEFAULT NULL,\n" .
        "  published_at DATETIME DEFAULT NULL,\n" .
        "  expires_at DATETIME DEFAULT NULL,\n" .
        "  preferred_lang VARCHAR(8) COLLATE utf8mb4_unicode_ci DEFAULT 'de',\n" .
        "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n" .
        "  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n" .
        "  PRIMARY KEY (id),\n" .
        "  UNIQUE KEY uq_parent_portal_token (token),\n" .
        "  KEY idx_parent_portal_student (student_id),\n" .
        "  KEY idx_parent_portal_report (report_instance_id),\n" .
        "  KEY idx_parent_portal_status (status, expires_at)\n" .
        ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    }

    // --- parent_feedback: moderierte Rückmeldungen
    if (!db_has_table($pdo, 'parent_feedback')) {
      $pdo->exec(
        "CREATE TABLE parent_feedback (\n" .
        "  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\n" .
        "  link_id BIGINT UNSIGNED NOT NULL,\n" .
        "  feedback_type ENUM('question','ack') COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  message TEXT COLLATE utf8mb4_unicode_ci,\n" .
        "  language VARCHAR(8) COLLATE utf8mb4_unicode_ci DEFAULT 'de',\n" .
        "  auto_translated TINYINT(1) NOT NULL DEFAULT 0,\n" .
        "  is_reviewed TINYINT(1) NOT NULL DEFAULT 0,\n" .
        "  reviewed_by_user_id BIGINT UNSIGNED DEFAULT NULL,\n" .
        "  reviewed_at DATETIME DEFAULT NULL,\n" .
        "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n" .
        "  PRIMARY KEY (id),\n" .
        "  KEY idx_parent_feedback_link (link_id),\n" .
        "  KEY idx_parent_feedback_state (feedback_type, is_reviewed)\n" .
        ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    }

    // --- parent_meeting_feedback: Feedback zum Lernentwicklungsgespräch
    if (!db_has_table($pdo, 'parent_meeting_feedback')) {
      $pdo->exec(
        "CREATE TABLE parent_meeting_feedback (\n" .
        "  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\n" .
        "  student_id BIGINT UNSIGNED NOT NULL,\n" .
        "  class_id BIGINT UNSIGNED NOT NULL,\n" .
        "  school_year VARCHAR(20) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  grade_level INT DEFAULT NULL,\n" .
        "  link_id BIGINT UNSIGNED NOT NULL,\n" .
        "  q1 TINYINT UNSIGNED NOT NULL,\n" .
        "  q2 TINYINT UNSIGNED NOT NULL,\n" .
        "  q3 TINYINT UNSIGNED NOT NULL,\n" .
        "  is_anonymous TINYINT(1) NOT NULL DEFAULT 0,\n" .
        "  message TEXT COLLATE utf8mb4_unicode_ci,\n" .
        "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n" .
        "  PRIMARY KEY (id),\n" .
        "  UNIQUE KEY uq_parent_meeting_feedback_student (student_id),\n" .
        "  KEY idx_parent_meeting_feedback_class (class_id),\n" .
        "  KEY idx_parent_meeting_feedback_grade (grade_level),\n" .
        "  KEY idx_parent_meeting_feedback_year (school_year)\n" .
        ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    } elseif (!db_has_column($pdo, 'parent_meeting_feedback', 'is_anonymous')) {
      $pdo->exec("ALTER TABLE parent_meeting_feedback ADD COLUMN is_anonymous TINYINT(1) NOT NULL DEFAULT 0");
    }

    // --- teacher_signatures: encrypted vector signatures for parent export
    if (!db_has_table($pdo, 'teacher_signatures')) {
      $pdo->exec(
        "CREATE TABLE teacher_signatures (\n" .
        "  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\n" .
        "  user_id BIGINT UNSIGNED NOT NULL,\n" .
        "  purpose VARCHAR(60) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  enc_key VARBINARY(255) NOT NULL,\n" .
        "  enc_key_iv VARBINARY(32) NOT NULL,\n" .
        "  enc_key_tag VARBINARY(32) NOT NULL,\n" .
        "  iv VARBINARY(32) NOT NULL,\n" .
        "  tag VARBINARY(32) NOT NULL,\n" .
        "  ciphertext LONGBLOB NOT NULL,\n" .
        "  is_active TINYINT(1) NOT NULL DEFAULT 1,\n" .
        "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n" .
        "  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n" .
        "  PRIMARY KEY (id),\n" .
        "  UNIQUE KEY uq_teacher_signatures_user_purpose (user_id, purpose),\n" .
        "  KEY idx_teacher_signatures_active (user_id, purpose, is_active),\n" .
        "  CONSTRAINT fk_teacher_signatures_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE\n" .
        ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    }

    // --- class_child_group_unlocks: per-class category unlocks for student wizard
    if (!db_has_table($pdo, 'class_child_group_unlocks')) {
      $pdo->exec(
        "CREATE TABLE class_child_group_unlocks (\n" .
        "  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\n" .
        "  class_id BIGINT UNSIGNED NOT NULL,\n" .
        "  school_year VARCHAR(20) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  period_label VARCHAR(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Standard',\n" .
        "  group_key VARCHAR(190) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  is_unlocked TINYINT(1) NOT NULL DEFAULT '1',\n" .
        "  created_by_user_id BIGINT UNSIGNED DEFAULT NULL,\n" .
        "  updated_by_user_id BIGINT UNSIGNED DEFAULT NULL,\n" .
        "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n" .
        "  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n" .
        "  PRIMARY KEY (id),\n" .
        "  UNIQUE KEY uq_class_child_group_unlock (class_id, school_year, period_label, group_key),\n" .
        "  KEY idx_class_child_group_unlock_class (class_id)\n" .
        ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    }

    // --- submission_deadlines: per-school-year deadlines for submissions
    if (!db_has_table($pdo, 'submission_deadlines')) {
      $pdo->exec(
        "CREATE TABLE submission_deadlines (\n" .
        "  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\n" .
        "  school_year VARCHAR(20) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  period_label VARCHAR(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Standard',\n" .
        "  deadline_key VARCHAR(40) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  due_at DATETIME DEFAULT NULL,\n" .
        "  created_by_user_id BIGINT UNSIGNED DEFAULT NULL,\n" .
        "  updated_by_user_id BIGINT UNSIGNED DEFAULT NULL,\n" .
        "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n" .
        "  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n" .
        "  PRIMARY KEY (id),\n" .
        "  UNIQUE KEY uq_submission_deadlines_year_period_key (school_year, period_label, deadline_key),\n" .
        "  KEY idx_submission_deadlines_year (school_year, period_label),\n" .
        "  KEY idx_submission_deadlines_due (due_at)\n" .
        ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    } else {
      if (!db_has_column($pdo, 'submission_deadlines', 'period_label')) {
        $pdo->exec("ALTER TABLE submission_deadlines ADD COLUMN period_label VARCHAR(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Standard' AFTER school_year");
      }
      if (db_has_index($pdo, 'submission_deadlines', 'uq_submission_deadlines_year_key')) {
        $pdo->exec("ALTER TABLE submission_deadlines DROP INDEX uq_submission_deadlines_year_key");
      }
      if (!db_has_index($pdo, 'submission_deadlines', 'uq_submission_deadlines_year_period_key')) {
        $pdo->exec("ALTER TABLE submission_deadlines ADD UNIQUE KEY uq_submission_deadlines_year_period_key (school_year, period_label, deadline_key)");
      }
      if (!db_has_index($pdo, 'submission_deadlines', 'idx_submission_deadlines_year')) {
        $pdo->exec("ALTER TABLE submission_deadlines ADD KEY idx_submission_deadlines_year (school_year, period_label)");
      }
    }


    // --- teacher_notification_preferences: opt-in mail notifications
    if (!db_has_table($pdo, 'teacher_notification_preferences')) {
      $pdo->exec(
        "CREATE TABLE teacher_notification_preferences (
" .
        "  user_id BIGINT UNSIGNED NOT NULL,
" .
        "  wants_email TINYINT(1) NOT NULL DEFAULT 0,
" .
        "  notification_lang VARCHAR(5) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'de',
" .
        "  confirmation_pending TINYINT(1) NOT NULL DEFAULT 0,
" .
        "  last_summary_hash VARCHAR(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
" .
        "  last_email_sent_at DATETIME DEFAULT NULL,
" .
        "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
" .
        "  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
" .
        "  PRIMARY KEY (user_id)
" .
        ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    } elseif (!db_has_column($pdo, 'teacher_notification_preferences', 'notification_lang')) {
      $pdo->exec("ALTER TABLE teacher_notification_preferences ADD COLUMN notification_lang VARCHAR(5) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'de' AFTER wants_email");
    }
    if (db_has_table($pdo, 'teacher_notification_preferences') && !db_has_column($pdo, 'teacher_notification_preferences', 'last_summary_hash')) {
      $pdo->exec("ALTER TABLE teacher_notification_preferences ADD COLUMN last_summary_hash VARCHAR(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER confirmation_pending");
    }




    // --- template_fields.field_type: ensure AG type is supported in DB enum
    if (db_has_table($pdo, 'template_fields') && db_has_column($pdo, 'template_fields', 'field_type')) {
      try {
        $ctStmt = $pdo->prepare("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='template_fields' AND COLUMN_NAME='field_type' LIMIT 1");
        $ctStmt->execute();
        $columnType = strtolower((string)($ctStmt->fetchColumn() ?: ''));
        if ($columnType !== '' && strpos($columnType, "'ag'") === false) {
          $pdo->exec("ALTER TABLE template_fields MODIFY COLUMN field_type ENUM('text','multiline','date','number','grade','checkbox','radio','select','signature','ag') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'radio'");
        }
      } catch (Throwable $e) {
        // ignore enum alter failures on restricted DB setups
      }
    }


    // --- Competency catalog (DB-backed for LaTeX template builder)
    if (!db_has_table($pdo, 'competency_categories')) {
      $pdo->exec("CREATE TABLE competency_categories (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, name_de VARCHAR(255) NOT NULL, name_en VARCHAR(255) DEFAULT '', sort_order INT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY (id), KEY idx_comp_cat_sort (sort_order,id)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
    if (!db_has_table($pdo, 'competency_subcategories')) {
      $pdo->exec("CREATE TABLE competency_subcategories (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, category_id BIGINT UNSIGNED NOT NULL, name_de VARCHAR(255) NOT NULL, name_en VARCHAR(255) DEFAULT '', sort_order INT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY (id), KEY idx_comp_sub_cat (category_id,sort_order,id)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
    if (!db_has_table($pdo, 'competencies')) {
      $pdo->exec("CREATE TABLE competencies (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, category_id BIGINT UNSIGNED DEFAULT NULL, subcategory_id BIGINT UNSIGNED DEFAULT NULL, code VARCHAR(80) DEFAULT NULL, text_de TEXT NOT NULL, text_en TEXT, display_type VARCHAR(32) NOT NULL DEFAULT 'rated', is_required TINYINT(1) NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1, sort_order INT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY (id), UNIQUE KEY uq_competencies_code (code), KEY idx_comp_cat_sort (category_id,sort_order,id), KEY idx_comp_sub_sort (subcategory_id,sort_order,id), KEY idx_comp_active (is_active)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }

    if (db_has_table($pdo, 'competencies')) {
      if (!db_has_column($pdo, 'competencies', 'category_id')) {
        $pdo->exec("ALTER TABLE competencies ADD COLUMN category_id BIGINT UNSIGNED DEFAULT NULL AFTER id");
      }
      try {
        $pdo->exec("ALTER TABLE competencies MODIFY COLUMN subcategory_id BIGINT UNSIGNED DEFAULT NULL");
      } catch (Throwable $e) {
        // ignore
      }
      if (!db_has_column($pdo, 'competencies', 'display_type')) {
        $pdo->exec("ALTER TABLE competencies ADD COLUMN display_type VARCHAR(32) NOT NULL DEFAULT 'rated' AFTER text_en");
      }
      if (!db_has_unique_index($pdo, 'competencies', 'uq_competencies_code')) {
        deduplicate_competency_codes($pdo);
        if (db_has_index($pdo, 'competencies', 'uq_competencies_code')) {
          $pdo->exec("ALTER TABLE competencies DROP INDEX uq_competencies_code");
        }
        $pdo->exec("ALTER TABLE competencies ADD UNIQUE KEY uq_competencies_code (code)");
      }
    }

        if (!db_has_table($pdo, 'competency_grade_levels')) {
      $pdo->exec("CREATE TABLE competency_grade_levels (competency_id BIGINT UNSIGNED NOT NULL, grade_level INT NOT NULL, PRIMARY KEY (competency_id, grade_level), KEY idx_comp_grade (grade_level, competency_id)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
    if (!db_has_table($pdo, 'competency_requests')) {
      $pdo->exec("CREATE TABLE competency_requests (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, teacher_user_id BIGINT UNSIGNED NOT NULL, category_id BIGINT UNSIGNED DEFAULT NULL, subcategory_id BIGINT UNSIGNED DEFAULT NULL, proposal_text_de TEXT NOT NULL, proposal_text_en TEXT, status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending', admin_note TEXT, approved_competency_id BIGINT UNSIGNED DEFAULT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, reviewed_by_user_id BIGINT UNSIGNED DEFAULT NULL, reviewed_at DATETIME DEFAULT NULL, PRIMARY KEY (id), KEY idx_comp_req_status (status, created_at)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
    if (!db_has_table($pdo, 'template_competency_child_texts')) {
      $pdo->exec(
        "CREATE TABLE template_competency_child_texts (\n" .
        "  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\n" .
        "  template_id BIGINT UNSIGNED NOT NULL,\n" .
        "  competency_key VARCHAR(190) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  teacher_text_hash CHAR(64) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  teacher_text_de TEXT COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
        "  teacher_text_en TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL,\n" .
        "  child_text_de TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL,\n" .
        "  child_text_en TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL,\n" .
        "  updated_by_user_id BIGINT UNSIGNED DEFAULT NULL,\n" .
        "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n" .
        "  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n" .
        "  PRIMARY KEY (id),\n" .
        "  UNIQUE KEY uq_template_competency_child_text (template_id, competency_key),\n" .
        "  KEY idx_template_competency_teacher_hash (teacher_text_hash),\n" .
        "  KEY idx_template_competency_updated_by (updated_by_user_id)\n" .
        ") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
      );
    }

    // --- AG catalog + assignments
    ensure_ag_tables($pdo);
  } catch (Throwable $e) {
    // Never hard-fail the app on shared hosting where ALTER privileges may be missing.
  }
}

function db_has_column(PDO $pdo, string $table, string $column): bool {
  $stmt = $pdo->prepare("SELECT COUNT(*) AS c FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");
  $stmt->execute([$table, $column]);
  return (int)($stmt->fetch()['c'] ?? 0) > 0;
}

function db_column_character_length(PDO $pdo, string $table, string $column): int {
  $stmt = $pdo->prepare("SELECT CHARACTER_MAXIMUM_LENGTH AS max_len FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1");
  $stmt->execute([$table, $column]);
  return (int)($stmt->fetch()['max_len'] ?? 0);
}

function db_has_index(PDO $pdo, string $table, string $index): bool {
  $stmt = $pdo->prepare("SELECT COUNT(*) AS c FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?");
  $stmt->execute([$table, $index]);
  return (int)($stmt->fetch()['c'] ?? 0) > 0;
}

function db_has_unique_index(PDO $pdo, string $table, string $index): bool {
  $stmt = $pdo->prepare("SELECT COUNT(*) AS c FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? AND NON_UNIQUE=0");
  $stmt->execute([$table, $index]);
  return (int)($stmt->fetch()['c'] ?? 0) > 0;
}

function db_has_table(PDO $pdo, string $table): bool {
  $stmt = $pdo->prepare("SELECT COUNT(*) AS c FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?");
  $stmt->execute([$table]);
  return (int)($stmt->fetch()['c'] ?? 0) > 0;
}

// --------------------
// Auth helpers
// --------------------
function current_user(): ?array {
  return $_SESSION['user'] ?? null;
}

function auth_json_error(string $error, string $message, int $status = 401, bool $requiresLogin = true): never {
  if (!headers_sent()) {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
  }
  echo json_encode([
    'ok' => false,
    'authenticated' => current_user() !== null || current_student() !== null,
    'error' => $error,
    'retryable' => false,
    'requires_login' => $requiresLogin,
    'csrf_token' => csrf_token(),
    'message' => $message,
  ] + session_guard_idle_state(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

function require_login(): void {
  if (!current_user()) {
    if (is_ajax_request()) {
      auth_json_error('session_expired', t('session.expired.message', 'Die Sitzung ist abgelaufen. Bitte melde dich erneut an.'), 401, true);
    }
    $req = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $path = (string)(parse_url($req, PHP_URL_PATH) ?? '/');
    $query = (string)(parse_url($req, PHP_URL_QUERY) ?? '');
    $next = $path . ($query !== '' ? ('?' . $query) : '');
    redirect('login.php?next=' . rawurlencode($next));
  }
}

function get_role(): string {
  $u = current_user();
  $role = (string)($u['role'] ?? '');
  if ($role === '') {
    $role = (string)($u['actual_role'] ?? '');
  }
  if ($role === 'admin' || $role === 'teacher') {
    return $role;
  }
  return '';
}

function require_admin(): void {
  if (!current_user()) {
    if (is_ajax_request()) {
      auth_json_error('session_expired', t('session.expired.message', 'Die Sitzung ist abgelaufen. Bitte melde dich erneut an.'), 401, true);
    }
    $req = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $path = (string)(parse_url($req, PHP_URL_PATH) ?? '/');
    $query = (string)(parse_url($req, PHP_URL_QUERY) ?? '');
    $next = $path . ($query !== '' ? ('?' . $query) : '');
    redirect('login.php?next=' . rawurlencode($next));
  }
  if (get_role() !== 'admin') {
    if (is_ajax_request()) {
      auth_json_error('forbidden', t('session.forbidden.message', 'Keine Berechtigung.'), 403, false);
    }
    $req = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $path = (string)(parse_url($req, PHP_URL_PATH) ?? '/');
    $query = (string)(parse_url($req, PHP_URL_QUERY) ?? '');
    $next = $path . ($query !== '' ? ('?' . $query) : '');
    redirect('login.php?next=' . rawurlencode($next) . '&need_admin=1');
  }
}

function require_teacher(): void {
  require_login();
  $role = get_role();
  if ($role !== 'teacher' && $role !== 'admin') {
    if (is_ajax_request()) {
      auth_json_error('forbidden', t('session.forbidden.message', 'Keine Berechtigung.'), 403, false);
    }
    http_response_code(403);
    echo "403 Forbidden";
    exit;
  }
}

function is_actual_admin(): bool {
  $u = current_user();
  $actualRole = (string)($u['actual_role'] ?? $u['role'] ?? '');
  return $actualRole === 'admin';
}

function user_can_access_class(PDO $pdo, int $userId, int $classId): bool {
  // Admins can access everything.
  $u = current_user();
  if (($u['role'] ?? '') === 'admin') return true;

  // 1) Explicit class assignments (Klassenzuordnung)
  $q = $pdo->prepare("SELECT 1 FROM user_class_assignments WHERE user_id=? AND class_id=? LIMIT 1");
  $q->execute([$userId, $classId]);
  if ((bool)$q->fetch()) return true;

  // 2) Delegations: a teacher may access a class if at least one group was delegated to them.
  //    (IMPORTANT: This must NOT create user_class_assignments, otherwise the delegate appears as class teacher.)
  try {
    $q2 = $pdo->prepare("SELECT 1 FROM class_group_delegations WHERE class_id=? AND user_id=? AND status='open' LIMIT 1");
    $q2->execute([$classId, $userId]);
    if ((bool)$q2->fetch()) return true;
  } catch (Throwable $e) {
    // If table doesn't exist yet (during migration), ignore and fall back to assignments only.
  }

  return false;
}

/**
 * A completed delegation no longer grants normal class access, but its
 * recipient may still inspect exactly that completed scope in read-only mode.
 */
function user_can_view_completed_delegation(PDO $pdo, int $userId, int $classId, string $groupKey): bool {
  $groupKey = trim($groupKey);
  if ($userId <= 0 || $classId <= 0 || $groupKey === '') return false;

  try {
    $st = $pdo->prepare(
      "SELECT 1
       FROM class_group_delegations d
       JOIN classes c ON c.id=d.class_id
       WHERE d.class_id=? AND d.user_id=? AND d.group_key=? AND d.status='done'
         AND d.school_year=c.school_year AND d.period_label=c.period_label
       LIMIT 1"
    );
    $st->execute([$classId, $userId, $groupKey]);
    return (bool)$st->fetchColumn();
  } catch (Throwable $e) {
    return false;
  }
}

/**
 * Class management is intentionally narrower than class access. Delegations
 * grant access to delegated report work and its self-assessment workflow, but
 * never turn a delegate into a class teacher who may edit class/student data.
 */
function user_can_manage_class(PDO $pdo, int $userId, int $classId): bool {
  if ($userId <= 0 || $classId <= 0) return false;
  $u = current_user();
  if (($u['role'] ?? '') === 'admin') return true;

  $st = $pdo->prepare("SELECT 1 FROM user_class_assignments WHERE user_id=? AND class_id=? LIMIT 1");
  $st->execute([$userId, $classId]);
  return (bool)$st->fetchColumn();
}

function user_can_view_student_report(PDO $pdo, int $userId, int $canonicalStudentId, string $schoolYear, string $periodLabel): bool {
  if ($userId <= 0 || $canonicalStudentId <= 0) return false;
  $u = current_user();
  if (($u['role'] ?? '') === 'admin') return true;
  $stStudentGrant = $pdo->prepare(
    "SELECT 1
     FROM report_access_requests
     WHERE requester_user_id=?
       AND scope_type='student'
       AND student_id=?
       AND status='approved'
       AND (expires_at IS NULL OR expires_at>=NOW())
     LIMIT 1"
  );
  $stStudentGrant->execute([$userId, $canonicalStudentId]);
  if ($stStudentGrant->fetchColumn()) return true;

  $periodLabel = normalize_class_period_label($periodLabel);
  $st = $pdo->prepare(
    "SELECT 1
     FROM classes c
     INNER JOIN student_class_assignments sca
       ON sca.class_id=c.id AND sca.student_id=?
     WHERE c.school_year=? AND c.period_label=?
       AND (
         EXISTS (
           SELECT 1 FROM user_class_assignments uca
           WHERE uca.class_id=c.id AND uca.user_id=?
         )
         OR EXISTS (
           SELECT 1 FROM report_access_requests rar
           WHERE rar.class_id=c.id
             AND rar.requester_user_id=?
             AND rar.scope_type='class'
             AND rar.status='approved'
             AND (rar.expires_at IS NULL OR rar.expires_at>=NOW())
         )
       )
     LIMIT 1"
  );
  $st->execute([$canonicalStudentId, $schoolYear, $periodLabel, $userId, $userId]);
  return (bool)$st->fetchColumn();
}

function user_can_review_report_access_request(PDO $pdo, int $userId, int $classId): bool {
  if ($userId <= 0 || $classId <= 0) return false;
  $u = current_user();
  if (($u['role'] ?? '') === 'admin') return true;
  $st = $pdo->prepare("SELECT 1 FROM user_class_assignments WHERE user_id=? AND class_id=? LIMIT 1");
  $st->execute([$userId, $classId]);
  return (bool)$st->fetchColumn();
}

// --------------------
// Student session helpers
// --------------------
function current_student(): ?array {
  return isset($_SESSION['student']) && is_array($_SESSION['student']) ? $_SESSION['student'] : null;
}

function current_student_demo(): ?array {
  $demo = $_SESSION['student_demo'] ?? null;
  $user = current_user();
  if (!is_array($demo) || !$user) return null;
  if ((int)($demo['started_by_user_id'] ?? 0) !== (int)($user['id'] ?? 0)) return null;
  $classId = (int)($demo['class_id'] ?? 0);
  $referenceStudentId = (int)($demo['reference_student_id'] ?? 0);
  $mode = strtolower(trim((string)($demo['display_mode'] ?? '')));
  if ($classId <= 0 || $referenceStudentId <= 0 || !in_array($mode, ['groups', 'items', 'beginner'], true)) return null;
  return $demo;
}

function require_student(): void {
  if (!isset($_SESSION['student']['id']) && current_student_demo() === null) {
    if (is_ajax_request()) {
      auth_json_error('session_expired', t('session.expired.message', 'Die Sitzung ist abgelaufen. Bitte melde dich erneut an.'), 401, true);
    }
    $req = (string)($_SERVER['REQUEST_URI'] ?? url('student/index.php'));
    $path = (string)(parse_url($req, PHP_URL_PATH) ?? url('student/index.php'));
    $query = (string)(parse_url($req, PHP_URL_QUERY) ?? '');
    $next = safe_login_next_path($path . ($query !== '' ? ('?' . $query) : ''));
    header('Location: ' . url('student/login.php') . ($next !== '' ? ('?next=' . rawurlencode($next)) : ''));
    exit;
  }
}

// --------------------
// CSRF helpers
// --------------------
function csrf_token(): string {
  if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token']) || strlen($_SESSION['csrf_token']) < 16) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
  }
  return $_SESSION['csrf_token'];
}

function csrf_verify(): void {
  $t = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
  if (!is_string($t) || $t === '' || !hash_equals($_SESSION['csrf_token'] ?? '', $t)) {
    if (is_ajax_request()) {
      auth_json_error('csrf_failed', t('session.csrf_failed.message', 'Die Sicherheitsprüfung ist abgelaufen. Bitte lade die Seite neu oder melde dich erneut an.'), 403, true);
    }
    $requestPath = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');
    $isLoginRequest = in_array($requestPath, [url('login.php'), url('student/login.php')], true);
    if (!$isLoginRequest && (current_user() !== null || current_student() !== null)) {
      redirect_to_full_login();
    }
    throw new RuntimeException('CSRF Token ungültig.');
  }
}

// --------------------
// Audit
// --------------------
function audit(string $event, ?int $userId = null, array $details = []): void {
  try {
    $pdo = db();
    $ip = inet_pton($_SERVER['REMOTE_ADDR'] ?? '') ?: null;
    $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);
    $stmt = $pdo->prepare(
      "INSERT INTO audit_log (event_type, user_id, ip_address, user_agent, details_json)
       VALUES (?, ?, ?, ?, ?)"
    );
    $stmt->execute([
      $event,
      $userId,
      $ip,
      $ua,
      $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null
    ]);
  } catch (Throwable $e) {
    // never crash app because of audit
  }
}

// --------------------
// Student custom fields
// --------------------

function list_student_custom_fields(PDO $pdo): array {
  if (!db_has_table($pdo, 'student_fields')) return [];
  return $pdo->query(
    "SELECT id, field_key, label, label_en, default_value, sort_order\n" .
    "FROM student_fields\n" .
    "ORDER BY sort_order ASC, id ASC"
  )->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function student_custom_value_map(PDO $pdo, int $studentId): array {
  if ($studentId <= 0) return [];
  if (!db_has_table($pdo, 'student_fields')) return [];

  $sql =
    "SELECT sf.field_key, sf.default_value, v.value_text\n" .
    "FROM student_fields sf\n" .
    "LEFT JOIN student_field_values v ON v.field_id = sf.id AND v.student_id = ?\n" .
    "ORDER BY sf.sort_order ASC, sf.id ASC";

  $st = $pdo->prepare($sql);
  $st->execute([$studentId]);

  $out = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $key = trim((string)($row['field_key'] ?? ''));
    if ($key === '') continue;
    $val = $row['value_text'] ?? $row['default_value'] ?? '';
    $out[$key] = (string)$val;
  }
  return $out;
}

function save_student_custom_values(PDO $pdo, int $studentId, array $values, bool $fillDefaults = false): void {
  if ($studentId <= 0) return;
  $fields = list_student_custom_fields($pdo);
  if (!$fields) return;

  $ins = $pdo->prepare(
    "INSERT INTO student_field_values (student_id, field_id, value_text)\n" .
    "VALUES (?, ?, ?)\n" .
    "ON DUPLICATE KEY UPDATE value_text = VALUES(value_text), updated_at = CURRENT_TIMESTAMP"
  );

  $map = [];
  foreach ($fields as $f) {
    $key = (string)($f['field_key'] ?? '');
    if ($key === '') continue;
    $map[$key] = [
      'id' => (int)$f['id'],
      'default' => (string)($f['default_value'] ?? ''),
    ];
  }

  foreach ($map as $key => $meta) {
    $hasInput = array_key_exists($key, $values);
    $val = $hasInput ? trim((string)$values[$key]) : null;

    if ($val === null && $fillDefaults) {
      $val = $meta['default'];
    }

    if ($val === null) continue;
    $ins->execute([$studentId, (int)$meta['id'], $val]);
  }
}

function copy_student_custom_values(PDO $pdo, int $sourceStudentId, int $targetStudentId): bool {
  if ($sourceStudentId <= 0 || $targetStudentId <= 0) return false;
  if (!db_has_table($pdo, 'student_field_values')) return false;

  $sel = $pdo->prepare(
    "SELECT field_id, value_text FROM student_field_values WHERE student_id = ?"
  );
  $sel->execute([$sourceStudentId]);
  $rows = $sel->fetchAll(PDO::FETCH_ASSOC);
  if (!$rows) return false;

  $ins = $pdo->prepare(
    "INSERT INTO student_field_values (student_id, field_id, value_text)\n" .
    "VALUES (?, ?, ?)\n" .
    "ON DUPLICATE KEY UPDATE value_text = VALUES(value_text), updated_at = CURRENT_TIMESTAMP"
  );

  $copied = false;
  foreach ($rows as $r) {
    $fid = (int)($r['field_id'] ?? 0);
    if ($fid <= 0) continue;
    $ins->execute([$targetStudentId, $fid, (string)($r['value_text'] ?? '')]);
    $copied = true;
  }
  return $copied;
}

// --------------------
// System bindings (master data -> template fields)
// --------------------

/**
 * Returns the system value for a binding key.
 * Binding keys are stored in template_fields.meta_json.system_binding.
 */
function resolve_system_binding_value(string $binding, array $student, array $class): ?string {
  $binding = normalize_system_binding_key($binding);
  if (strpos($binding, 'student.custom.') === 0) {
    $key = substr($binding, strlen('student.custom.'));
    if ($key === '') return null;
    $custom = $student['custom_fields'] ?? [];
    if (array_key_exists($key, $custom)) {
      return (string)$custom[$key];
    }
    return '';
  }

  switch ($binding) {
    case 'student.first_name':
      return (string)($student['first_name'] ?? '');
    case 'student.last_name':
      return (string)($student['last_name'] ?? '');
    case 'student.full_name':
      $first = trim((string)($student['first_name'] ?? ''));
      $last = trim((string)($student['last_name'] ?? ''));
      return trim($first . ' ' . $last);
    case 'student.date_of_birth':
      // Default format: YYYY-MM-DD (PDF date fields can be formatted later)
      return (string)($student['date_of_birth'] ?? '');
    case 'student.absence_days_total':
      return (string)(int)($student['absence_days_total'] ?? 0);
    case 'student.absence_days_unexcused':
      return (string)(int)($student['absence_days_unexcused'] ?? 0);
    case 'ag.sentence':
      return (string)($student['ag_sentence'] ?? '');
    case 'class.school_year':
      return (string)($class['school_year'] ?? '');
    case 'class.grade_level':
      return $class['grade_level'] !== null ? (string)(int)$class['grade_level'] : '';
    case 'class.label':
      return (string)($class['label'] ?? '');
    case 'class.display':
      $g = $class['grade_level'] !== null ? (int)$class['grade_level'] : null;
      $l = (string)($class['label'] ?? '');
      $n = (string)($class['name'] ?? '');
      if ($g !== null && $l !== '') return (string)$g . $l;
      return $n;
    default:
      return null;
  }
}

function normalize_system_binding_key(string $binding): string {
  $k = trim($binding);
  return match ($k) {
    'name' => 'student.first_name',
    'fehltage' => 'student.absence_days_total',
    'unentschuldigte', 'unentschuldigt' => 'student.absence_days_unexcused',
    default => $k,
  };
}

function binding_condition_truthy(mixed $value): bool {
  if (is_bool($value)) return $value;
  if ($value === null) return false;
  if (is_int($value) || is_float($value)) return $value != 0;

  // Preserve the established content-check behavior: every non-empty field
  // value (including the string "0") counts as present.
  return trim((string)$value) !== '';
}

function binding_condition_boolean_value(mixed $value): bool {
  if (is_bool($value)) return $value;
  if ($value === null) return false;
  if (is_int($value) || is_float($value)) return $value != 0;

  $normalized = mb_strtolower(trim((string)$value), 'UTF-8');
  if (in_array($normalized, ['', '0', 'false', 'no', 'off', 'nein', 'falsch', 'null'], true)) return false;
  if (in_array($normalized, ['1', 'true', 'yes', 'on', 'ja', 'wahr'], true)) return true;
  return $normalized !== '';
}

function binding_condition_compare_values(mixed $left, string $op, mixed $right): bool {
  $op = match ($op) {
    '=' => '==',
    '<>' => '!=',
    default => $op,
  };

  if ($op === '===' || $op === '!==') {
    $same = get_debug_type($left) === get_debug_type($right) && $left === $right;
    return $op === '===' ? $same : !$same;
  }

  if ($op === '==' || $op === '!=') {
    if (is_bool($left) || is_bool($right)) {
      $same = binding_condition_boolean_value($left) === binding_condition_boolean_value($right);
    } elseif ($left === null || $right === null) {
      $same = ($left === null || trim((string)$left) === '')
        && ($right === null || trim((string)$right) === '');
    } else {
      $leftNumber = str_replace(',', '.', trim((string)$left));
      $rightNumber = str_replace(',', '.', trim((string)$right));
      if (is_numeric($leftNumber) && is_numeric($rightNumber)) {
        $same = (float)$leftNumber == (float)$rightNumber;
      } else {
        $same = (string)$left === (string)$right;
      }
    }
    return $op === '==' ? $same : !$same;
  }

  $leftNumber = str_replace(',', '.', trim((string)$left));
  $rightNumber = str_replace(',', '.', trim((string)$right));
  if (is_numeric($leftNumber) && is_numeric($rightNumber)) {
    $comparison = (float)$leftNumber <=> (float)$rightNumber;
  } else {
    $comparison = strcmp((string)$left, (string)$right);
  }

  return match ($op) {
    '>' => $comparison > 0,
    '>=' => $comparison >= 0,
    '<' => $comparison < 0,
    '<=' => $comparison <= 0,
    default => false,
  };
}

function binding_condition_matches(string $leftRaw, string $op, string $rightRaw): bool {
  return binding_condition_compare_values($leftRaw, $op, $rightRaw);
}

/**
 * Tokenize a condition without evaluating PHP code.
 *
 * Supported operators: !, not, &&, and, ||, or, xor, =, ==, ===, !=,
 * !==, <>, >, >=, < and <=. Text literals may use single or double quotes.
 */
function binding_condition_tokenize(string $expression): ?array {
  $tokens = [];
  $length = strlen($expression);
  $offset = 0;

  while ($offset < $length) {
    $rest = substr($expression, $offset);
    if (preg_match('/^\s+/u', $rest, $space)) {
      $offset += strlen((string)$space[0]);
      continue;
    }

    $char = $expression[$offset];
    if ($char === '"' || $char === "'") {
      $quote = $char;
      $offset++;
      $value = '';
      $closed = false;
      while ($offset < $length) {
        $current = $expression[$offset++];
        if ($current === $quote) {
          $closed = true;
          break;
        }
        if ($current === '\\' && $offset < $length) {
          $escaped = $expression[$offset++];
          $value .= match ($escaped) {
            'n' => "\n",
            'r' => "\r",
            't' => "\t",
            default => $escaped,
          };
          continue;
        }
        $value .= $current;
      }
      if (!$closed) return null;
      $tokens[] = ['type' => 'literal', 'value' => $value];
      continue;
    }

    $operator = null;
    foreach (['!==', '===', '>=', '<=', '==', '!=', '&&', '||', '<>', '!', '>', '<', '=', '(', ')'] as $candidate) {
      if (str_starts_with($rest, $candidate)) {
        $operator = $candidate;
        break;
      }
    }
    if ($operator !== null) {
      $tokens[] = ['type' => $operator === '(' || $operator === ')' ? $operator : 'operator', 'value' => $operator];
      $offset += strlen($operator);
      continue;
    }

    if (preg_match('/^-?(?:[0-9]+(?:[.,][0-9]+)?|[.,][0-9]+)/', $rest, $number)) {
      $raw = str_replace(',', '.', (string)$number[0]);
      $tokens[] = ['type' => 'literal', 'value' => (float)$raw];
      $offset += strlen((string)$number[0]);
      continue;
    }

    if (!preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_.:\-]*/', $rest, $identifier)) return null;
    $raw = (string)$identifier[0];
    $keyword = strtolower($raw);
    if (in_array($keyword, ['and', 'or', 'xor', 'not'], true)) {
      $tokens[] = ['type' => 'operator', 'value' => $keyword];
    } elseif ($keyword === 'true') {
      $tokens[] = ['type' => 'literal', 'value' => true];
    } elseif ($keyword === 'false') {
      $tokens[] = ['type' => 'literal', 'value' => false];
    } elseif ($keyword === 'null' || $keyword === 'empty') {
      $tokens[] = ['type' => 'literal', 'value' => null];
    } else {
      $tokens[] = ['type' => 'operand', 'value' => $raw];
    }
    $offset += strlen($raw);
  }

  $tokens[] = ['type' => 'eof', 'value' => null];
  return $tokens;
}

function binding_condition_parse_primary(array $tokens, int &$index, callable $resolver): array {
  $token = $tokens[$index] ?? ['type' => 'eof', 'value' => null];
  if ($token['type'] === 'literal') {
    $index++;
    return [true, $token['value']];
  }
  if ($token['type'] === 'operand') {
    $index++;
    return [true, (string)$resolver((string)$token['value'])];
  }
  if ($token['type'] === '(') {
    $index++;
    [$ok, $value] = binding_condition_parse_or($tokens, $index, $resolver);
    if (!$ok || ($tokens[$index]['type'] ?? '') !== ')') return [false, null];
    $index++;
    return [true, $value];
  }
  return [false, null];
}

function binding_condition_parse_unary(array $tokens, int &$index, callable $resolver): array {
  $token = $tokens[$index] ?? ['type' => 'eof', 'value' => null];
  if ($token['type'] === 'operator' && in_array($token['value'], ['!', 'not'], true)) {
    $index++;
    [$ok, $value] = binding_condition_parse_unary($tokens, $index, $resolver);
    return $ok ? [true, !binding_condition_truthy($value)] : [false, null];
  }
  return binding_condition_parse_primary($tokens, $index, $resolver);
}

function binding_condition_parse_comparison(array $tokens, int &$index, callable $resolver): array {
  [$ok, $left] = binding_condition_parse_unary($tokens, $index, $resolver);
  if (!$ok) return [false, null];

  $token = $tokens[$index] ?? ['type' => 'eof', 'value' => null];
  $comparisons = ['=', '==', '===', '!=', '!==', '<>', '>', '>=', '<', '<='];
  if ($token['type'] !== 'operator' || !in_array($token['value'], $comparisons, true)) {
    return [true, $left];
  }

  $index++;
  [$rightOk, $right] = binding_condition_parse_unary($tokens, $index, $resolver);
  if (!$rightOk) return [false, null];
  return [true, binding_condition_compare_values($left, (string)$token['value'], $right)];
}

function binding_condition_parse_and(array $tokens, int &$index, callable $resolver): array {
  [$ok, $value] = binding_condition_parse_comparison($tokens, $index, $resolver);
  if (!$ok) return [false, null];
  while (true) {
    $token = $tokens[$index] ?? ['type' => 'eof', 'value' => null];
    if ($token['type'] !== 'operator' || !in_array($token['value'], ['&&', 'and'], true)) break;
    $index++;
    [$rightOk, $right] = binding_condition_parse_comparison($tokens, $index, $resolver);
    if (!$rightOk) return [false, null];
    $value = binding_condition_truthy($value) && binding_condition_truthy($right);
  }
  return [true, $value];
}

function binding_condition_parse_xor(array $tokens, int &$index, callable $resolver): array {
  [$ok, $value] = binding_condition_parse_and($tokens, $index, $resolver);
  if (!$ok) return [false, null];
  while (($tokens[$index]['type'] ?? '') === 'operator' && ($tokens[$index]['value'] ?? '') === 'xor') {
    $index++;
    [$rightOk, $right] = binding_condition_parse_and($tokens, $index, $resolver);
    if (!$rightOk) return [false, null];
    $value = binding_condition_truthy($value) !== binding_condition_truthy($right);
  }
  return [true, $value];
}

function binding_condition_parse_or(array $tokens, int &$index, callable $resolver): array {
  [$ok, $value] = binding_condition_parse_xor($tokens, $index, $resolver);
  if (!$ok) return [false, null];
  while (true) {
    $token = $tokens[$index] ?? ['type' => 'eof', 'value' => null];
    if ($token['type'] !== 'operator' || !in_array($token['value'], ['||', 'or'], true)) break;
    $index++;
    [$rightOk, $right] = binding_condition_parse_xor($tokens, $index, $resolver);
    if (!$rightOk) return [false, null];
    $value = binding_condition_truthy($value) || binding_condition_truthy($right);
  }
  return [true, $value];
}

function binding_condition_evaluate(string $expression, callable $resolver): bool {
  $tokens = binding_condition_tokenize(trim($expression));
  if ($tokens === null) return false;
  $index = 0;
  [$ok, $value] = binding_condition_parse_or($tokens, $index, $resolver);
  if (!$ok || ($tokens[$index]['type'] ?? '') !== 'eof') return false;
  return binding_condition_truthy($value);
}

function resolve_binding_condition_operand_value(string $key, array $student, array $class, array $fieldValues = []): string {
  $k = trim($key);
  if (str_starts_with($k, 'field:')) {
    $fname = trim(substr($k, 6));
    if ($fname === '') return '';
    if (array_key_exists($fname, $fieldValues)) return (string)$fieldValues[$fname];
    $needle = mb_strtolower($fname, 'UTF-8');
    foreach ($fieldValues as $n => $v) {
      if (mb_strtolower((string)$n, 'UTF-8') === $needle) return (string)$v;
    }
    return '';
  }
  $normalized = normalize_system_binding_key($k);
  $v = resolve_system_binding_value($normalized, $student, $class);
  return $v === null ? '' : (string)$v;
}

function resolve_field_reference_value(string $fieldName, array $fieldValues, array $fieldMetaByName = []): string {
  $value = '';
  if (array_key_exists($fieldName, $fieldValues)) {
    $value = (string)$fieldValues[$fieldName];
  } else {
    $needle = mb_strtolower($fieldName, 'UTF-8');
    foreach ($fieldValues as $n => $v) {
      if (mb_strtolower((string)$n, 'UTF-8') === $needle) {
        $value = (string)$v;
        $fieldName = (string)$n;
        break;
      }
    }
  }

  $metaDef = $fieldMetaByName[$fieldName] ?? null;
  if (!is_array($metaDef)) return $value;

  $fieldType = (string)($metaDef['field_type'] ?? '');
  $meta = is_array($metaDef['meta'] ?? null) ? $metaDef['meta'] : [];
  $mode = (string)($meta['date_format_mode'] ?? 'preset');
  $fmt = $mode === 'custom' ? (string)($meta['date_format_custom'] ?? '') : (string)($meta['date_format_preset'] ?? '');
  $fmt = trim($fmt);
  if ($fmt !== '' && ($fieldType === 'date' || isset($meta['date_format_mode']) || isset($meta['date_format_preset']) || isset($meta['date_format_custom']))) {
    return format_date_pattern($value, $fmt);
  }
  return $value;
}

/**
 * Render a condition segment until EOF, {{:}} or {{?}}.
 *
 * @return array{0:string,1:string,2:int} rendered text, stop token, new offset
 */
function render_binding_condition_segment(string $tpl, int $offset, callable $resolver, bool $stopAtControl): array {
  $out = '';
  $length = strlen($tpl);

  while ($offset < $length) {
    $open = strpos($tpl, '{{', $offset);
    if ($open === false) {
      $out .= substr($tpl, $offset);
      return [$out, 'eof', $length];
    }
    $out .= substr($tpl, $offset, $open - $offset);

    $close = strpos($tpl, '}}', $open + 2);
    if ($close === false) {
      $out .= substr($tpl, $open);
      return [$out, 'eof', $length];
    }

    $wholeTag = substr($tpl, $open, $close + 2 - $open);
    $tag = trim(substr($tpl, $open + 2, $close - $open - 2));
    $offset = $close + 2;

    if ($tag === ':' || $tag === '?') {
      if ($stopAtControl) return [$out, $tag === ':' ? 'else' : 'end', $offset];
      $out .= $wholeTag;
      continue;
    }

    if ($tag === '' || !str_ends_with($tag, '?')) {
      $out .= $wholeTag;
      continue;
    }

    $expression = trim(substr($tag, 0, -1));
    if ($expression === '') {
      $out .= $wholeTag;
      continue;
    }

    $blockStart = $open;
    [$whenTrue, $stop, $nextOffset] = render_binding_condition_segment($tpl, $offset, $resolver, true);
    $whenFalse = '';
    if ($stop === 'else') {
      [$whenFalse, $stop, $nextOffset] = render_binding_condition_segment($tpl, $nextOffset, $resolver, true);
    }

    if ($stop !== 'end') {
      // Keep incomplete blocks unchanged so an editing mistake is visible and
      // does not silently remove report text.
      $out .= substr($tpl, $blockStart, $nextOffset - $blockStart);
      return [$out, 'eof', $nextOffset];
    }

    $out .= binding_condition_evaluate($expression, $resolver) ? $whenTrue : $whenFalse;
    $offset = $nextOffset;
  }

  return [$out, 'eof', $offset];
}

/**
 * Conditional block syntax:
 *   {{student.absence_days_total>0?}} ... {{?}}
 *   {{ag.sentence?}} ... {{:}} fallback {{?}}
 *   {{!field:class_representative?}} ... {{?}}
 *   {{(field:a == "yes" || field:b >= 2) && !field:c?}} ... {{?}}
 */
function apply_binding_condition_blocks(string $tpl, callable $resolver): string {
  [$out] = render_binding_condition_segment($tpl, 0, $resolver, false);
  return $out;
}

/**
 * Format an ISO-ish date (YYYY-MM-DD or YYYY-MM-DD HH:MM:SS) to a Moment-like pattern.
 * Supported tokens: DD, D, MM, M, YYYY, YY, MMM, MMMM
 * Examples: "DD.MM.YYYY", "MM/DD/YYYY", "D. MMMM YYYY".
 */
// Zeilen 325–382
function format_date_pattern(?string $iso, string $pattern): string {
  $iso = trim((string)$iso);
  if ($iso === '') return '';

  // Accept YYYY-MM-DD or any string DateTime can parse.
  try {
    $dt = new DateTimeImmutable($iso);
  } catch (Throwable $e) {
    $datePart = substr($iso, 0, 10);
    try {
      $dt = new DateTimeImmutable($datePart);
    } catch (Throwable $e2) {
      return $iso; // fallback: keep original
    }
  }

  // German month names
  $monthsShort = [
    1 => 'Jan', 2 => 'Feb', 3 => 'Mär', 4 => 'Apr', 5 => 'Mai', 6 => 'Jun',
    7 => 'Jul', 8 => 'Aug', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Dez'
  ];
  $monthsLong = [
    1 => 'Januar', 2 => 'Februar', 3 => 'März', 4 => 'April', 5 => 'Mai', 6 => 'Juni',
    7 => 'Juli', 8 => 'August', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Dezember'
  ];

  $m = (int)$dt->format('n');

  $repl = [
    'MMMM' => $monthsLong[$m] ?? $dt->format('F'),
    'MMM'  => $monthsShort[$m] ?? $dt->format('M'),
    'YYYY' => $dt->format('Y'),
    'YY'   => $dt->format('y'),
    'DD'   => $dt->format('d'),
    'D'    => (string)(int)$dt->format('j'),
    'MM'   => $dt->format('m'),
    'M'    => (string)(int)$dt->format('n'),
  ];

  // Replace ONLY tokens in the original pattern (longest first to avoid partial matches)
  $out = preg_replace_callback(
    '/(?<![[:alpha:]])(MMMM|MMM|YYYY|YY|DD|MM|D|M)(?![[:alpha:]])/u',
    static function(array $m) use ($repl): string {
      $tok = $m[1];
      return $repl[$tok] ?? $tok;
    },
    $pattern
  );

  return (string)$out;
}

/**
 * Resolve a binding template like:
 *   "{{student.first_name}} {{student.last_name}} ({{class.display}})"
 */
function resolve_system_binding_template(string $tpl, array $student, array $class, array $fieldMeta = [], ?string $fieldType = null, array $fieldValues = [], array $fieldMetaByName = []): string {
  $tpl = (string)$tpl;
  if ($tpl === '') return '';

  $tpl = apply_binding_condition_blocks($tpl, static function(string $key) use ($student, $class, $fieldValues): string {
    return resolve_binding_condition_operand_value($key, $student, $class, $fieldValues);
  });

  $dateFmt = '';
  if (($fieldType ?? '') === 'date' || isset($fieldMeta['date_format_mode']) || isset($fieldMeta['date_format_preset']) || isset($fieldMeta['date_format_custom'])) {
    $mode = (string)($fieldMeta['date_format_mode'] ?? 'preset');
    if ($mode === 'custom') $dateFmt = (string)($fieldMeta['date_format_custom'] ?? '');
    else $dateFmt = (string)($fieldMeta['date_format_preset'] ?? '');
    $dateFmt = trim($dateFmt);
  }

  $out = preg_replace_callback('/\{\{\s*([a-zA-Z0-9_.:-]+)\s*\}\}/', function($m) use ($student, $class, $dateFmt, $fieldValues, $fieldMetaByName) {
    $key = trim((string)($m[1] ?? ''));
    if (str_starts_with($key, 'field:')) {
      $fname = trim(substr($key, 6));
      if ($fname === '') return '';
      return resolve_field_reference_value($fname, $fieldValues, $fieldMetaByName);
    }
    $val = resolve_binding_condition_operand_value($key, $student, $class, $fieldValues);
    if ($key === 'student.date_of_birth' && $dateFmt !== '') {
      return format_date_pattern((string)$val, $dateFmt);
    }
    return (string)$val;
  }, $tpl);

  return $out === null ? '' : (string)$out;
}

function student_period_absence_values(PDO $pdo, int $studentId, int $classId, string $schoolYear, string $periodLabel): array {
  if ($studentId <= 0 || $schoolYear === '') {
    return ['absence_days_total' => 0, 'absence_days_unexcused' => 0];
  }
  if (!db_has_table($pdo, 'student_period_absences')) {
    return ['absence_days_total' => 0, 'absence_days_unexcused' => 0];
  }

  $st = $pdo->prepare(
    "SELECT absence_days_total, absence_days_unexcused
     FROM student_period_absences
     WHERE student_id=? AND school_year=? AND period_label=?
     LIMIT 1"
  );
  $st->execute([$studentId, $schoolYear, $periodLabel !== '' ? $periodLabel : 'Standard']);
  $row = $st->fetch(PDO::FETCH_ASSOC);
  if (!$row) {
    return ['absence_days_total' => 0, 'absence_days_unexcused' => 0];
  }
  return [
    'absence_days_total' => (int)($row['absence_days_total'] ?? 0),
    'absence_days_unexcused' => (int)($row['absence_days_unexcused'] ?? 0),
  ];
}

function report_instance_field_value_map(PDO $pdo, int $reportInstanceId): array {
  if ($reportInstanceId <= 0) return [];
  $st = $pdo->prepare(
    "SELECT tf.field_name, fv.value_text, fv.value_json, fv.source
     FROM field_values fv
     INNER JOIN template_fields tf ON tf.id=fv.template_field_id
     WHERE fv.report_instance_id=?
     ORDER BY
       CASE fv.source
         WHEN 'teacher' THEN 30
         WHEN 'child' THEN 20
         WHEN 'system' THEN 10
         ELSE 0
       END DESC,
       fv.updated_at DESC,
       fv.id DESC"
  );
  $st->execute([$reportInstanceId]);
  $map = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $fname = trim((string)($r['field_name'] ?? ''));
    if ($fname === '' || array_key_exists($fname, $map)) continue;
    $v = (string)($r['value_text'] ?? '');
    if ($v === '' && isset($r['value_json']) && $r['value_json'] !== null && $r['value_json'] !== '') {
      $dec = json_decode((string)$r['value_json'], true);
      if (is_scalar($dec)) $v = (string)$dec;
    }
    $map[$fname] = $v;
  }
  return $map;
}

function class_report_field_value_map(PDO $pdo, int $templateId, int $classId, string $schoolYear, string $periodLabel): array {
  if ($templateId <= 0 || $classId <= 0 || $schoolYear === '') return [];

  $classPeriod = class_report_period_label($classId, $periodLabel);
  $ri = $pdo->prepare(
    "SELECT id
     FROM report_instances
     WHERE template_id=? AND student_id IS NULL AND school_year=? AND period_label=?
     ORDER BY id DESC
     LIMIT 1"
  );
  $ri->execute([$templateId, $schoolYear, $classPeriod]);
  $riId = (int)($ri->fetchColumn() ?: 0);
  if ($riId <= 0) return [];
  return report_instance_field_value_map($pdo, $riId);
}

/**
 * Resolves all bound (system) template fields for a report instance without
 * changing stored report values.
 *
 * @return array{template_field_ids: array<int>, values: array<int, array{field_name: string, value: string}>}
 */
function resolved_system_bindings_for_report(PDO $pdo, int $reportInstanceId): array {
  $ri = $pdo->prepare(
    "SELECT ri.id, ri.template_id, ri.student_id, ri.school_year, ri.period_label,
            s.first_name, s.last_name, s.date_of_birth,
            (SELECT sca.class_id
               FROM student_class_assignments sca
               INNER JOIN classes cm ON cm.id=sca.class_id
              WHERE sca.student_id=COALESCE(NULLIF(s.master_student_id, 0), s.id)
                AND cm.school_year=ri.school_year AND cm.period_label=ri.period_label
              ORDER BY cm.is_active DESC, cm.id DESC
              LIMIT 1) AS class_id
     FROM report_instances ri
     LEFT JOIN students s ON s.id=ri.student_id
     WHERE ri.id=? LIMIT 1"
  );
  $ri->execute([$reportInstanceId]);
  $row = $ri->fetch(PDO::FETCH_ASSOC);
  if (!$row) return ['template_field_ids' => [], 'values' => []];

  $classId = (int)($row['class_id'] ?? 0);
  if ($classId <= 0) {
    $classId = class_id_from_report_period_label($row['period_label'] ?? null);
  }
  $class = [];
  if ($classId > 0) {
    $cs = $pdo->prepare("SELECT id, school_year, period_label, grade_level, label, name FROM classes WHERE id=? LIMIT 1");
    $cs->execute([$classId]);
    $class = $cs->fetch(PDO::FETCH_ASSOC) ?: [];
  }

  $studentId = (int)($row['student_id'] ?? 0);
  $absence = student_period_absence_values($pdo, $studentId, $classId, (string)($row['school_year'] ?? ''), (string)($row['period_label'] ?? 'Standard'));
  $student = [
    'first_name' => $row['first_name'] ?? '',
    'last_name' => $row['last_name'] ?? '',
    'date_of_birth' => $row['date_of_birth'] ?? '',
    'absence_days_total' => (int)($absence['absence_days_total'] ?? 0),
    'absence_days_unexcused' => (int)($absence['absence_days_unexcused'] ?? 0),
    'ag_sentence' => report_instance_ag_text($pdo, $reportInstanceId),
    'custom_fields' => $studentId > 0 ? student_custom_value_map($pdo, $studentId) : [],
  ];

  $tf = $pdo->prepare(
    "SELECT id, field_name, field_type, meta_json
     FROM template_fields
     WHERE template_id=?"
  );
  $tf->execute([(int)$row['template_id']]);
  $tfRows = $tf->fetchAll(PDO::FETCH_ASSOC);

  $fieldValues = report_instance_field_value_map($pdo, $reportInstanceId);
  $classFieldValues = class_report_field_value_map(
    $pdo,
    (int)$row['template_id'],
    $classId,
    (string)($row['school_year'] ?? ''),
    (string)($row['period_label'] ?? 'Standard')
  );
  foreach ($classFieldValues as $k => $v) {
    if (!array_key_exists($k, $fieldValues)) $fieldValues[$k] = $v;
  }

  $fieldMetaByName = [];
  foreach ($tfRows as $fr) {
    $fname = trim((string)($fr['field_name'] ?? ''));
    if ($fname === '') continue;
    $meta = [];
    if (!empty($fr['meta_json'])) {
      $meta = json_decode((string)$fr['meta_json'], true);
      if (!is_array($meta)) $meta = [];
    }
    $fieldMetaByName[$fname] = [
      'field_type' => (string)($fr['field_type'] ?? ''),
      'meta' => $meta,
    ];
  }

  $tfIds = array_values(array_filter(array_map(static fn(array $f): int => (int)($f['id'] ?? 0), $tfRows), static fn(int $id): bool => $id > 0));
  $resolved = [];

  foreach ($tfRows as $f) {
    $meta = [];
    if (!empty($f['meta_json'])) {
      $meta = json_decode((string)$f['meta_json'], true);
      if (!is_array($meta)) $meta = [];
    }

    $fieldType = isset($f['field_type']) ? (string)$f['field_type'] : null;

    $tpl = isset($meta['system_binding_tpl']) ? trim((string)$meta['system_binding_tpl']) : '';
    if ($tpl !== '') {
      $val = resolve_system_binding_template($tpl, $student, $class, $meta, $fieldType, $fieldValues, $fieldMetaByName);
      $fname = trim((string)($f['field_name'] ?? ''));
      $fid = (int)($f['id'] ?? 0);
      if ($fid > 0) {
        $resolved[$fid] = ['field_name' => $fname, 'value' => (string)$val];
      }
      if ($fname !== '') $fieldValues[$fname] = (string)$val;
      continue;
    }

    $binding = isset($meta['system_binding']) ? trim((string)$meta['system_binding']) : '';
    if ($binding === '') continue;
    $val = resolve_system_binding_value($binding, $student, $class);
    if ($val === null) continue;

    if ($binding === 'student.date_of_birth') {
      $mode = (string)($meta['date_format_mode'] ?? 'preset');
      $fmt = $mode === 'custom' ? (string)($meta['date_format_custom'] ?? '') : (string)($meta['date_format_preset'] ?? '');
      $fmt = trim($fmt);
      if ($fmt !== '' && (($fieldType ?? '') === 'date' || isset($meta['date_format_mode']))) {
        $val = format_date_pattern((string)$val, $fmt);
      }
    }

    $fname = trim((string)($f['field_name'] ?? ''));
    $fid = (int)($f['id'] ?? 0);
    if ($fid > 0) {
      $resolved[$fid] = ['field_name' => $fname, 'value' => (string)$val];
    }
    if ($fname !== '') $fieldValues[$fname] = (string)$val;
  }

  return ['template_field_ids' => $tfIds, 'values' => $resolved];
}

/**
 * Upserts all bound (system) template fields into field_values for a report instance.
 * This is safe to call multiple times.
 */
function apply_system_bindings(PDO $pdo, int $reportInstanceId): void {
  $resolved = resolved_system_bindings_for_report($pdo, $reportInstanceId);
  $tfIds = $resolved['template_field_ids'];
  $values = $resolved['values'];

  if ($tfIds) {
    $ph = implode(',', array_fill(0, count($tfIds), '?'));
    $params = array_merge([$reportInstanceId], $tfIds);
    $del = $pdo->prepare("DELETE FROM field_values WHERE report_instance_id=? AND source='system' AND template_field_id IN ($ph)");
    $del->execute($params);
  }

  if (!$values) return;

  $up = $pdo->prepare(
    "INSERT INTO field_values (report_instance_id, template_field_id, value_text, source, updated_by_user_id, updated_at)
     VALUES (?, ?, ?, 'system', NULL, NOW())
     ON DUPLICATE KEY UPDATE value_text=VALUES(value_text), source='system', updated_by_user_id=NULL, updated_at=NOW()"
  );
  foreach ($values as $fieldId => $entry) {
    $up->execute([$reportInstanceId, (int)$fieldId, (string)($entry['value'] ?? '')]);
  }
}


function ag_sentence_for_names(string $firstName, array $agNames): string {
  $firstName = trim($firstName);
  $clean = [];
  foreach ($agNames as $name) {
    $n = trim((string)$name);
    if ($n !== '') $clean[] = $n;
  }
  if (!$clean) return '';
  $parts = array_map(static fn(string $n): string => 'der ' . $n, $clean);
  $count = count($parts);
  if ($count === 1) $list = $parts[0];
  elseif ($count === 2) $list = $parts[0] . ' und ' . $parts[1];
  else $list = implode(', ', array_slice($parts, 0, -1)) . ' und ' . $parts[$count - 1];
  return $firstName . ' hat erfolgreich an ' . $list . ' teilgenommen.';
}


function ag_merge_generated_with_manual(string $generatedText, ?string $manualText): string {
  $generated = trim($generatedText);
  $manual = trim((string)($manualText ?? ''));

  if ($generated === '') return $manual;
  if ($manual === '') return $generated;
  if ($manual === $generated) return $generated;
  if (str_starts_with($manual, $generated . "\n")) return $manual;

  return $generated . "\n" . $manual;
}

function report_instance_ag_text(PDO $pdo, int $reportInstanceId): string {
  if ($reportInstanceId <= 0 || !db_has_table($pdo, 'student_ag_assignments')) return '';
  $st = $pdo->prepare(
    "SELECT s.first_name, a.ag_name
" .
    "FROM report_instances ri
" .
    "JOIN students s ON s.id=ri.student_id
" .
    "LEFT JOIN student_ag_assignments saa ON saa.student_id=s.id AND saa.school_year=ri.school_year AND saa.period_label=ri.period_label
" .
    "LEFT JOIN ag_catalog a ON a.id=saa.ag_id
" .
    "WHERE ri.id=?
" .
    "ORDER BY a.sort_order ASC, a.ag_name ASC"
  );
  $st->execute([$reportInstanceId]);
  $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  if (!$rows) return '';
  $firstName = (string)($rows[0]['first_name'] ?? '');
  $names = [];
  foreach ($rows as $r) {
    $name = trim((string)($r['ag_name'] ?? ''));
    if ($name !== '') $names[] = $name;
  }
  return ag_sentence_for_names($firstName, $names);
}

// --------------------
// Mail
// --------------------
function send_email(string $to, string $subject, string $htmlBody): bool {
  $cfg = app_config();
  try {
    $message = leb_build_mail_message((array)($cfg['mail'] ?? []), $to, $subject, $htmlBody);
  } catch (Throwable $e) {
    error_log('LEB mail could not be built: ' . $e->getMessage());
    return false;
  }

  // Align the envelope sender with the visible From address. SPF and DMARC
  // evaluate this address; a Return-Path header alone cannot set it.
  $additionalParams = '-f' . escapeshellarg($message['envelope_sender']);
  $sent = mail(
    $message['to'],
    $message['subject'],
    $message['body'],
    $message['headers'],
    $additionalParams
  );
  if (!$sent) {
    // Some shared hosts reject custom sendmail parameters even though the same
    // locally configured sender is accepted without them. Retry only after the
    // transport explicitly rejected the first attempt, so successful sends are
    // never duplicated.
    error_log('LEB mail transport rejected the envelope-sender attempt for recipient ' . $message['to'] . '; retrying without custom parameters.');
    $sent = mail(
      $message['to'],
      $message['subject'],
      $message['body'],
      $message['headers']
    );
  }
  if (!$sent) error_log('LEB mail was rejected by the local mail transport for recipient ' . $message['to']);
  return $sent;
}

// --------------------
// Password reset tokens
// --------------------


function teacher_notification_summary(PDO $pdo, int $userId): array {
  $out = [
    'delegations_open' => 0,
    'tasks_open' => 0,
    'tasks_total' => 0,
    'classes' => [],
    'deadlines' => [],
  ];
  if ($userId <= 0) return $out;

  $classesSt = $pdo->prepare(
    "SELECT c.id, c.school_year, c.period_label, c.grade_level, c.label, c.name
"
    . "FROM classes c
"
    . "JOIN user_class_assignments uca ON uca.class_id=c.id
"
    . "WHERE uca.user_id=? AND c.is_active=1
"
    . "ORDER BY c.school_year DESC, c.grade_level DESC, c.label ASC, c.name ASC"
  );
  $classesSt->execute([$userId]);
  $classes = $classesSt->fetchAll(PDO::FETCH_ASSOC) ?: [];
  if (!$classes) return $out;

  $classIds = array_map(static fn(array $c): int => (int)$c['id'], $classes);
  $in = implode(',', array_fill(0, count($classIds), '?'));

  $delegationMap = [];
  $dSt = $pdo->prepare(
    "SELECT class_id, COUNT(*) AS c FROM class_group_delegations WHERE user_id=? AND status='open' AND class_id IN ($in) GROUP BY class_id"
  );
  $dSt->execute(array_merge([$userId], $classIds));
  foreach ($dSt->fetchAll(PDO::FETCH_ASSOC) as $r) $delegationMap[(int)$r['class_id']] = (int)$r['c'];

  $taskTotalMap = [];
  $taskOpenMap = [];
  if (db_has_table($pdo, 'report_instances') && db_has_column($pdo, 'report_instances', 'status')) {
    $tSt = $pdo->prepare(
      "SELECT sca.class_id, COUNT(*) AS total, SUM(CASE WHEN ri.status IN ('locked','final') THEN 0 ELSE 1 END) AS open
"
      . "FROM report_instances ri
"
      . "JOIN students s ON s.id=ri.student_id
"
      . "JOIN student_class_assignments sca ON sca.student_id=COALESCE(NULLIF(s.master_student_id, 0), s.id)
"
      . "JOIN classes c ON c.id=sca.class_id AND c.school_year=ri.school_year AND c.period_label=ri.period_label
"
      . "WHERE sca.class_id IN ($in)
"
      . "GROUP BY sca.class_id"
    );
    $tSt->execute($classIds);
    foreach ($tSt->fetchAll(PDO::FETCH_ASSOC) as $r) {
      $cid = (int)$r['class_id'];
      $taskTotalMap[$cid] = (int)$r['total'];
      $taskOpenMap[$cid] = (int)$r['open'];
    }
  }

  $deadlineSeen = [];
  foreach ($classes as $c) {
    $cid = (int)$c['id'];
    $grade = $c['grade_level'] !== null ? (int)$c['grade_level'] : null;
    $label = trim((string)($c['label'] ?? ''));
    $name = trim((string)($c['name'] ?? ''));
    $classLabel = ($grade !== null && $label !== '') ? ($grade . $label) : ($name !== '' ? $name : ('#' . $cid));
    $year = (string)($c['school_year'] ?? '');
    $period = normalize_class_period_label((string)($c['period_label'] ?? 'Standard'));

    $delegOpen = (int)($delegationMap[$cid] ?? 0);
    $tasksOpen = max(0, (int)($taskOpenMap[$cid] ?? 0));
    $tasksTotal = max(0, (int)($taskTotalMap[$cid] ?? 0));

    $out['delegations_open'] += $delegOpen;
    $out['tasks_open'] += $tasksOpen;
    $out['tasks_total'] += $tasksTotal;

    $out['classes'][] = [
      'class_id' => $cid,
      'class_label' => $classLabel,
      'school_year' => $year,
      'period_label' => $period,
      'delegations_open' => $delegOpen,
      'tasks_open' => $tasksOpen,
      'tasks_total' => $tasksTotal,
    ];

    $deadlineKey = $year . '|' . $period;
    if ($year === '' || isset($deadlineSeen[$deadlineKey])) continue;
    $deadlineSeen[$deadlineKey] = true;
    $rows = fetch_submission_deadlines($pdo, $year, $period);
    foreach (submission_deadline_types() as $dKey => $meta) {
      $row = $rows[$dKey] ?? null;
      if (!$row || empty($row['due_at'])) continue;
      $out['deadlines'][] = [
        'school_year' => $year,
        'period_label' => $period,
        'type_key' => $dKey,
        'type_label' => (string)($meta['label'] ?? $dKey),
        'due_at' => (string)$row['due_at'],
      ];
    }
  }

  usort($out['deadlines'], static function(array $a, array $b): int {
    return strcmp((string)$a['due_at'], (string)$b['due_at']);
  });

  return $out;
}

function build_teacher_notification_email(string $name, array $summary, string $lang = 'de'): string {
  $safeName = h($name);
  $lang = strtolower(trim($lang)) === 'en' ? 'en' : 'de';
  $isEn = ($lang === 'en');
  $open = (int)($summary['tasks_open'] ?? 0);
  $total = (int)($summary['tasks_total'] ?? 0);
  $delegations = (int)($summary['delegations_open'] ?? 0);
  $classes = is_array($summary['classes'] ?? null) ? $summary['classes'] : [];
  $deadlines = is_array($summary['deadlines'] ?? null) ? $summary['deadlines'] : [];

  $classRows = '';
  foreach ($classes as $c) {
    $classRows .= '<tr>'
      . '<td style="padding:8px;border-bottom:1px solid #e5e7eb;">' . h((string)($c['class_label'] ?? '')) . '</td>'
      . '<td style="padding:8px;border-bottom:1px solid #e5e7eb;text-align:right;">' . (int)($c['delegations_open'] ?? 0) . '</td>'
      . '<td style="padding:8px;border-bottom:1px solid #e5e7eb;text-align:right;">' . (int)($c['tasks_open'] ?? 0) . ' / ' . (int)($c['tasks_total'] ?? 0) . '</td>'
      . '</tr>';
  }
  if ($classRows === '') $classRows = '<tr><td colspan="3" style="padding:8px;color:#6b7280;">' . ($lang === 'en' ? 'No classes assigned.' : 'Keine Klassen zugeordnet.') . '</td></tr>';

  $deadlineRows = '';
  foreach ($deadlines as $d) {
    $deadlineRows .= '<tr>'
      . '<td style="padding:8px;border-bottom:1px solid #e5e7eb;">' . h((string)($d['type_label'] ?? '')) . '</td>'
      . '<td style="padding:8px;border-bottom:1px solid #e5e7eb;">' . h((string)($d['school_year'] ?? '')) . ' · ' . h((string)($d['period_label'] ?? '')) . '</td>'
      . '<td style="padding:8px;border-bottom:1px solid #e5e7eb;">' . h((($tmp = db_datetime_to_user_datetime((string)($d['due_at'] ?? ''))) ? $tmp->format($lang === 'en' ? 'Y-m-d' : 'd.m.Y') : '–')) . '</td>'
      . '</tr>';
  }
  if ($deadlineRows === '') $deadlineRows = '<tr><td colspan="3" style="padding:8px;color:#6b7280;">' . ($lang === 'en' ? 'No deadlines set.' : 'Keine Fristen gesetzt.') . '</td></tr>';

  return '<div style="font-family:Inter,Segoe UI,Arial,sans-serif;background:#f3f4f6;padding:20px;">'
    . '<div style="max-width:760px;margin:0 auto;background:#fff;border:1px solid #e5e7eb;border-radius:12px;overflow:hidden;">'
    . '<div style="background:#0b57d0;color:#fff;padding:16px 20px;"><h2 style="margin:0;font-size:20px;">' . ($isEn ? 'LEB Tool notification' : 'LEB-Tool Benachrichtigung') . '</h2></div>'
    . '<div style="padding:18px 20px;color:#111827;line-height:1.5;">'
    . '<p style="margin:0 0 10px;">' . ($isEn ? 'Hello ' : 'Hallo ') . $safeName . ',</p>'
    . '<p style="margin:0 0 16px;">' . ($isEn ? 'here is your current overview:' : 'hier ist dein aktueller Überblick:') . '</p>'
    . '<div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:16px;">'
    . '<span style="background:#e8f0fe;color:#0b57d0;border-radius:999px;padding:6px 10px;font-size:13px;">' . ($isEn ? 'Open delegations' : 'Offene Delegationen') . ': <strong>' . $delegations . '</strong></span>'
    . '<span style="background:#eefbf2;color:#1e8e3e;border-radius:999px;padding:6px 10px;font-size:13px;">' . ($isEn ? 'Open teacher entries' : 'Offene Lehrkrafteingaben') . ': <strong>' . $open . ' / ' . $total . '</strong></span>'
    . '</div>'
    . '<h3 style="margin:16px 0 8px;font-size:16px;">' . ($isEn ? 'By class' : 'Nach Klasse') . '</h3>'
    . '<table style="width:100%;border-collapse:collapse;font-size:14px;"><thead><tr><th style="text-align:left;padding:8px;border-bottom:2px solid #e5e7eb;">' . ($isEn ? 'Class' : 'Klasse') . '</th><th style="text-align:right;padding:8px;border-bottom:2px solid #e5e7eb;">' . ($isEn ? 'Open delegations' : 'Delegationen offen') . '</th><th style="text-align:right;padding:8px;border-bottom:2px solid #e5e7eb;">' . ($isEn ? 'Open teacher entries' : 'Lehrkrafteingaben offen') . '</th></tr></thead><tbody>' . $classRows . '</tbody></table>'
    . '<h3 style="margin:18px 0 8px;font-size:16px;">' . ($isEn ? 'All deadlines' : 'Alle Fristen') . '</h3>'
    . '<table style="width:100%;border-collapse:collapse;font-size:14px;"><thead><tr style="border-bottom:2px solid #e5e7eb;"><th style="text-align:left;padding:8px;border-bottom:2px solid #e5e7eb;">' . ($isEn ? 'Area' : 'Bereich') . '</th><th style="text-align:left;padding:8px;border-bottom:2px solid #e5e7eb;">' . ($isEn ? 'School year · term' : 'Schuljahr · Halbjahr') . '</th><th style="text-align:left;padding:8px;border-bottom:2px solid #e5e7eb;">' . ($isEn ? 'Due date' : 'Fällig am') . '</th></tr></thead><tbody>' . $deadlineRows . '</tbody></table>'
    . '<p style="margin:16px 0 0;color:#6b7280;font-size:12px;">' . ($isEn ? 'This message was generated automatically by LEB Tool.' : 'Diese Nachricht wurde automatisch vom LEB-Tool erzeugt.') . '</p>'
    . '</div></div></div>';
}

function create_password_reset_token(int $userId, int $hoursValid = 1, bool $invalidateOld = true): string {
  $pdo = db();
  if ($invalidateOld) {
    $pdo->prepare("UPDATE password_reset_tokens SET used_at=NOW() WHERE user_id=? AND used_at IS NULL")->execute([$userId]);
  }

  $raw = bin2hex(random_bytes(32));
  $hash = hash('sha256', $raw);
  $expires = (new DateTimeImmutable('now'))->modify("+{$hoursValid} hours")->format('Y-m-d H:i:s');

  $stmt = $pdo->prepare(
    "INSERT INTO password_reset_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)"
  );
  $stmt->execute([$userId, $hash, $expires]);

  return $raw;
}

// --------------------
// Email templates
// --------------------
function build_set_password_email(string $name, string $email, string $link): string {
  $b = brand();
  $org = h($b['org_name'] ?? 'LEG Tool');
  $primary = h($b['primary'] ?? '#0b57d0');

  $safeName = h($name);
  $safeEmail = h($email);
  $safeLink = h($link);
  $title = strtr(t('auth.email.set_password.title'), ['{org}' => $org]);
  $greeting = strtr(t('auth.email.greeting'), ['{name}' => $safeName]);
  $intro = strtr(t('auth.email.set_password.intro'), ['{email}' => $safeEmail]);
  $button = t('auth.email.set_password.button');
  $note = t('auth.email.set_password.note');

  return <<<HTML
  <div style="font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial; line-height:1.4">
    <h2 style="margin:0 0 10px 0;">{$title}</h2>
    <p>{$greeting}</p>
    <p>{$intro}</p>
    <p><a href="{$safeLink}" style="display:inline-block; padding:10px 14px; background:{$primary}; color:#fff; text-decoration:none; border-radius:10px;">{$button}</a></p>
    <p class="muted" style="color:#666;">{$note}</p>
  </div>
HTML;
}

function build_reset_link_email(string $name, string $email, string $link): string {
  $b = brand();
  $org = h($b['org_name'] ?? 'LEG Tool');
  $primary = h($b['primary'] ?? '#0b57d0');

  $safeName = h($name);
  $safeEmail = h($email);
  $safeLink = h($link);
  $title = strtr(t('auth.email.reset.title'), ['{org}' => $org]);
  $greeting = strtr(t('auth.email.greeting'), ['{name}' => $safeName]);
  $intro = strtr(t('auth.email.reset.intro'), ['{email}' => $safeEmail]);
  $button = t('auth.email.reset.button');
  $note = t('auth.email.reset.note');

  return <<<HTML
  <div style="font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial; line-height:1.4">
    <h2 style="margin:0 0 10px 0;">{$title}</h2>
    <p>{$greeting}</p>
    <p>{$intro}</p>
    <p><a href="{$safeLink}" style="display:inline-block; padding:10px 14px; background:{$primary}; color:#fff; text-decoration:none; border-radius:10px;">{$button}</a></p>
    <p style="color:#666;">{$note}</p>
  </div>
HTML;
}
