<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/shared/delegation_notifications.php';

function delegation_notification_assert(bool $condition, string $message): void {
  if ($condition) return;
  fwrite(STDERR, "FAIL: {$message}\n");
  exit(1);
}

$root = dirname(__DIR__);
$entryApi = file_get_contents($root . '/teacher/ajax/entry_api.php');
$delegationsApi = file_get_contents($root . '/teacher/ajax/delegations_api.php');
delegation_notification_assert(is_string($entryApi) && is_string($delegationsApi), 'delegation endpoints must be readable');

delegation_notification_assert(
  delegation_new_user_ids([2, 3], [2, 3]) === [],
  'saving an unchanged delegation must not create duplicate assignment emails'
);
delegation_notification_assert(
  delegation_new_user_ids([2], [2, 3, 3]) === [3],
  'only newly assigned users must receive an assignment email'
);
delegation_notification_assert(
  delegation_status_became_done('open', 'done'),
  'the open-to-done transition must trigger a completion email'
);
delegation_notification_assert(
  !delegation_status_became_done('done', 'done') && !delegation_status_became_done('open', 'open'),
  'unchanged delegation states must not trigger completion emails'
);
delegation_notification_assert(
  delegation_notification_recipient_count([
    ['user_id' => 2],
    ['user_id' => 2],
    ['user_id' => 3],
    ['user_id' => 0],
  ]) === 2,
  'mail feedback must count distinct valid recipients'
);

$recipientPdo = new PDO('sqlite::memory:');
$recipientPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$recipientPdo->exec(
  "CREATE TABLE users (
    id INTEGER PRIMARY KEY,
    email TEXT NOT NULL,
    display_name TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    deleted_at TEXT DEFAULT NULL
  )"
);
$recipientPdo->exec(
  "CREATE TABLE teacher_notification_preferences (
    user_id INTEGER PRIMARY KEY,
    notification_lang TEXT NOT NULL DEFAULT 'de'
  )"
);
$recipientPdo->exec("INSERT INTO users (id,email,display_name) VALUES (7,'ada@example.test','Ada')");
$recipientPdo->exec("INSERT INTO teacher_notification_preferences (user_id,notification_lang) VALUES (7,'en')");
$recipient = delegation_notification_recipient($recipientPdo, 7);
delegation_notification_assert(
  is_array($recipient)
    && ($recipient['email'] ?? '') === 'ada@example.test'
    && ($recipient['lang'] ?? '') === 'en',
  'recipient lookup must work with the real users schema and honor notification language'
);
$recipientPdo->exec("INSERT INTO users (id,email,display_name) VALUES (8,'grace@example.test','Grace')");
$recipientWithoutPreference = delegation_notification_recipient($recipientPdo, 8);
delegation_notification_assert(
  is_array($recipientWithoutPreference) && ($recipientWithoutPreference['lang'] ?? '') === 'de',
  'recipient lookup must default to German when no notification preference exists'
);

$assignmentHtml = build_delegation_assignment_email('Ada', [[
  'group_label' => 'Deutsch',
  'class_label' => '1a',
  'school_year' => '2026/27',
  'period_label' => '1. Halbjahr',
  'note' => 'Bitte bis Freitag.',
]], 'https://leb.example/teacher/delegations.php', 'de');
delegation_notification_assert(
  str_contains($assignmentHtml, 'Neue Delegation')
    && str_contains($assignmentHtml, 'Deutsch')
    && str_contains($assignmentHtml, '1a')
    && str_contains($assignmentHtml, 'Bitte bis Freitag.'),
  'assignment email must contain the delegated area and its context'
);

$completionHtml = build_delegation_completion_email('Grace', [
  'group_label' => 'Mathematik',
  'class_label' => '2b',
  'school_year' => '2026/27',
  'period_label' => '2nd semester',
  'delegate_name' => 'Ada',
  'note' => 'Ready for review.',
], 'https://leb.example/teacher/delegations.php', 'en');
delegation_notification_assert(
  str_contains($completionHtml, 'Delegation completed')
    && str_contains($completionHtml, 'Completed by: Ada')
    && str_contains($completionHtml, 'Ready for review.'),
  'completion email must identify the delegate and include their note'
);

$reopenHtml = build_delegation_reopen_request_email('Grace', [
  'group_label' => 'Deutsch',
  'class_label' => '2b',
  'school_year' => '2026/27',
  'period_label' => '2. Halbjahr',
  'delegate_name' => 'Ada',
  'note' => 'Bitte für eine Korrektur erneut öffnen.',
], 'https://leb.example/delegation_reopen_approve.php?delegation_id=12#token=secret', 'de');
delegation_notification_assert(
  str_contains($reopenHtml, 'Delegation erneut freigeben')
    && str_contains($reopenHtml, 'Beantragt von: Ada')
    && str_contains($reopenHtml, 'Jetzt wieder freigeben')
    && str_contains($reopenHtml, 'Bitte für eine Korrektur erneut öffnen.'),
  'reopen request email must identify the delegate, include the comment, and offer direct approval'
);

foreach ([$entryApi, $delegationsApi] as $source) {
  delegation_notification_assert(
    str_contains($source, 'notify_delegation_assignments')
      && str_contains($source, 'notify_delegation_completion')
      && str_contains($source, 'delegation_status_became_done'),
    'every delegation endpoint must send assignment and completion notifications without duplicates'
  );
  delegation_notification_assert(
    str_contains($source, 'mail_notification'),
    'every delegation endpoint must report whether the mail transport accepted the notifications'
  );
}

$bootstrap = file_get_contents($root . '/bootstrap.php');
delegation_notification_assert(
  is_string($bootstrap) && substr_count($bootstrap, '$sent = mail(') >= 2,
  'mail delivery must retry without custom transport parameters after an explicit transport rejection'
);
delegation_notification_assert(
  str_contains($delegationsApi, "\$action === 'request_reopen'")
    && str_contains($delegationsApi, 'notify_delegation_reopen_request'),
  'the delegation inbox endpoint must notify the delegator about every reopening request'
);

fwrite(STDOUT, "delegation_notification_test: OK\n");
