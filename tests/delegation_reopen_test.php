<?php
declare(strict_types=1);

function delegation_reopen_assert(bool $condition, string $message): void {
  if ($condition) return;
  fwrite(STDERR, "delegation_reopen_test: {$message}\n");
  exit(1);
}

$root = dirname(__DIR__);
$sources = [];
foreach ([
  'bootstrap' => 'bootstrap.php',
  'install' => 'install.php',
  'page' => 'teacher/delegations.php',
  'api' => 'teacher/ajax/delegations_api.php',
  'entry_api' => 'teacher/ajax/entry_api.php',
  'entry' => 'teacher/entry.php',
  'pdf_entry' => 'teacher/pdf_entry.php',
  'template_file' => 'template_file.php',
  'approval' => 'delegation_reopen_approve.php',
  'notifications' => 'shared/delegation_notifications.php',
  'handbook' => 'docs/leb_tool_benutzerhandbuch.tex',
] as $key => $path) {
  $sources[$key] = file_get_contents($root . '/' . $path);
  delegation_reopen_assert(is_string($sources[$key]), "could not read {$path}");
}

foreach (['reopen_requested_at', 'reopen_requested_by_user_id', 'reopen_reviewer_user_id', 'reopen_token_hash', 'reopen_token_expires_at'] as $column) {
  delegation_reopen_assert(
    str_contains($sources['install'], $column) && str_contains($sources['bootstrap'], $column),
    "fresh installs and upgrades must provide {$column}"
  );
}

delegation_reopen_assert(
  str_contains($sources['page'], 'mineDone')
    && substr_count($sources['page'], 'disabled title="${esc(doneActionDisabled)}"') === 2
    && str_contains($sources['page'], 'completedViewUrl')
    && str_contains($sources['page'], 'viewCompleted')
    && str_contains($sources['page'], "api('request_reopen'")
    && str_contains($sources['page'], 'my_reopen_requested'),
  'completed incoming delegations must stay visible with disabled work buttons and a reopening request action'
);

delegation_reopen_assert(
  str_contains($sources['bootstrap'], 'function user_can_view_completed_delegation')
    && str_contains($sources['bootstrap'], "d.status='done'")
    && str_contains($sources['entry'], 'COMPLETED_DELEGATION_VIEW')
    && str_contains($sources['entry'], "t('teacher.entry.heading_completed_delegation'")
    && str_contains($sources['entry'], 'read_only: 1')
    && str_contains($sources['entry'], 'can_edit: 0')
    && str_contains($sources['entry_api'], '!$completedDelegationView && can_user_edit_field_in_view')
    && str_contains($sources['entry_api'], "['load', 'load_pdf', 'snippets_list']")
    && substr_count($sources['entry_api'], 'delegated_users_for_field_meta($pdo, $classId, $schoolYear, $periodLabel, $meta, true)') >= 2,
  'completed delegates must have a scope-bound read-only viewer without recovering write access'
);

delegation_reopen_assert(
  str_contains($sources['entry'], "url.searchParams.set('read_only', '1')")
    && str_contains($sources['pdf_entry'], 'COMPLETED_DELEGATION_VIEW')
    && str_contains($sources['pdf_entry'], 'completed_delegation_scope')
    && str_contains($sources['pdf_entry'], 'toggleDelegationOtherFields')
    && str_contains($sources['entry_api'], "'completed_delegation_view' =>")
    && str_contains($sources['entry_api'], "\$templateFileParams['read_only'] = 1")
    && str_contains($sources['entry_api'], "\$templateFileParams['group_key']")
    && str_contains($sources['template_file'], 'user_can_view_completed_delegation')
    && str_contains($sources['template_file'], "\$_GET['read_only']"),
  'the completed read-only context and its other-fields toggle must also work in the PDF form view'
);

delegation_reopen_assert(
  str_contains($sources['api'], "\$action === 'request_reopen'")
    && str_contains($sources['api'], "WHERE id=? AND user_id=? AND status='done'")
    && str_contains($sources['api'], "=== 'done' && \$status === 'open'")
    && str_contains($sources['api'], 'notify_delegation_reopen_request'),
  'a delegate must be able to edit the comment and request reopening without directly restoring write access'
);

delegation_reopen_assert(
  str_contains($sources['approval'], "hash('sha256', \$rawToken)")
    && str_contains($sources['approval'], "SET status='open'")
    && str_contains($sources['approval'], 'reopen_token_hash=NULL')
    && str_contains($sources['approval'], 'user_class_assignments'),
  'the emailed one-click link must use a hashed one-time token and verify the reviewer before reopening'
);

delegation_reopen_assert(
  str_contains($sources['notifications'], "#token=' . rawurlencode(\$rawToken)")
    && str_contains($sources['notifications'], 'Jetzt wieder freigeben')
    && str_contains($sources['entry'], 'window.location.assign(delegationsInboxUrl)'),
  'status completion must notify the delegator and return the delegate to the safe overview without a follow-up 403'
);

delegation_reopen_assert(
  str_contains($sources['handbook'], '\\enquote{Wiederöffnung beantragen}')
    && str_contains($sources['handbook'], 'Ein-Klick-Schaltfläche')
    && str_contains($sources['handbook'], '\\enquote{Ansehen}'),
  'the handbook must document the completed and reopening workflow'
);

fwrite(STDOUT, "delegation_reopen_test: OK\n");
