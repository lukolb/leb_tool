<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

$pdo = db();
$delegationId = max(0, (int)($_REQUEST['delegation_id'] ?? 0));
$message = '';
$success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  try {
    $rawToken = trim((string)($_POST['token'] ?? ''));
    if ($delegationId <= 0 || !preg_match('/^[a-f0-9]{64}$/i', $rawToken)) {
      throw new RuntimeException(t('delegation.reopen_approval.invalid', 'Der Freigabelink ist ungültig oder unvollständig.'));
    }
    $reopenColumnsAvailable = true;
    foreach (['reopen_requested_at', 'reopen_requested_by_user_id', 'reopen_reviewer_user_id', 'reopen_token_hash', 'reopen_token_expires_at'] as $reopenColumn) {
      if (!db_has_column($pdo, 'class_group_delegations', $reopenColumn)) $reopenColumnsAvailable = false;
    }
    if (!$reopenColumnsAvailable) {
      throw new RuntimeException(t('delegation.reopen_approval.unavailable', 'Die Wiederöffnungsfunktion ist in dieser Installation noch nicht verfügbar.'));
    }

    $pdo->beginTransaction();
    $st = $pdo->prepare(
      "SELECT d.id, d.class_id, d.group_key, d.user_id AS delegate_user_id, d.status,
              d.reopen_reviewer_user_id, d.reopen_requested_at,
              reviewer.role, reviewer.is_active, reviewer.deleted_at
       FROM class_group_delegations d
       INNER JOIN users reviewer ON reviewer.id=d.reopen_reviewer_user_id
       WHERE d.id=?
         AND d.reopen_token_hash=?
         AND d.reopen_requested_at IS NOT NULL
         AND d.reopen_token_expires_at>=NOW()
       LIMIT 1 FOR UPDATE"
    );
    $st->execute([$delegationId, hash('sha256', $rawToken)]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || (int)($row['is_active'] ?? 0) !== 1 || $row['deleted_at'] !== null) {
      throw new RuntimeException(t('delegation.reopen_approval.expired', 'Dieser Freigabelink ist abgelaufen oder wurde bereits verwendet.'));
    }
    if ((string)($row['status'] ?? '') !== 'done') {
      throw new RuntimeException(t('delegation.reopen_approval.decided', 'Diese Delegation ist bereits wieder geöffnet oder wurde geändert.'));
    }

    $reviewerId = (int)($row['reopen_reviewer_user_id'] ?? 0);
    $classId = (int)($row['class_id'] ?? 0);
    $authorized = (string)($row['role'] ?? '') === 'admin';
    if (!$authorized) {
      $stOwner = $pdo->prepare("SELECT 1 FROM user_class_assignments WHERE user_id=? AND class_id=? LIMIT 1");
      $stOwner->execute([$reviewerId, $classId]);
      $authorized = (bool)$stOwner->fetchColumn();
    }
    if (!$authorized) {
      throw new RuntimeException(t('session.forbidden.message', 'Keine Berechtigung.'));
    }

    $up = $pdo->prepare(
      "UPDATE class_group_delegations
       SET status='open',
           reopen_requested_at=NULL,
           reopen_requested_by_user_id=NULL,
           reopen_reviewer_user_id=NULL,
           reopen_token_hash=NULL,
           reopen_token_expires_at=NULL,
           updated_by_user_id=?,
           updated_at=NOW()
       WHERE id=? AND status='done' AND reopen_token_hash=?"
    );
    $up->execute([$reviewerId, $delegationId, hash('sha256', $rawToken)]);
    if ($up->rowCount() !== 1) {
      throw new RuntimeException(t('delegation.reopen_approval.expired', 'Dieser Freigabelink ist abgelaufen oder wurde bereits verwendet.'));
    }

    $pdo->commit();
    audit('delegation_reopen_approve_email', $reviewerId, [
      'delegation_id' => $delegationId,
      'delegate_user_id' => (int)($row['delegate_user_id'] ?? 0),
      'class_id' => $classId,
      'group_key' => (string)($row['group_key'] ?? ''),
    ]);
    $success = true;
    $message = t('delegation.reopen_approval.success', 'Die Delegation wurde wieder geöffnet und kann erneut bearbeitet werden.');
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $message = $e->getMessage();
  }
}
?>
<!doctype html>
<html lang="<?=h(ui_lang())?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title><?=h(t('delegation.reopen_approval.title', 'Delegation erneut freigeben'))?></title>
  <?php render_favicons(); ?>
  <link rel="stylesheet" href="<?=h(url('assets/app.css'))?>">
</head>
<body class="page">
  <main class="card" style="max-width:680px;margin:48px auto;">
    <h1><?=h(t('delegation.reopen_approval.title', 'Delegation erneut freigeben'))?></h1>
    <?php if ($_SERVER['REQUEST_METHOD'] === 'POST'): ?>
      <div class="alert <?=$success ? 'success' : 'danger'?>"><?=h($message)?></div>
      <?php if ($success): ?>
        <p><a class="btn primary" href="<?=h(url('teacher/delegations.php'))?>"><?=h(t('delegation.reopen_approval.open_delegations', 'Delegationen öffnen'))?></a></p>
      <?php endif; ?>
    <?php else: ?>
      <div class="alert" id="approvalStatus"><?=h(t('delegation.reopen_approval.processing', 'Die Freigabe wird sicher verarbeitet…'))?></div>
      <form id="approvalForm" method="post">
        <input type="hidden" name="delegation_id" value="<?=h((string)$delegationId)?>">
        <input type="hidden" id="approvalToken" name="token" value="">
      </form>
      <noscript><div class="alert danger"><?=h(t('delegation.reopen_approval.javascript', 'Bitte aktiviere JavaScript, um den Ein-Klick-Link zu verwenden.'))?></div></noscript>
      <script>
        const token = new URLSearchParams(window.location.hash.slice(1)).get('token') || '';
        if (/^[a-f0-9]{64}$/i.test(token)) {
          document.getElementById('approvalToken').value = token;
          history.replaceState(null, document.title, location.pathname + location.search);
          document.getElementById('approvalForm').submit();
        } else {
          document.getElementById('approvalStatus').className = 'alert danger';
          document.getElementById('approvalStatus').textContent = <?=json_encode(t('delegation.reopen_approval.invalid', 'Der Freigabelink ist ungültig oder unvollständig.'))?>;
        }
      </script>
    <?php endif; ?>
  </main>
</body>
</html>
