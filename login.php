<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$err = ((string)($_GET['csrf_expired'] ?? '') === '1')
  ? t('auth.login.csrf_expired', 'Die Sicherheitsprüfung ist abgelaufen. Bitte melde dich erneut an.')
  : '';
$email = $_POST['email'] ?? '';
$pass  = $_POST['password'] ?? '';
$nextRaw = (string)($_GET['next'] ?? $_POST['next'] ?? '');
$needAdmin = ((string)($_GET['need_admin'] ?? '') === '1');
$requestedRoleRaw = (string)($_GET['role'] ?? $_POST['role'] ?? '');
$requestedRole = in_array($requestedRoleRaw, ['admin', 'teacher'], true) ? $requestedRoleRaw : '';

$next = safe_login_next_path($nextRaw);
$nextPath = rawurldecode((string)parse_url($next, PHP_URL_PATH));
$basePath = rtrim(rawurldecode(APP_BASE_URL), '/');
$relativeNextPath = substr($nextPath, strlen($basePath));
$adminTarget = $needAdmin || preg_match('~^/(?:[/.]*/)*admin(?:/|$)~i', $relativeNextPath) === 1;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  try {
    csrf_verify();
    $pdo = db();
    $stmt = $pdo->prepare("SELECT id, email, password_hash, display_name, role, is_active, deleted_at FROM users WHERE email=? LIMIT 1");
    $stmt->execute([trim((string)$email)]);
    $u = $stmt->fetch();

    if (!$u || $u['deleted_at'] !== null || (int)$u['is_active'] !== 1) {
      $err = t('auth.login.failed');
    } else {
      $cfg = app_config();
      $pepper = $cfg['app']['password_pepper'] ?? '';
      if ($pepper === '') throw new RuntimeException(t('auth.login.pepper_missing'));

      $hash = (string)($u['password_hash'] ?? '');
      if ($hash === '' || !password_verify((string)$pass . $pepper, $hash)) {
        $err = t('auth.login.failed');
      } else {
        session_regenerate_id(true);
        $actualRole = (string)($u['role'] ?? '');
        $activeRole = $actualRole === 'admin' && $requestedRole !== '' ? $requestedRole : $actualRole;
        $_SESSION['user'] = [
          'id' => (int)$u['id'],
          'email' => $u['email'],
          'display_name' => $u['display_name'],
          'role' => $activeRole,
          'actual_role' => $actualRole,
        ];
        audit('login', (int)$u['id']);
        if (($adminTarget && $activeRole !== 'admin') || ($requestedRole !== '' && $actualRole !== 'admin')) {
          $next = '';
        }
        if ($next !== '') {
          header('Location: ' . $next);
          exit;
        }
        if ($actualRole === 'admin') {
          if ($requestedRole === 'admin') redirect('admin/index.php');
          if ($requestedRole === 'teacher') redirect('teacher/index.php');
          redirect('role_select.php');
        }
        redirect('teacher/index.php');
      }
    }
  } catch (Throwable $e) {
    $msg = $e->getMessage();
    if (str_contains(strtolower($msg), 'csrf') || str_contains(strtolower($msg), 'token')) {
      unset($_SESSION['csrf_token']);
      csrf_token();
      $err = t('auth.login.csrf_expired', 'Die Sicherheitsprüfung ist abgelaufen. Bitte melde dich erneut an.');
    } else {
      $err = t('auth.error_prefix', 'Fehler: ') . $msg;
    }
  }
}

$b = brand();
$org = $b['org_name'] ?? 'LEG Tool';
$logo = $b['logo_path'] ?? '';
?>
<!doctype html>
<html lang="<?=h(ui_lang())?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?=h($org)?> – <?=h(t('auth.login.title'))?></title>
  <?php render_favicons(); ?>
  <link rel="stylesheet" href="<?=h(url('assets/app.css'))?>">
  <style>:root{--primary:<?=h($b['primary'] ?? '#0b57d0')?>;--secondary:<?=h($b['secondary'] ?? '#111111')?>;}</style>
</head>
<body class="page">
  <div class="topbar">
    <div class="brand">
      <?php if ($logo): ?><img src="<?=h(url($logo))?>" alt="<?=h($org)?>"><?php endif; ?>
      <div>
        <div class="brand-title"><?=h($org)?></div>
        <div class="brand-subtitle"><?=h(t('auth.login.brand_subtitle'))?></div>
      </div>
    </div>
  </div>

  <div class="container">
    <div class="card">
      <h1><?=h(t('auth.login.heading'))?></h1>

      <?php if ($err): ?>
        <div class="alert danger"><strong><?=h($err)?></strong></div>
      <?php endif; ?>
      <?php if ($needAdmin): ?>
        <div class="alert danger"><strong><?=h(ui_lang() === 'en'
          ? 'This page requires admin access. Teachers will continue to the teacher dashboard.'
          : 'Diese Seite erfordert Adminrechte. Lehrkräfte gelangen nach der Anmeldung zur Lehrkraftübersicht.')?></strong></div>
      <?php endif; ?>

      <form id="loginForm" method="post" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
        <input type="hidden" name="next" value="<?=h($next)?>">
        <?php if ($requestedRole !== ''): ?><input type="hidden" name="role" value="<?=h($requestedRole)?>"><?php endif; ?>
        <label><?=h(t('auth.login.email_label'))?></label>
        <input name="email" type="email" value="<?=h((string)$email)?>" required>

        <label><?=h(t('auth.login.password_label'))?></label>
        <input name="password" type="password" required>

        <div class="actions">
            <button class="btn primary" type="submit"><?=h(t('auth.login.submit'))?></button>
          <a class="btn secondary" href="<?=h(url('forgot_password.php'))?>"><?=h(t('auth.login.forgot'))?></a>
        </div>
        <div class="alt-login">
          <a href="<?=h(url('student/login.php'))?>"><?=h(t('auth.login.student'))?></a>
        </div>
      </form>
    </div>

    <p class="muted">© <?=h($org)?> · <?=h(date('Y'))?></p>
  </div>
<?php render_history_replace_state_script(); ?>
</body>
</html>
