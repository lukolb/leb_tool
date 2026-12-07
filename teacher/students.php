<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/_layout.php';
require_once __DIR__ . '/../shared/group_keys.php';
require_once __DIR__ . '/../shared/student_list_reconciliation.php';
require_teacher();

$pdo = db();
$u = current_user();
$userId = (int)($u['id'] ?? 0);
$cfg = app_config();
$teacherAllowAbsenceEdit = (bool)(($cfg['teacher']['allow_absence_edit'] ?? false));

$toClassesUrl = get_role() == "admin" ? 'admin/classes.php' : 'teacher/classes.php';

const AI_ICON = '<svg class="ai-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M9 3l1.4 4.2L14.6 9 10.4 10.8 9 15l-1.4-4.2L3 9l4.6-1.8L9 3zm8-1l1.05 3.15L21.2 6.2 18.05 7.25 17 10.4 15.95 7.25 12.8 6.2l3.15-1.05L17 2zm-2 10l.9 2.7L18.6 16l-2.7.9L15 19.6l-.9-2.7L11.4 16l2.7-.9.9-2.7z"></path></svg>';

function student_custom_field_label(array $field): string {
  $labelEn = trim((string)($field['label_en'] ?? ''));
  if (ui_lang() === 'en' && $labelEn !== '') return $labelEn;
  return (string)($field['label'] ?? '');
}

function student_child_item_label(array $field, string $lang): string {
  $labelEn = trim((string)($field['label_en'] ?? ''));
  if ($lang === 'en' && $labelEn !== '') return $labelEn;
  $label = trim((string)($field['label'] ?? ''));
  if ($label !== '') return $label;
  $fallback = trim((string)($field['field_name'] ?? ''));
  return $fallback !== '' ? $fallback : ('#' . (int)($field['id'] ?? 0));
}

function requested_student_canonical_map(PDO $pdo, array $studentIds): array {
  $studentIds = array_values(array_unique(array_filter(array_map('intval', $studentIds), fn($x)=>$x>0)));
  if (!$studentIds) return [];
  $in = implode(',', array_fill(0, count($studentIds), '?'));
  $st = $pdo->prepare(
    "SELECT id, COALESCE(NULLIF(master_student_id, 0), id) AS canonical_student_id
     FROM students
     WHERE id IN ($in)"
  );
  $st->execute($studentIds);
  $map = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $requestedId = (int)($row['id'] ?? 0);
    $canonicalId = (int)($row['canonical_student_id'] ?? 0);
    if ($requestedId > 0 && $canonicalId > 0) $map[$requestedId] = $canonicalId;
  }
  return $map;
}

function meta_read(?string $json): array {
  if (!$json) return [];
  $a = json_decode($json, true);
  return is_array($a) ? $a : [];
}

function group_parts_from_meta(array $meta): array {
  return app_group_parts_from_meta($meta);
}

function group_key_from_meta(array $meta): string {
  return app_group_key_from_meta($meta);
}

function group_key_aliases_from_meta(array $meta): array {
  return app_group_key_aliases_from_meta($meta);
}

function group_title_override_lang(string $groupKey, string $lang): string {
  $cfg = app_config();
  $bucket = ($lang === 'en') ? 'group_titles_en' : 'group_titles';
  $map = $cfg['student'][$bucket] ?? [];
  if (!is_array($map)) return $groupKey;
  $t = $map[$groupKey] ?? null;
  $t = is_string($t) ? trim($t) : '';
  return $t !== '' ? $t : $groupKey;
}

function group_title_from_meta(array $meta, string $groupKey, string $lang): string {
  if ($lang === 'en') {
    $t = (string)($meta['group_title_en'] ?? '');
    $t = trim($t);
    if ($t !== '') return $t;
  }
  return group_title_override_lang($groupKey, $lang);
}

function student_field_group_meta(array $field): array {
  $meta = meta_read($field['meta_json'] ?? null);
  foreach ([
    'group_label' => 'group',
    'group_label_en' => 'group_title_en',
    'subgroup_label' => 'subgroup',
    'subgroup_label_en' => 'subgroup_title_en',
  ] as $column => $metaKey) {
    $value = trim((string)($field[$column] ?? ''));
    if ($value !== '' && trim((string)($meta[$metaKey] ?? '')) === '') $meta[$metaKey] = $value;
  }
  return $meta;
}

function delegate_child_scope_title(array $meta, string $scopeKey, string $lang): string {
  $parts = app_group_scope_parts_from_key($scopeKey);
  $groupKey = (string)($parts['group'] ?? '');
  $subgroupKey = (string)($parts['subgroup'] ?? '');
  $metaParts = app_group_parts_from_meta($meta);
  $groupTitle = group_title_from_meta($meta, (string)$metaParts['group'], $lang);
  if ($groupTitle === '') $groupTitle = $groupKey;
  if ($subgroupKey === '') return $groupTitle;

  $subgroupTitle = $subgroupKey;
  if ($lang === 'en') {
    $candidate = app_group_meta_first_string($meta, ['subgroup_title_en', 'subcategory_en', 'subgroup_label_en']);
    if ($candidate === '') $candidate = app_group_meta_rcff_first_string($meta, ['subcategory_en']);
    if ($candidate !== '') $subgroupTitle = $candidate;
  } elseif ((string)$metaParts['subgroup'] !== '') {
    $subgroupTitle = (string)$metaParts['subgroup'];
  }
  return $groupTitle . ' › ' . $subgroupTitle;
}

function load_delegate_child_scopes(PDO $pdo, int $userId, int $classId, int $templateId, string $schoolYear, string $periodLabel, string $lang): array {
  if ($userId <= 0 || $classId <= 0 || $templateId <= 0 || $schoolYear === '') return [];
  $periodLabel = normalize_class_period_label($periodLabel);

  $stDelegations = $pdo->prepare(
    "SELECT group_key, user_id, status
     FROM class_group_delegations
     WHERE class_id=? AND school_year=? AND period_label=?"
  );
  $stDelegations->execute([$classId, $schoolYear, $periodLabel]);
  $delegations = [];
  foreach ($stDelegations->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $key = trim((string)($row['group_key'] ?? ''));
    $uid = (int)($row['user_id'] ?? 0);
    if ($key === '' || $uid <= 0) continue;
    if (!isset($delegations[$key])) $delegations[$key] = [];
    $delegations[$key][$uid] = (string)($row['status'] ?? 'open');
  }
  if (!$delegations) return [];

  $select = 'id, field_name, label, label_en, meta_json';
  foreach (['group_label', 'group_label_en', 'subgroup_label', 'subgroup_label_en'] as $column) {
    if (db_has_column($pdo, 'template_fields', $column)) $select .= ', ' . $column;
  }
  $stFields = $pdo->prepare(
    "SELECT $select
     FROM template_fields
     WHERE template_id=? AND can_child_edit=1
     ORDER BY sort_order ASC, id ASC"
  );
  $stFields->execute([$templateId]);

  $scopes = [];
  foreach ($stFields->fetchAll(PDO::FETCH_ASSOC) as $field) {
    $fieldId = (int)($field['id'] ?? 0);
    if ($fieldId <= 0) continue;
    $meta = student_field_group_meta($field);
    $matchedKey = '';
    $matchedUsers = [];
    foreach (app_delegation_key_aliases_from_meta($meta) as $candidate) {
      if (!array_key_exists($candidate, $delegations)) continue;
      $matchedKey = (string)$candidate;
      $matchedUsers = (array)$delegations[$candidate];
      break;
    }
    if ($matchedKey === '' || (($matchedUsers[$userId] ?? '') !== 'open')) continue;
    $scopeKey = app_group_scope_key_from_meta($meta);

    if (!isset($scopes[$scopeKey])) {
      $scopes[$scopeKey] = [
        'key' => $scopeKey,
        'scope_key' => $scopeKey,
        'delegation_key' => $matchedKey,
        'title' => delegate_child_scope_title($meta, $scopeKey, $lang),
        'aliases' => app_group_key_aliases_from_label($scopeKey),
        'field_ids' => [],
        'items' => [],
      ];
    }
    $scopes[$scopeKey]['field_ids'][] = $fieldId;
    $scopes[$scopeKey]['items'][] = [
      'id' => $fieldId,
      'label' => student_child_item_label($field, $lang),
      'scope_key' => $scopeKey,
      'scope_title' => (string)$scopes[$scopeKey]['title'],
    ];
  }

  foreach ($scopes as &$scope) {
    $scope['field_ids'] = array_values(array_unique(array_map('intval', $scope['field_ids'] ?? [])));
  }
  unset($scope);
  return $scopes;
}

function load_child_groups_for_template(PDO $pdo, int $templateId, string $lang): array {
  if ($templateId <= 0) return [];
  $select = 'id, field_name, label, label_en, meta_json';
  foreach (['group_label', 'group_label_en', 'subgroup_label', 'subgroup_label_en'] as $column) {
    if (db_has_column($pdo, 'template_fields', $column)) $select .= ', ' . $column;
  }
  $st = $pdo->prepare(
    "SELECT $select
     FROM template_fields
     WHERE template_id=? AND can_child_edit=1
     ORDER BY sort_order ASC, id ASC"
  );
  $st->execute([$templateId]);
  $groups = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $fid = (int)($r['id'] ?? 0);
    if ($fid <= 0) continue;
    $meta = meta_read($r['meta_json'] ?? null);
    foreach ([
      'group_label' => 'group',
      'group_label_en' => 'group_title_en',
      'subgroup_label' => 'subgroup',
      'subgroup_label_en' => 'subgroup_title_en',
    ] as $column => $metaKey) {
      $v = trim((string)($r[$column] ?? ''));
      if ($v !== '' && trim((string)($meta[$metaKey] ?? '')) === '') $meta[$metaKey] = $v;
    }
    $scopeKey = app_group_scope_key_from_meta($meta);
    $scopeTitle = delegate_child_scope_title($meta, $scopeKey, $lang);
    $scopeAliases = app_group_key_aliases_from_label($scopeKey);
    if (!isset($groups[$scopeKey])) {
      $groups[$scopeKey] = ['key' => $scopeKey, 'scope_key' => $scopeKey, 'title' => $scopeTitle, 'aliases' => $scopeAliases, 'field_ids' => [], 'items' => []];
    } else {
      $groups[$scopeKey]['title'] = $scopeTitle;
      $groups[$scopeKey]['aliases'] = array_values(array_unique(array_merge($groups[$scopeKey]['aliases'] ?? [], $scopeAliases)));
    }
    $groups[$scopeKey]['field_ids'][] = $fid;
    $groups[$scopeKey]['items'][] = [
      'id' => $fid,
      'label' => student_child_item_label($r, $lang),
      'scope_key' => $scopeKey,
      'scope_title' => $scopeTitle,
    ];
  }
  return $groups;
}

function student_progress_base_field_key(string $fieldName): string {
  $key = strtolower(trim($fieldName));
  $key = preg_replace('/\s+/', ' ', $key) ?? $key;
  $key = preg_replace('/[-_](s|t)$/i', '', trim($key)) ?? $key;
  return trim($key);
}

function student_progress_option_list_id(array $meta): int {
  $listId = $meta['option_list_template_id'] ?? null;
  return ($listId === null || $listId === '') ? 0 : (int)$listId;
}

/**
 * Return the child fields that are unavailable for each report because the
 * paired teacher field currently uses an option such as "n/a" with
 * meta.lock_child enabled. The student wizard applies the same rule.
 *
 * @return array<string,array<int,bool>> report id => child field ids
 */
function load_student_progress_locked_child_fields(PDO $pdo, int $templateId, array $reportIds, array $childFieldIds): array {
  $reportIds = array_values(array_unique(array_filter(array_map('intval', $reportIds), fn($id) => $id > 0)));
  $childFieldIds = array_values(array_unique(array_filter(array_map('intval', $childFieldIds), fn($id) => $id > 0)));
  if ($templateId <= 0 || !$reportIds || !$childFieldIds) return [];

  $st = $pdo->prepare(
    "SELECT id, field_name, field_type, can_child_edit, can_teacher_edit, meta_json
     FROM template_fields
     WHERE template_id=?"
  );
  $st->execute([$templateId]);

  $teacherByBase = [];
  $childById = [];
  $teacherFieldIds = [];
  $optionListIds = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $field) {
    $fieldId = (int)($field['id'] ?? 0);
    $baseKey = student_progress_base_field_key((string)($field['field_name'] ?? ''));
    if ($fieldId <= 0 || $baseKey === '') continue;
    if ((int)($field['can_child_edit'] ?? 0) === 1 && in_array($fieldId, $childFieldIds, true)) {
      $childById[$fieldId] = $baseKey;
    }
    if ((int)($field['can_teacher_edit'] ?? 0) !== 1 || isset($teacherByBase[$baseKey])) continue;
    $teacherByBase[$baseKey] = $field;
    $teacherFieldIds[] = $fieldId;
    if (in_array((string)($field['field_type'] ?? ''), ['radio', 'select', 'grade'], true)) {
      $listId = student_progress_option_list_id(meta_read($field['meta_json'] ?? null));
      if ($listId > 0) $optionListIds[] = $listId;
    }
  }
  if (!$teacherFieldIds || !$teacherByBase || !$childById || !$optionListIds) return [];

  $inReports = implode(',', array_fill(0, count($reportIds), '?'));
  $inTeacherFields = implode(',', array_fill(0, count($teacherFieldIds), '?'));
  $valuesSt = $pdo->prepare(
    "SELECT report_instance_id, template_field_id, value_text, value_json
     FROM field_values
     WHERE report_instance_id IN ($inReports)
       AND template_field_id IN ($inTeacherFields)
       AND source='teacher'"
  );
  $valuesSt->execute(array_merge($reportIds, $teacherFieldIds));
  $teacherValues = [];
  foreach ($valuesSt->fetchAll(PDO::FETCH_ASSOC) as $value) {
    $reportId = (string)(int)($value['report_instance_id'] ?? 0);
    $fieldId = (int)($value['template_field_id'] ?? 0);
    if ($reportId === '0' || $fieldId <= 0) continue;
    $teacherValues[$reportId][$fieldId] = [
      'text' => $value['value_text'] !== null ? (string)$value['value_text'] : null,
      'json' => $value['value_json'] !== null ? (string)$value['value_json'] : null,
    ];
  }
  if (!$teacherValues) return [];

  $optionListIds = array_values(array_unique($optionListIds));
  $inLists = implode(',', array_fill(0, count($optionListIds), '?'));
  $optionsSt = $pdo->prepare(
    "SELECT id, list_id, value, meta_json
     FROM option_list_items
     WHERE list_id IN ($inLists)"
  );
  $optionsSt->execute($optionListIds);
  $optionMaps = [];
  foreach ($optionsSt->fetchAll(PDO::FETCH_ASSOC) as $option) {
    $listId = (int)($option['list_id'] ?? 0);
    $optionId = (int)($option['id'] ?? 0);
    if ($listId <= 0 || $optionId <= 0) continue;
    $value = trim((string)($option['value'] ?? ''));
    $locked = !empty(meta_read($option['meta_json'] ?? null)['lock_child']);
    $optionMaps[$listId]['by_id'][$optionId] = $locked;
    if ($value !== '' && !isset($optionMaps[$listId]['by_value'][$value])) {
      $optionMaps[$listId]['by_value'][$value] = $optionId;
    }
  }

  $lockedByReport = [];
  foreach ($teacherValues as $reportId => $reportValues) {
    foreach ($childById as $childFieldId => $baseKey) {
      $teacherField = $teacherByBase[$baseKey] ?? null;
      if (!$teacherField || !in_array((string)($teacherField['field_type'] ?? ''), ['radio', 'select', 'grade'], true)) continue;
      $teacherValue = $reportValues[(int)($teacherField['id'] ?? 0)] ?? null;
      if (!$teacherValue) continue;
      $listId = student_progress_option_list_id(meta_read($teacherField['meta_json'] ?? null));
      if ($listId <= 0 || empty($optionMaps[$listId])) continue;

      $optionId = 0;
      if (!empty($teacherValue['json'])) {
        $decoded = json_decode((string)$teacherValue['json'], true);
        if (is_array($decoded) && isset($decoded['option_item_id'])) $optionId = (int)$decoded['option_item_id'];
      }
      if ($optionId <= 0) {
        $valueText = trim((string)($teacherValue['text'] ?? ''));
        if ($valueText !== '') $optionId = (int)($optionMaps[$listId]['by_value'][$valueText] ?? 0);
      }
      if ($optionId > 0 && !empty($optionMaps[$listId]['by_id'][$optionId])) {
        $lockedByReport[$reportId][$childFieldId] = true;
      }
    }
  }
  return $lockedByReport;
}

function load_child_group_unlocks(PDO $pdo, int $classId, string $schoolYear, string $periodLabel): array {
  if ($classId <= 0 || $schoolYear === '') return ['active' => false, 'map' => []];
  $st = $pdo->prepare(
    "SELECT group_key, is_unlocked
     FROM class_child_group_unlocks
     WHERE class_id=? AND school_year=? AND period_label=?"
  );
  $st->execute([$classId, $schoolYear, $periodLabel]);
  $rows = $st->fetchAll(PDO::FETCH_ASSOC);
  if (!$rows) return ['active' => false, 'map' => []];
  $map = [];
  foreach ($rows as $r) {
    $gk = trim((string)($r['group_key'] ?? ''));
    if ($gk === '') continue;
    $map[$gk] = ((int)($r['is_unlocked'] ?? 0) === 1);
  }
  return ['active' => true, 'map' => $map];
}

function load_report_instance_map_for_template(PDO $pdo, array $studentIds, int $templateId, string $schoolYear, string $periodLabel): array {
  $studentIds = array_values(array_unique(array_filter(array_map('intval', $studentIds), fn($x)=>$x>0)));
  $periodLabel = normalize_class_period_label($periodLabel);
  if (!$studentIds || $templateId <= 0 || $schoolYear === '') return [];

  $canonicalByRequested = requested_student_canonical_map($pdo, $studentIds);
  if (!$canonicalByRequested) return [];

  $canonicalIds = array_values(array_unique(array_values($canonicalByRequested)));
  $canonicalIn = implode(',', array_fill(0, count($canonicalIds), '?'));
  $sql =
    "SELECT COALESCE(NULLIF(s.master_student_id, 0), s.id) AS canonical_student_id,
            r.student_id AS report_student_id,
            r.id AS report_instance_id
     FROM report_instances r
     INNER JOIN students s ON s.id=r.student_id
     WHERE COALESCE(NULLIF(s.master_student_id, 0), s.id) IN ($canonicalIn)
       AND r.template_id=?
       AND r.school_year=?
       AND r.period_label=?
     ORDER BY r.updated_at DESC, r.id DESC";
  $q = $pdo->prepare($sql);
  $q->execute(array_merge($canonicalIds, [$templateId, $schoolYear, $periodLabel]));

  $reportsByCanonical = [];
  foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $canonicalId = (int)($r['canonical_student_id'] ?? 0);
    if ($canonicalId <= 0) continue;
    if (!isset($reportsByCanonical[$canonicalId])) $reportsByCanonical[$canonicalId] = [];
    $reportsByCanonical[$canonicalId][] = [
      'report_student_id' => (int)($r['report_student_id'] ?? 0),
      'report_instance_id' => (int)($r['report_instance_id'] ?? 0),
    ];
  }
  $map = [];
  foreach ($canonicalByRequested as $requestedId => $canonicalId) {
    $candidates = $reportsByCanonical[$canonicalId] ?? [];
    if (!$candidates) continue;
    $chosen = $candidates[0];
    foreach ($candidates as $candidate) {
      if ((int)$candidate['report_student_id'] === (int)$requestedId) {
        $chosen = $candidate;
        break;
      }
    }
    $map[$requestedId] = (int)$chosen['report_instance_id'];
  }
  return $map;
}

function build_child_group_progress(PDO $pdo, array $groups, array $studentIds, array $reportMap): array {
  if (!$groups || !$studentIds) return [];
  $studentIds = array_values(array_filter(array_map('intval', $studentIds), fn($x)=>$x>0));
  if (!$studentIds) return [];

  $fieldGroupMap = [];
  $fieldIds = [];
  foreach ($groups as $gKey => $gData) {
    foreach (($gData['field_ids'] ?? []) as $fid) {
      $fieldIds[] = (int)$fid;
      $fieldGroupMap[(int)$fid] = $gKey;
    }
  }
  $fieldIds = array_values(array_unique(array_filter($fieldIds, fn($x)=>$x>0)));

  $reportIds = [];
  foreach ($reportMap as $rid) {
    $rid = (int)$rid;
    if ($rid > 0) $reportIds[] = $rid;
  }
  $reportIds = array_values(array_unique($reportIds));

  $filledByReportGroup = [];
  if ($reportIds && $fieldIds) {
    $phR = implode(',', array_fill(0, count($reportIds), '?'));
    $phF = implode(',', array_fill(0, count($fieldIds), '?'));
    $st = $pdo->prepare(
      "SELECT report_instance_id, template_field_id, value_text, value_json
       FROM field_values
       WHERE report_instance_id IN ($phR)
         AND template_field_id IN ($phF)
         AND (source='child' OR updated_by_student_id IS NOT NULL)"
    );
    $st->execute(array_merge($reportIds, $fieldIds));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
      $rid = (int)$r['report_instance_id'];
      $fid = (int)$r['template_field_id'];
      $valTxt = trim((string)($r['value_text'] ?? ''));
      $valJson = trim((string)($r['value_json'] ?? ''));
      if ($valTxt === '' && $valJson === '') continue;
      $gKey = $fieldGroupMap[$fid] ?? '';
      if ($gKey === '') continue;
      if (!isset($filledByReportGroup[$rid])) $filledByReportGroup[$rid] = [];
      $filledByReportGroup[$rid][$gKey] = ($filledByReportGroup[$rid][$gKey] ?? 0) + 1;
    }
  }

  $out = [];
  $studentsTotal = count($studentIds);
  foreach ($groups as $gKey => $gData) {
    $fieldsTotal = count($gData['field_ids'] ?? []);
    $done = 0;
    if ($fieldsTotal > 0) {
      foreach ($studentIds as $sid) {
        $rid = (int)($reportMap[$sid] ?? 0);
        $filled = ($rid > 0 && isset($filledByReportGroup[$rid][$gKey]))
          ? (int)$filledByReportGroup[$rid][$gKey]
          : 0;
        if ($filled >= $fieldsTotal) $done++;
      }
    }
    $out[$gKey] = [
      'students_done' => $done,
      'students_total' => $studentsTotal,
      'fields_total' => $fieldsTotal,
      'students_percent' => $studentsTotal > 0 ? round(($done / $studentsTotal) * 100) : null,
    ];
  }
  return $out;
}

function students_json_out(array $payload, int $status = 200): never {
  http_response_code($status);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
  header('Pragma: no-cache');
  header('Expires: 0');
  echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

function build_student_child_entry_progress(PDO $pdo, array $students, int $templateId, string $schoolYear, string $periodLabel, array $groups, array $groupUnlockInfo): array {
  $studentIds = [];
  $studentNames = [];
  foreach ($students as $s) {
    $sid = (int)($s['id'] ?? 0);
    if ($sid <= 0) continue;
    $studentIds[] = $sid;
    $studentNames[$sid] = trim((string)($s['first_name'] ?? '') . ' ' . (string)($s['last_name'] ?? ''));
  }
  $studentIds = array_values(array_unique($studentIds));
  $periodLabel = normalize_class_period_label($periodLabel);
  $schoolYear = trim($schoolYear);

  $itemsByField = [];
  foreach ($groups as $gKey => $gData) {
    $groupItems = is_array($gData['items'] ?? null) ? $gData['items'] : [];
    if (!$groupItems) {
      foreach (($gData['field_ids'] ?? []) as $fid) {
        $groupItems[] = [
          'id' => (int)$fid,
          'label' => '#' . (int)$fid,
          'scope_key' => (string)($gData['scope_key'] ?? $gKey),
          'scope_title' => (string)($gData['title'] ?? $gKey),
        ];
      }
    }
    foreach ($groupItems as $item) {
      $fid = (int)($item['id'] ?? 0);
      if ($fid <= 0) continue;
      $scopeKey = (string)($item['scope_key'] ?? ($gData['scope_key'] ?? $gKey));
      $isUnlocked = !($groupUnlockInfo['active'] ?? false)
        || app_child_scope_unlocked($groupUnlockInfo['map'] ?? [], $scopeKey);
      if (!$isUnlocked || isset($itemsByField[$fid])) continue;
      $itemsByField[$fid] = [
        'id' => $fid,
        'label' => (string)($item['label'] ?? ('#' . $fid)),
        'scope_title' => (string)($item['scope_title'] ?? ($gData['title'] ?? $gKey)),
      ];
    }
  }
  $fieldIds = array_keys($itemsByField);

  $reportMap = ($studentIds && $templateId > 0 && $schoolYear !== '')
    ? load_report_instance_map_for_template($pdo, $studentIds, $templateId, $schoolYear, $periodLabel)
    : [];

  $reportToStudent = [];
  foreach ($reportMap as $sid => $rid) {
    $rid = (int)$rid;
    if ($rid > 0) $reportToStudent[$rid] = (int)$sid;
  }
  $lockedByReport = load_student_progress_locked_child_fields($pdo, $templateId, array_keys($reportToStudent), $fieldIds);
  $lockedByStudent = [];
  foreach ($reportToStudent as $reportId => $studentId) {
    $lockedByStudent[$studentId] = $lockedByReport[(string)$reportId] ?? [];
  }

  $completedByStudentField = [];
  $updatedByStudent = [];
  if ($fieldIds && $reportToStudent) {
    $reportIds = array_keys($reportToStudent);
    $phR = implode(',', array_fill(0, count($reportIds), '?'));
    $phF = implode(',', array_fill(0, count($fieldIds), '?'));
    $sql =
      "SELECT report_instance_id, template_field_id, value_text, value_json, updated_at
       FROM field_values
       WHERE report_instance_id IN ($phR)
         AND template_field_id IN ($phF)
         AND (source='child' OR updated_by_student_id IS NOT NULL)";
    $q = $pdo->prepare($sql);
    $q->execute(array_merge($reportIds, $fieldIds));
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
      $rid = (int)($r['report_instance_id'] ?? 0);
      $sid = $reportToStudent[$rid] ?? 0;
      $fid = (int)($r['template_field_id'] ?? 0);
      if ($sid <= 0 || $fid <= 0) continue;
      if (!empty($lockedByStudent[$sid][$fid])) continue;
      $valueText = trim((string)($r['value_text'] ?? ''));
      $valueJson = trim((string)($r['value_json'] ?? ''));
      if ($valueText === '' && $valueJson === '') continue;
      if (!isset($completedByStudentField[$sid])) $completedByStudentField[$sid] = [];
      $completedByStudentField[$sid][$fid] = true;
      $updated = trim((string)($r['updated_at'] ?? ''));
      if ($updated !== '' && (!isset($updatedByStudent[$sid]) || strcmp($updated, $updatedByStudent[$sid]) > 0)) {
        $updatedByStudent[$sid] = $updated;
      }
    }
  }

  $out = [];
  foreach ($studentIds as $sid) {
    $studentItemsByField = array_filter(
      $itemsByField,
      fn($item, $fieldId) => empty($lockedByStudent[$sid][(int)$fieldId]),
      ARRAY_FILTER_USE_BOTH
    );
    $total = count($studentItemsByField);
    $completed = isset($completedByStudentField[$sid]) ? count($completedByStudentField[$sid]) : 0;
    $percent = $total > 0 ? (int)round(($completed / $total) * 100) : 0;
    $status = 'no_fields';
    if ($total > 0) {
      if ($completed >= $total) $status = 'complete';
      elseif ($completed > 0) $status = 'in_progress';
      else $status = 'not_started';
    }
    $items = [];
    foreach ($studentItemsByField as $fid => $item) {
      $items[] = $item + ['complete' => !empty($completedByStudentField[$sid][$fid])];
    }
    $out[] = [
      'student_id' => $sid,
      'name' => $studentNames[$sid] ?? '',
      'report_id' => (int)($reportMap[$sid] ?? 0),
      'completed' => $completed,
      'total' => $total,
      'percent' => $percent,
      'status' => $status,
      'updated_at' => $updatedByStudent[$sid] ?? null,
      'items' => $items,
    ];
  }
  return $out;
}

$classId = (int)($_GET['class_id'] ?? ($_POST['class_id'] ?? 0));
if ($classId <= 0) {
  render_teacher_header(t('teacher.students.title', 'Schüler'));
  echo '<div class="card"><h2>'.h(t('teacher.students.card_access_codes', 'Schüler-Zugangscodes')).'</h2><div class="alert danger"><strong>'.h(t('teacher.students.error_missing_class_id', 'class_id fehlt.')).'</strong></div><a class="btn secondary" href="'.h(url($toClassesUrl)).'">'.h(t('teacher.students.back_to_classes', '← zurück zu den Klassen')).'</a></div>';
  render_teacher_footer();
  exit;
}

$customFields = list_student_custom_fields($pdo);

if (!user_can_access_class($pdo, $userId, $classId)) {
  http_response_code(403);
  echo "403 Forbidden";
  exit;
}

$clsSt = $pdo->prepare("SELECT id, school_year, period_label, grade_level, label, name, is_active, student_wizard_display, syllable_coloring_enabled FROM classes WHERE id=? LIMIT 1");
$clsSt->execute([$classId]);
$class = $clsSt->fetch();
if (!$class) {
  render_teacher_header(t('teacher.students.title', 'Schüler'));
  echo '<div class="card"><h2>'.h(t('teacher.students.card_access_codes', 'Schüler-Zugangscodes')).'</h2><div class="alert danger"><strong>'.h(t('teacher.students.error_class_not_found', 'Klasse nicht gefunden.')).'</strong></div><a class="btn secondary" href="'.h(url($toClassesUrl)).'">'.h(t('teacher.students.back_to_classes', '← zurück zu den Klassen')).'</a></div>';
  render_teacher_footer();
  exit;
}

// Delegations grant a deliberately restricted self-assessment workflow, not
// access to student/class management. The dedicated renderer exits here before
// any of the regular student-management POST actions or personal-data views.
if (!user_can_manage_class($pdo, $userId, $classId)) {
  render_delegate_self_assessment_page($pdo, $u, $class, $classId, $userId);
}

$err = '';
$ok = '';
$importSkippedDetails = [];
$studentListPreview = null;
$pendingDuplicateAssignments = [];
$periodLabel = normalize_class_period_label($class['period_label'] ?? 'Standard');

$studentListPreviewSession = $_SESSION['student_list_import_previews'] ?? [];
if (!is_array($studentListPreviewSession)) $studentListPreviewSession = [];
foreach ($studentListPreviewSession as $previewToken => $previewData) {
  if (!is_array($previewData) || (int)($previewData['created_at'] ?? 0) < time() - 3600) {
    unset($studentListPreviewSession[$previewToken]);
  }
}
$_SESSION['student_list_import_previews'] = $studentListPreviewSession;

if ($_SERVER['REQUEST_METHOD'] === 'GET' && (string)($_GET['action'] ?? '') === 'student_progress') {
  $progressStudentsSt = $pdo->prepare(
    "SELECT s.id, s.first_name, s.last_name
     FROM students s
     INNER JOIN student_class_assignments sca ON sca.student_id=s.id
     WHERE sca.class_id=?
     ORDER BY s.last_name ASC, s.first_name ASC"
  );
  $progressStudentsSt->execute([$classId]);
  $progressStudents = $progressStudentsSt->fetchAll(PDO::FETCH_ASSOC);

  $tpl = get_active_template($pdo, $classId);
  $schoolYearProgress = (string)($class['school_year'] ?? '');
  if ($schoolYearProgress === '') $schoolYearProgress = (string)(app_config()['app']['default_school_year'] ?? '');
  $progressGroups = $tpl ? load_child_groups_for_template($pdo, (int)$tpl['id'], ui_lang()) : [];
  $progressUnlocks = ($tpl && $schoolYearProgress !== '')
    ? load_child_group_unlocks($pdo, $classId, $schoolYearProgress, $periodLabel)
    : ['active' => false, 'map' => []];
  $progressPayload = $tpl
    ? build_student_child_entry_progress($pdo, $progressStudents, (int)$tpl['id'], $schoolYearProgress, $periodLabel, $progressGroups, $progressUnlocks)
    : [];
  $progressStudentIds = array_map(fn($r) => (int)($r['id'] ?? 0), $progressStudents ?: []);
  $progressChildStatusMap = $tpl ? load_child_status_map($pdo, $progressStudentIds, $periodLabel, (int)$tpl['id'], $schoolYearProgress) : [];
  foreach ($progressPayload as &$row) {
    $sid = (int)($row['student_id'] ?? 0);
    $row['child_status'] = $progressChildStatusMap[$sid] ?? null;
  }
  unset($row);

  students_json_out([
    'ok' => true,
    'students' => $progressPayload,
    'server_time' => date(DATE_ATOM),
  ]);
}

$addFormValues = [
  'first_name' => '',
  'last_name' => '',
  'date_of_birth' => '',
  'email_student' => '',
  'email_parent1' => '',
  'email_parent2' => '',
  'custom' => [],
];

function queue_student_assignment_confirmation(int $classId, int $studentId): string {
  $pending = $_SESSION['pending_student_assignment_confirmations'] ?? [];
  if (!is_array($pending)) $pending = [];
  $now = time();
  foreach ($pending as $token => $row) {
    if (!is_array($row) || (int)($row['expires_at'] ?? 0) < $now) {
      unset($pending[$token]);
      continue;
    }
    if ((int)($row['class_id'] ?? 0) === $classId && (int)($row['student_id'] ?? 0) === $studentId) {
      $_SESSION['pending_student_assignment_confirmations'] = $pending;
      return (string)$token;
    }
  }
  $token = bin2hex(random_bytes(24));
  $pending[$token] = [
    'class_id' => $classId,
    'student_id' => $studentId,
    'expires_at' => $now + 1800,
  ];
  $_SESSION['pending_student_assignment_confirmations'] = $pending;
  return $token;
}

function ai_provider_enabled(): bool {
  $cfg = app_config();
  $ai = is_array($cfg['ai'] ?? null) ? $cfg['ai'] : [];
  $enabled = array_key_exists('enabled', $ai) ? (bool)$ai['enabled'] : true;
  if (!$enabled) return false;
  $apiKey = (string)($ai['api_key'] ?? getenv('OPENAI_API_KEY') ?: '');
  return trim($apiKey) !== '';
}

function normalize_name(string $s): string {
  $s = trim($s);
  $s = preg_replace('/\s+/', ' ', $s);
  return $s;
}

function normalize_date(?string $s): ?string {
  $s = trim((string)$s);
  if ($s === '') return null;
  // accept YYYY-MM-DD
  if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return $s;
  // accept DD.MM.YYYY
  if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $s, $m)) {
    $d = str_pad($m[1], 2, '0', STR_PAD_LEFT);
    $mo = str_pad($m[2], 2, '0', STR_PAD_LEFT);
    return $m[3] . '-' . $mo . '-' . $d;
  }
  throw new RuntimeException(t('teacher.students.error_dob_format', 'Geburtsdatum Format: YYYY-MM-DD oder DD.MM.YYYY'));
}

function student_birth_date_display(?string $iso): string {
  $iso = trim((string)$iso);
  if ($iso === '') return '—';
  $date = DateTimeImmutable::createFromFormat('!Y-m-d', $iso);
  if (!$date || $date->format('Y-m-d') !== $iso) return $iso;
  return $date->format(ui_lang() === 'en' ? 'm/d/Y' : 'd.m.Y');
}

function student_list_difference_display(array $difference, string $side): string {
  $value = (string)($difference[$side] ?? '');
  if ((string)($difference['field'] ?? '') === 'date_of_birth') {
    return student_birth_date_display($value);
  }
  return $value !== '' ? $value : '—';
}

function read_email_input(?string $value, string $label): ?string {
  $email = trim((string)$value);
  if ($email === '') return null;
  if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    throw new RuntimeException(strtr(t('teacher.students.error_invalid_email', 'Ungültige E-Mail in {field}.'), [
      '{field}' => $label,
    ]));
  }
  return $email;
}

function sanitize_import_email(?string $value): ?string {
  $email = trim((string)$value);
  if ($email === '') return null;
  return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
}

function read_non_negative_int_input(mixed $value, string $label): int {
  $raw = trim((string)$value);
  if ($raw === '') return 0;
  if (!preg_match('/^\d+$/', $raw)) {
    throw new RuntimeException(strtr(t('teacher.students.error_invalid_number', 'Ungültiger Zahlenwert in {field}.'), ['{field}' => $label]));
  }
  return (int)$raw;
}

function load_class_period_absence_map(PDO $pdo, int $classId, string $schoolYear, string $periodLabel): array {
  if ($classId <= 0 || $schoolYear === '' || !db_has_table($pdo, 'student_period_absences')) return [];
  $st = $pdo->prepare(
    "SELECT student_id, absence_days_total, absence_days_unexcused
     FROM student_period_absences
     WHERE class_id=? AND school_year=? AND period_label=?"
  );
  $st->execute([$classId, $schoolYear, $periodLabel]);
  $out = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $sid = (int)($r['student_id'] ?? 0);
    if ($sid <= 0) continue;
    $out[$sid] = [
      'absence_days_total' => (int)($r['absence_days_total'] ?? 0),
      'absence_days_unexcused' => (int)($r['absence_days_unexcused'] ?? 0),
    ];
  }
  return $out;
}

function parse_blackbaud_date(?string $s): ?string {
  $s = trim((string)$s);
  if ($s === '' || $s === '""') return null;

  // Blackbaud often exports as M/D/YYYY (e.g. 7/16/2019)
  $s = trim($s, "\" \t\n\r\0\x0B");
  if (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/', $s)) {
    $dt = DateTimeImmutable::createFromFormat('n/j/Y', $s);
    if ($dt) return $dt->format('Y-m-d');
    $dt = DateTimeImmutable::createFromFormat('m/d/Y', $s);
    if ($dt) return $dt->format('Y-m-d');
  }
  // Fall back to existing normalize_date formats
  try { return normalize_date($s); } catch (Throwable $e) { return null; }
}

function read_csv_assoc(string $path): array {
  $fh = fopen($path, 'rb');
  if (!$fh) throw new RuntimeException(t('teacher.students.error_csv_open', 'CSV konnte nicht geöffnet werden.'));

  // Read header line (handle UTF-8 BOM)
  $rawHeader = fgets($fh);
  if ($rawHeader === false) { fclose($fh); return []; }
  $rawHeader = preg_replace('/^\xEF\xBB\xBF/', '', $rawHeader);

  $delimiterCounts = [
    ',' => substr_count($rawHeader, ','),
    ';' => substr_count($rawHeader, ';'),
    "\t" => substr_count($rawHeader, "\t"),
  ];
  arsort($delimiterCounts);
  $delimiter = array_key_first($delimiterCounts);
  if ($delimiter === null || $delimiterCounts[$delimiter] === 0) {
    $delimiter = ',';
  }

  // Put header line back into a temp stream so we can use fgetcsv consistently
  $tmp = fopen('php://temp', 'wb+');
  fwrite($tmp, $rawHeader);
  while (($line = fgets($fh)) !== false) fwrite($tmp, $line);
  fclose($fh);
  rewind($tmp);

  $header = fgetcsv($tmp, 0, $delimiter, '"');
  if (!$header) { fclose($tmp); return []; }

  $header = array_map(static function($h) {
    $h = (string)$h;
    $h = trim($h);
    $h = trim($h, "\" \t\n\r\0\x0B");
    return $h;
  }, $header);

  $rows = [];
  while (($row = fgetcsv($tmp, 0, $delimiter, '"')) !== false) {
    if (!$row) continue;
    $assoc = [];
    foreach ($header as $i => $h) {
      $assoc[$h] = $row[$i] ?? '';
    }
    // skip empty lines
    $allEmpty = true;
    foreach ($assoc as $v) { if (trim((string)$v) !== '') { $allEmpty = false; break; } }
    if ($allEmpty) continue;
    $rows[] = $assoc;
  }
  fclose($tmp);
  return $rows;
}

function student_list_header(array $header, array $aliases): ?string {
  foreach ($aliases as $alias) {
    if (in_array($alias, $header, true)) return $alias;
  }
  return null;
}

function student_list_uploaded_value(array $row, ?string $header): string {
  return $header !== null ? trim((string)($row[$header] ?? '')) : '';
}

function student_list_update_profile(PDO $pdo, int $studentId, array $uploaded, ?array $selectedFields = null): void {
  $st = $pdo->prepare(
    "SELECT first_name, last_name, date_of_birth, external_ref, email_student, email_parent1, email_parent2
     FROM students WHERE id=? LIMIT 1"
  );
  $st->execute([$studentId]);
  $current = $st->fetch(PDO::FETCH_ASSOC);
  if (!$current) throw new RuntimeException(t('teacher.students.error_student_not_found', 'Schüler nicht gefunden.'));

  $present = array_fill_keys(array_map('strval', (array)($uploaded['present_fields'] ?? [])), true);
  $selected = $selectedFields === null
    ? $present
    : array_fill_keys(array_map('strval', $selectedFields), true);
  $read = static function(string $field) use ($uploaded, $current, $present, $selected): ?string {
    if (!isset($present[$field]) || !isset($selected[$field])) {
      return $current[$field] !== null ? (string)$current[$field] : null;
    }
    $value = trim((string)($uploaded[$field] ?? ''));
    return $value !== '' ? $value : null;
  };
  $first = (string)($read('first_name') ?? '');
  $last = (string)($read('last_name') ?? '');
  $dob = (string)($read('date_of_birth') ?? '');
  if ($first === '' || $last === '' || $dob === '') {
    throw new RuntimeException(t('teacher.students.error_import_required_data', 'Vorname, Nachname und Geburtsdatum dürfen beim Überschreiben nicht leer sein.'));
  }
  if (find_existing_student_id($pdo, $first, $last, $dob, $studentId) !== null) {
    throw new RuntimeException(t('teacher.students.error_duplicate_student', 'Schüler mit gleichem Namen und Geburtsdatum existiert bereits.'));
  }

  $pdo->prepare(
    "UPDATE students
     SET first_name=?, last_name=?, date_of_birth=?, identity_hash=?, external_ref=?,
         email_student=?, email_parent1=?, email_parent2=?
     WHERE id=?"
  )->execute([
    $first,
    $last,
    $dob,
    student_identity_hash($first, $last, $dob),
    $read('external_ref'),
    $read('email_student'),
    $read('email_parent1'),
    $read('email_parent2'),
    $studentId,
  ]);
  $customValues = [];
  foreach ((array)($uploaded['custom'] ?? []) as $key => $value) {
    if (isset($selected['custom:' . (string)$key])) $customValues[(string)$key] = $value;
  }
  save_student_custom_values($pdo, $studentId, $customValues, false);
}

function student_list_field_labels(): array {
  return [
    'first_name' => t('teacher.students.label_first_name', 'Vorname'),
    'last_name' => t('teacher.students.label_last_name', 'Nachname'),
    'date_of_birth' => t('teacher.students.label_dob', 'Geburtsdatum'),
    'external_ref' => t('teacher.students.label_external_ref', 'Externe ID'),
    'email_student' => t('teacher.students.label_email_student', 'E-Mail Kind'),
    'email_parent1' => t('teacher.students.label_email_parent1', 'E-Mail Parent 1'),
    'email_parent2' => t('teacher.students.label_email_parent2', 'E-Mail Parent 2'),
    'is_active' => t('teacher.students.col_status', 'Status'),
    'status_active' => t('teacher.students.status_active', 'aktiv'),
    'status_inactive' => t('teacher.students.status_inactive', 'inaktiv'),
  ];
}

function build_teacher_student_list_preview(
  PDO $pdo,
  array $rows,
  string $sourceName,
  array $customFields,
  int $classId,
  int $userId
): array {
  $header = array_keys(reset($rows));
  $customHeaderMap = $customFields ? map_custom_headers($header, $customFields) : [];
  $headers = [
    'first_name' => student_list_header($header, ['Student First Name', 'First Name', 'Student Firstname']),
    'last_name' => student_list_header($header, ['Student Last Name', 'Last Name', 'Student Lastname']),
    'date_of_birth' => student_list_header($header, ['Birth Date', 'DOB', 'Date of Birth']),
    'external_ref' => student_list_header($header, ['Student ID', 'Student Id', 'User ID', 'External ID', 'External Ref']),
    'email_student' => student_list_header($header, ['Student Email', 'E-Mail Student', 'E-Mail Schüler', 'Email Student']),
    'email_parent1' => student_list_header($header, ['E-Mail Parent 1', 'Parent 1 Email', 'Parent Email 1', 'Email Parent 1']),
    'email_parent2' => student_list_header($header, ['E-Mail Parent 2', 'Parent 2 Email', 'Parent Email 2', 'Email Parent 2']),
  ];

  $customLabels = [];
  foreach ($customFields as $field) {
    $key = (string)($field['field_key'] ?? '');
    if ($key !== '') $customLabels[$key] = student_custom_field_label($field);
  }

  $uploadedStudents = [];
  $seenIdentities = [];
  $skipped = [];
  foreach ($rows as $rowIndex => $row) {
    $first = normalize_name(student_list_uploaded_value($row, $headers['first_name']));
    $last = normalize_name(student_list_uploaded_value($row, $headers['last_name']));
    $dob = parse_blackbaud_date(student_list_uploaded_value($row, $headers['date_of_birth']));
    if ($first === '' && $last === '') continue;
    if ($first === '' || $last === '') {
      $skipped[] = [
        'name' => trim($first . ' ' . $last) ?: t('teacher.students.import_unknown_name', 'Unbekannt'),
        'reason' => t('teacher.students.import_missing_name', 'Vorname oder Nachname fehlt.'),
      ];
      continue;
    }
    if ($dob === null) {
      $skipped[] = [
        'name' => trim($first . ' ' . $last),
        'reason' => t('teacher.students.import_missing_dob', 'Geburtsdatum fehlt oder ist ungültig.'),
      ];
      continue;
    }

    $invalidEmail = null;
    $emailValues = [];
    foreach (['email_student', 'email_parent1', 'email_parent2'] as $emailField) {
      $rawEmail = student_list_uploaded_value($row, $headers[$emailField]);
      $emailValues[$emailField] = sanitize_import_email($rawEmail);
      if ($rawEmail !== '' && $emailValues[$emailField] === null) $invalidEmail = $rawEmail;
    }
    if ($invalidEmail !== null) {
      $skipped[] = [
        'name' => trim($first . ' ' . $last),
        'reason' => strtr(t('teacher.students.import_invalid_email', 'Ungültige E-Mail-Adresse: {email}'), ['{email}' => $invalidEmail]),
      ];
      continue;
    }

    $identity = student_identity_hash($first, $last, $dob);
    if (isset($seenIdentities[$identity])) {
      $skipped[] = [
        'name' => trim($first . ' ' . $last),
        'reason' => t('teacher.students.import_duplicate_row', 'Dieser Schüler kommt in der hochgeladenen Liste mehrfach vor.'),
      ];
      continue;
    }
    $seenIdentities[$identity] = true;

    $presentFields = ['first_name', 'last_name', 'date_of_birth'];
    foreach (['external_ref', 'email_student', 'email_parent1', 'email_parent2'] as $optionalField) {
      if ($headers[$optionalField] !== null) $presentFields[] = $optionalField;
    }
    $customInput = [];
    foreach ($customHeaderMap as $column => $fieldKey) {
      $customInput[$fieldKey] = trim((string)($row[$column] ?? ''));
      $presentFields[] = 'custom:' . $fieldKey;
    }
    $uploadedStudents[] = [
      'row_key' => (string)$rowIndex,
      'first_name' => $first,
      'last_name' => $last,
      'date_of_birth' => $dob,
      'external_ref' => student_list_uploaded_value($row, $headers['external_ref']),
      'email_student' => $emailValues['email_student'],
      'email_parent1' => $emailValues['email_parent1'],
      'email_parent2' => $emailValues['email_parent2'],
      'custom' => $customInput,
      'custom_labels' => $customLabels,
      'present_fields' => $presentFields,
    ];
  }
  if (!$uploadedStudents) {
    throw new RuntimeException(t('teacher.students.error_no_valid_import_rows', 'Die Datei enthält keine gültigen Schülerdatensätze.'));
  }

  // Match against every canonical student profile, not only this class. This
  // ensures that returning students receive a new assignment instead of a
  // duplicate profile.
  $stExisting = $pdo->prepare(
    "SELECT s.id, s.first_name, s.last_name, s.date_of_birth, s.external_ref,
            s.email_student, s.email_parent1, s.email_parent2,
            current_sca.is_active AS current_class_is_active
     FROM students s
     LEFT JOIN student_class_assignments current_sca
       ON current_sca.student_id=s.id AND current_sca.class_id=?
     WHERE COALESCE(NULLIF(s.master_student_id, 0), s.id)=s.id
     ORDER BY s.last_name ASC, s.first_name ASC, s.id ASC"
  );
  $stExisting->execute([$classId]);
  $allStudents = $stExisting->fetchAll(PDO::FETCH_ASSOC) ?: [];
  $currentClassStudents = [];
  foreach ($allStudents as $index => $existingStudent) {
    $studentId = (int)($existingStudent['id'] ?? 0);
    $isInCurrentClass = $existingStudent['current_class_is_active'] !== null;
    $allStudents[$index]['is_active'] = $isInCurrentClass
      ? (int)$existingStudent['current_class_is_active']
      : 1;
    $allStudents[$index]['custom'] = [];
    if ($isInCurrentClass) $currentClassStudents[$studentId] = $allStudents[$index];
  }

  $fieldLabels = student_list_field_labels();
  $databasePlan = build_student_list_reconciliation($allStudents, $uploadedStudents, $fieldLabels);
  $plan = ['matched'=>[], 'new'=>[], 'missing'=>[]];
  $matchedCurrentClassIds = [];
  foreach ((array)$databasePlan['matched'] as $match) {
    $studentId = (int)($match['student_id'] ?? 0);
    $match['existing']['custom'] = student_custom_value_map($pdo, $studentId);
    $match['diff'] = student_list_diff(
      (array)$match['existing'],
      (array)($match['uploaded'] ?? []),
      $fieldLabels
    );
    if (isset($currentClassStudents[$studentId])) {
      $plan['matched'][] = $match;
      $matchedCurrentClassIds[$studentId] = true;
      continue;
    }
    $newStudent = (array)($match['uploaded'] ?? []);
    $newStudent['existing_profile_id'] = $studentId;
    $newStudent['existing_profile'] = (array)($match['existing'] ?? []);
    $newStudent['profile_diff'] = (array)($match['diff'] ?? []);
    $plan['new'][] = $newStudent;
  }
  foreach ((array)$databasePlan['new'] as $newStudent) {
    $plan['new'][] = $newStudent;
  }
  foreach ($currentClassStudents as $studentId => $currentStudent) {
    if (!isset($matchedCurrentClassIds[$studentId])) $plan['missing'][] = $currentStudent;
  }

  $changed = 0;
  $unchanged = 0;
  foreach ($plan['matched'] as $match) {
    if (!empty($match['diff'])) $changed++; else $unchanged++;
  }
  return [
    'token' => bin2hex(random_bytes(20)),
    'class_id' => $classId,
    'user_id' => $userId,
    'created_at' => time(),
    'source_name' => $sourceName,
    'plan' => $plan,
    'skipped' => $skipped,
    'stats' => [
      'new' => count($plan['new']),
      'changed' => $changed,
      'unchanged' => $unchanged,
      'missing' => count($plan['missing']),
      'skipped' => count($skipped),
    ],
  ];
}

function student_list_remove_assignments_from_period(PDO $pdo, int $studentId, int $currentClassId): array {
  $stCurrent = $pdo->prepare("SELECT school_year, period_label FROM classes WHERE id=? LIMIT 1");
  $stCurrent->execute([$currentClassId]);
  $current = $stCurrent->fetch(PDO::FETCH_ASSOC);
  if (!$current) throw new RuntimeException(t('teacher.students.error_class_not_found', 'Klasse nicht gefunden.'));

  $stAssignments = $pdo->prepare(
    "SELECT sca.class_id, c.school_year, c.period_label
     FROM student_class_assignments sca
     INNER JOIN classes c ON c.id=sca.class_id
     WHERE sca.student_id=?"
  );
  $stAssignments->execute([app_canonical_student_id($pdo, $studentId)]);
  $removedClassIds = [];
  foreach ($stAssignments->fetchAll(PDO::FETCH_ASSOC) as $assignment) {
    $assignedClassId = (int)($assignment['class_id'] ?? 0);
    if ($assignedClassId <= 0) continue;
    $shouldRemove = $assignedClassId === $currentClassId
      || student_list_period_is_at_or_after(
        (string)($assignment['school_year'] ?? ''),
        (string)($assignment['period_label'] ?? ''),
        (string)($current['school_year'] ?? ''),
        (string)($current['period_label'] ?? '')
      );
    if (!$shouldRemove) continue;
    unassign_student_from_class($pdo, $studentId, $assignedClassId);
    $removedClassIds[] = $assignedClassId;
  }
  return array_values(array_unique($removedClassIds));
}

function apply_teacher_student_list_preview(PDO $pdo, array $preview, array $post, int $classId): array {
  $plan = is_array($preview['plan'] ?? null) ? $preview['plan'] : [];
  $fieldChoices = is_array($post['field_choice'] ?? null) ? $post['field_choice'] : [];
  $newProfileFieldChoices = is_array($post['new_profile_field'] ?? null) ? $post['new_profile_field'] : [];
  $addNew = is_array($post['add_new'] ?? null) ? $post['add_new'] : [];
  $removeStudents = is_array($post['remove_student'] ?? null) ? $post['remove_student'] : [];
  $stats = ['created'=>0, 'assigned'=>0, 'updated'=>0, 'kept'=>0, 'removed'=>0, 'assignments_removed'=>0];

  $pdo->beginTransaction();
  try {
    foreach ((array)($plan['matched'] ?? []) as $matchedStudent) {
      $studentId = (int)($matchedStudent['student_id'] ?? 0);
      if ($studentId <= 0 || empty($matchedStudent['diff'])) continue;
      if (!student_is_assigned_to_class($pdo, $studentId, $classId)) {
        throw new RuntimeException(t('teacher.students.error_import_data_changed', 'Die Klassendaten wurden seit der Vorschau geändert. Bitte lade die Liste erneut hoch.'));
      }
      $selectedFields = student_list_selected_uploaded_fields(
        (array)($matchedStudent['diff'] ?? []),
        $fieldChoices[$studentId] ?? []
      );
      if (!$selectedFields) {
        $stats['kept']++;
        continue;
      }
      $profileFields = array_values(array_diff($selectedFields, ['is_active']));
      if ($profileFields) {
        student_list_update_profile($pdo, $studentId, (array)($matchedStudent['uploaded'] ?? []), $profileFields);
      }
      if (in_array('is_active', $selectedFields, true)) assign_student_to_class($pdo, $studentId, $classId, true);
      $stats['updated']++;
    }

    foreach ((array)($plan['new'] ?? []) as $newStudent) {
      $rowKey = (string)($newStudent['row_key'] ?? '');
      if ($rowKey === '' || !isset($addNew[$rowKey])) continue;
      $existingProfileId = (int)($newStudent['existing_profile_id'] ?? 0);
      if ($existingProfileId > 0) {
        $selectedFields = student_list_selected_uploaded_fields(
          (array)($newStudent['profile_diff'] ?? []),
          $newProfileFieldChoices[$rowKey] ?? []
        );
        $profileFields = array_values(array_diff($selectedFields, ['is_active']));
        if ($profileFields) {
          student_list_update_profile($pdo, $existingProfileId, $newStudent, $profileFields);
          $stats['updated']++;
        }
        assign_student_to_class($pdo, $existingProfileId, $classId, true);
        $stats['assigned']++;
        continue;
      }

      $first = (string)($newStudent['first_name'] ?? '');
      $last = (string)($newStudent['last_name'] ?? '');
      $dob = (string)($newStudent['date_of_birth'] ?? '');
      $existingId = find_student_by_identity($pdo, $first, $last, $dob);
      if ($existingId > 0) {
        throw new RuntimeException(t('teacher.students.error_import_data_changed', 'Die Klassendaten wurden seit der Vorschau geändert. Bitte lade die Liste erneut hoch.'));
      }
      $pdo->prepare(
        "INSERT INTO students
         (master_student_id, identity_hash, class_id, first_name, last_name, date_of_birth, external_ref,
          email_student, email_parent1, email_parent2, is_active)
         VALUES (NULL, ?, NULL, ?, ?, ?, ?, ?, ?, ?, 1)"
      )->execute([
        student_identity_hash($first, $last, $dob),
        $first,
        $last,
        $dob,
        trim((string)($newStudent['external_ref'] ?? '')) ?: null,
        trim((string)($newStudent['email_student'] ?? '')) ?: null,
        trim((string)($newStudent['email_parent1'] ?? '')) ?: null,
        trim((string)($newStudent['email_parent2'] ?? '')) ?: null,
      ]);
      $newId = (int)$pdo->lastInsertId();
      $pdo->prepare("UPDATE students SET master_student_id=? WHERE id=?")->execute([$newId, $newId]);
      assign_student_to_class($pdo, $newId, $classId, true);
      save_student_custom_values($pdo, $newId, (array)($newStudent['custom'] ?? []), true);
      $stats['created']++;
    }

    $missingIds = [];
    foreach ((array)($plan['missing'] ?? []) as $missingStudent) {
      $missingId = (int)($missingStudent['id'] ?? 0);
      if ($missingId > 0) $missingIds[$missingId] = true;
    }
    foreach ($removeStudents as $studentIdRaw => $checked) {
      $studentId = (int)$studentIdRaw;
      if ($studentId <= 0 || !isset($missingIds[$studentId])) continue;
      if (!student_is_assigned_to_class($pdo, $studentId, $classId)) continue;
      $removedClassIds = student_list_remove_assignments_from_period($pdo, $studentId, $classId);
      $stats['assignments_removed'] += count($removedClassIds);
      $stats['removed']++;
    }
    $pdo->commit();
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }
  return $stats;
}

function map_custom_headers(array $header, array $customFields): array {
  $map = [];
  $normalizedFields = [];
  foreach ($customFields as $cf) {
    $key = strtolower(trim((string)($cf['field_key'] ?? '')));
    if ($key === '') continue;
    $labDe = strtolower(trim((string)($cf['label'] ?? '')));
    $labEn = strtolower(trim((string)($cf['label_en'] ?? '')));
    $normalizedFields[] = [$key, $labDe, $labEn];
  }

  foreach ($header as $hRaw) {
    $h = strtolower(trim((string)$hRaw));
    $hNormalized = preg_replace('/^custom[:\s-]+/i', '', $h);
    foreach ($normalizedFields as [$key, $labDe, $labEn]) {
      if ($h === $key || ($labDe !== '' && $h === $labDe) || ($labEn !== '' && $h === $labEn)) {
        $map[$hRaw] = $key;
        break;
      }
      if ($hNormalized !== $h && ($hNormalized === $key || ($labDe !== '' && $hNormalized === $labDe) || ($labEn !== '' && $hNormalized === $labEn))) {
        $map[$hRaw] = $key;
        break;
      }
    }
  }
  return $map;
}

function find_master_student_id(PDO $pdo, string $first, string $last, ?string $dob): ?int {
  $first = trim($first);
  $last  = trim($last);
  if ($first === '' || $last === '') return null;
  if ($dob === null || $dob === '') return null;

  $q = $pdo->prepare(
    "SELECT id, master_student_id
     FROM students
     WHERE first_name=? AND last_name=? AND date_of_birth=?
     ORDER BY (master_student_id IS NULL) ASC, id ASC
     LIMIT 1"
  );
  $q->execute([$first, $last, $dob]);
  $row = $q->fetch();
  if (!$row) return null;

  $master = $row['master_student_id'] !== null ? (int)$row['master_student_id'] : 0;
  if ($master > 0) return $master;

  // If the found record has no master, set itself as master (future-proof)
  $sid = (int)$row['id'];
  if ($sid > 0) {
    $pdo->prepare("UPDATE students SET master_student_id=? WHERE id=?")->execute([$sid, $sid]);
    return $sid;
  }
  return null;
}

function find_existing_student_id(PDO $pdo, string $first, string $last, ?string $dob, ?int $excludeId = null): ?int {
  $first = trim($first);
  $last  = trim($last);
  if ($first === '' || $last === '') return null;
  if ($dob === null || $dob === '') return null;

  $id = find_student_by_identity($pdo, $first, $last, $dob);
  if ($id <= 0 || ($excludeId !== null && $id === app_canonical_student_id($pdo, $excludeId))) return null;
  return $id;
}

function ensure_master_id(PDO $pdo, int $studentId): int {
  $q = $pdo->prepare("SELECT id, master_student_id FROM students WHERE id=? LIMIT 1");
  $q->execute([$studentId]);
  $row = $q->fetch();
  if (!$row) return $studentId;

  $master = $row['master_student_id'] !== null ? (int)$row['master_student_id'] : 0;
  if ($master > 0) return $master;

  // Set self as master
  $pdo->prepare("UPDATE students SET master_student_id=? WHERE id=?")->execute([$studentId, $studentId]);
  return $studentId;
}

function read_custom_field_input(array $fields, array $src): array {
  $out = [];
  foreach ($fields as $f) {
    $key = (string)($f['field_key'] ?? '');
    if ($key === '') continue;
    if (!array_key_exists($key, $src)) continue;
    $out[$key] = trim((string)$src[$key]);
  }
  return $out;
}

function random_student_token(): string {
  // 40 hex chars, safe for URLs
  return bin2hex(random_bytes(20));
}

function random_login_code(): string {
  // Avoid ambiguous chars (0,O,1,I)
  $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ123456789';
  $len = strlen($alphabet);
  $raw = '';
  for ($i = 0; $i < 8; $i++) {
    $raw .= $alphabet[random_int(0, $len - 1)];
  }
  return substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
}

function class_display(array $c): string {
  $label = (string)($c['label'] ?? '');
  $grade = $c['grade_level'] !== null ? (int)$c['grade_level'] : null;
  $name = (string)($c['name'] ?? '');
  return ($grade !== null && $label !== '') ? ($grade . $label) : ($name !== '' ? $name : ('#' . (int)$c['id']));
}

function period_label_display(?string $raw): string {
  $val = normalize_class_period_label($raw);
  return $val === 'H2'
    ? t('admin.classes.period.h2', '2. Halbjahr')
    : t('admin.classes.period.h1', '1. Halbjahr');
}

/**
 * Child input lock/unlock helpers (class-wide)
 */
function get_active_template(PDO $pdo, int $classId): ?array {
  $st = $pdo->query(
    "SELECT t.id AS id, t.name AS name, template_version
     FROM templates t INNER JOIN classes c ON c.template_id = t.id
     WHERE t.is_active=1 AND c.id = $classId
     ORDER BY t.created_at DESC, t.id DESC
     LIMIT 1"
  );
  $t = $st->fetch(PDO::FETCH_ASSOC);
  return $t ?: null;
}

function canonical_student_id_for_reports(PDO $pdo, int $studentId): int {
  $st = $pdo->prepare("SELECT COALESCE(master_student_id, id) FROM students WHERE id=? LIMIT 1");
  $st->execute([$studentId]);
  $id = (int)$st->fetchColumn();
  return $id > 0 ? $id : $studentId;
}

function has_report_for_student_period(PDO $pdo, int $studentId, string $schoolYear, string $periodLabel): bool {
  $canonicalId = canonical_student_id_for_reports($pdo, $studentId);
  $st = $pdo->prepare(
    "SELECT ri.id
     FROM report_instances ri
     JOIN students s ON s.id=ri.student_id
     WHERE COALESCE(s.master_student_id, s.id)=? AND ri.school_year=? AND ri.period_label=?
     LIMIT 1"
  );
  $st->execute([$canonicalId, $schoolYear, $periodLabel]);
  return (bool)$st->fetchColumn();
}

function find_exact_report_for_student_period(PDO $pdo, int $studentId, string $schoolYear, string $periodLabel): ?array {
  $st = $pdo->prepare(
    "SELECT id, template_id, student_id
     FROM report_instances
     WHERE student_id=? AND school_year=? AND period_label=?
     ORDER BY updated_at DESC, id DESC
     LIMIT 1"
  );
  $st->execute([$studentId, $schoolYear, $periodLabel]);
  $row = $st->fetch(PDO::FETCH_ASSOC);
  return $row ?: null;
}

function find_existing_report_for_student_period(PDO $pdo, int $studentId, string $schoolYear, string $periodLabel): ?array {
  $canonicalId = canonical_student_id_for_reports($pdo, $studentId);
  $st = $pdo->prepare(
    "SELECT ri.id, ri.template_id, ri.student_id
     FROM report_instances ri
     JOIN students s ON s.id=ri.student_id
     WHERE COALESCE(s.master_student_id, s.id)=? AND ri.school_year=? AND ri.period_label=?
     ORDER BY ri.updated_at DESC, ri.id DESC
     LIMIT 1"
  );
  $st->execute([$canonicalId, $schoolYear, $periodLabel]);
  $row = $st->fetch(PDO::FETCH_ASSOC);
  return $row ?: null;
}

function report_instance_has_values(PDO $pdo, int $reportId): bool {
  if ($reportId <= 0) return false;
  $st = $pdo->prepare("SELECT 1 FROM field_values WHERE report_instance_id=? AND COALESCE(NULLIF(TRIM(value_text), ''), NULLIF(TRIM(value_json), '')) IS NOT NULL LIMIT 1");
  $st->execute([$reportId]);
  return (bool)$st->fetchColumn();
}

function delete_report_with_values(PDO $pdo, int $reportId): void {
  if ($reportId <= 0) return;
  $pdo->prepare("DELETE FROM field_values WHERE report_instance_id=?")->execute([$reportId]);
  if (db_has_table($pdo, 'field_value_history')) {
    $pdo->prepare("DELETE FROM field_value_history WHERE report_instance_id=?")->execute([$reportId]);
  }
  $pdo->prepare("DELETE FROM report_instances WHERE id=?")->execute([$reportId]);
}

function ensure_reports_for_class(PDO $pdo, int $templateId, int $classId, string $schoolYear, string $periodLabel, int $userId, bool $allowDeleteReports = false): int {
  $periodLabel = normalize_class_period_label($periodLabel);
  $st = $pdo->prepare("SELECT student_id AS id FROM student_class_assignments WHERE class_id=? AND is_active=1");
  $st->execute([$classId]);
  $ids = array_map(fn($r)=>(int)$r['id'], $st->fetchAll(PDO::FETCH_ASSOC));
  if (!$ids) return 0;

  $ins = $pdo->prepare(
    "INSERT INTO report_instances (template_id, student_id, period_label, school_year, status, created_by_user_id, locked_by_user_id, locked_at)
     VALUES (?, ?, ?, ?, 'locked', ?, ?, NOW())
     ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id), updated_at=updated_at"
  );
  $created = 0;
  foreach ($ids as $sid) {
    $exact = find_exact_report_for_student_period($pdo, $sid, $schoolYear, $periodLabel);
    if ($exact) {
      $exactTemplateId = (int)($exact['template_id'] ?? 0);
      if ($exactTemplateId > 0 && $exactTemplateId !== $templateId) {
        $exactReportId = (int)($exact['id'] ?? 0);
        if (!$allowDeleteReports) {
          throw new RuntimeException('Berichts-Konflikt: Vorlagenwechsel würde vorhandene Berichte löschen. Bitte Sicherheitsabfrage bestätigen.');
        }
        delete_report_with_values($pdo, $exactReportId);
      } else {
        continue;
      }
    } else {
      $existing = find_existing_report_for_student_period($pdo, $sid, $schoolYear, $periodLabel);
      if ($existing) {
        $existingTemplateId = (int)($existing['template_id'] ?? 0);
        $existingReportId = (int)($existing['id'] ?? 0);
        $existingStudentId = (int)($existing['student_id'] ?? 0);
        if ($existingTemplateId > 0 && $existingTemplateId !== $templateId) {
          if (!$allowDeleteReports) {
            throw new RuntimeException('Berichts-Konflikt: Vorlagenwechsel würde vorhandene Berichte löschen. Bitte Sicherheitsabfrage bestätigen.');
          }
          delete_report_with_values($pdo, $existingReportId);
        } elseif ($existingStudentId > 0 && $existingStudentId !== $sid) {
          $pdo->prepare("UPDATE report_instances SET student_id=?, updated_at=NOW() WHERE id=?")
            ->execute([$sid, $existingReportId]);
          continue;
        } else {
          continue;
        }
      }
    }
    $ins->execute([$templateId, $sid, $periodLabel, $schoolYear, $userId, $userId]);
    $created++;
  }
  return $created;
}

function class_canonical_student_ids(PDO $pdo, int $classId): array {
  $st = $pdo->prepare("SELECT student_id AS id FROM student_class_assignments WHERE class_id=?");
  $st->execute([$classId]);
  $requestedStudentIds = array_map(fn($r)=>(int)$r['id'], $st->fetchAll(PDO::FETCH_ASSOC));
  return array_values(array_unique(array_values(requested_student_canonical_map($pdo, $requestedStudentIds))));
}

function reset_submitted_reports_for_class(PDO $pdo, int $templateId, int $classId, string $schoolYear, string $periodLabel): int {
  $periodLabel = normalize_class_period_label($periodLabel);
  $studentIds = class_canonical_student_ids($pdo, $classId);
  if (!$studentIds) return 0;
  $in = implode(',', array_fill(0, count($studentIds), '?'));
  $sql =
    "UPDATE report_instances ri
     INNER JOIN students s ON s.id=ri.student_id
     SET ri.status='draft', ri.locked_by_user_id=NULL, ri.locked_at=NULL
     WHERE ri.template_id=? AND ri.school_year=? AND ri.period_label=?
       AND COALESCE(NULLIF(s.master_student_id, 0), s.id) IN ($in)
       AND ri.status='submitted'";
  $q = $pdo->prepare($sql);
  $q->execute(array_merge([$templateId, $schoolYear, $periodLabel], $studentIds));
  return $q->rowCount();
}

function reopen_incomplete_submitted_reports_for_class(PDO $pdo, int $templateId, int $classId, string $schoolYear, string $periodLabel): int {
  $periodLabel = normalize_class_period_label($periodLabel);
  $st = $pdo->prepare(
    "SELECT s.id, s.first_name, s.last_name
     FROM students s
     INNER JOIN student_class_assignments sca ON sca.student_id=s.id
     WHERE sca.class_id=?"
  );
  $st->execute([$classId]);
  $students = $st->fetchAll(PDO::FETCH_ASSOC);
  if (!$students) return 0;

  $groups = load_child_groups_for_template($pdo, $templateId, ui_lang());
  if (!$groups) return 0;
  $progress = build_student_child_entry_progress(
    $pdo,
    $students,
    $templateId,
    $schoolYear,
    $periodLabel,
    $groups,
    ['active' => false, 'map' => []]
  );
  $reportIds = [];
  foreach ($progress as $row) {
    $reportId = (int)($row['report_id'] ?? 0);
    $completed = (int)($row['completed'] ?? 0);
    $total = (int)($row['total'] ?? 0);
    if ($reportId > 0 && $completed < $total) $reportIds[] = $reportId;
  }
  $reportIds = array_values(array_unique($reportIds));
  if (!$reportIds) return 0;

  $in = implode(',', array_fill(0, count($reportIds), '?'));
  $q = $pdo->prepare(
    "UPDATE report_instances
     SET status='draft', locked_by_user_id=NULL, locked_at=NULL
     WHERE id IN ($in) AND status='submitted'"
  );
  $q->execute($reportIds);
  return $q->rowCount();
}

function lock_or_unlock_class(PDO $pdo, int $templateId, int $classId, string $schoolYear, string $periodLabel, int $userId, string $mode): int {
  $periodLabel = normalize_class_period_label($periodLabel);
  // mode: 'lock' => draft -> locked, keep submitted untouched
  // mode: 'unlock' => locked -> draft and reopen incomplete legacy submissions
  $studentIds = class_canonical_student_ids($pdo, $classId);
  if (!$studentIds) return 0;

  $in = implode(',', array_fill(0, count($studentIds), '?'));

  if ($mode === 'lock') {
    $sql =
      "UPDATE report_instances ri
       INNER JOIN students s ON s.id=ri.student_id
       SET ri.status='locked', ri.locked_by_user_id=?, ri.locked_at=NOW()
       WHERE ri.template_id=? AND ri.school_year=? AND ri.period_label=?
         AND COALESCE(NULLIF(s.master_student_id, 0), s.id) IN ($in)
         AND ri.status='draft'";
    $params = array_merge([$userId, $templateId, $schoolYear, $periodLabel], $studentIds);
  } else {
    $sql =
      "UPDATE report_instances ri
       INNER JOIN students s ON s.id=ri.student_id
       SET ri.status='draft', ri.locked_by_user_id=NULL, ri.locked_at=NULL
       WHERE ri.template_id=? AND ri.school_year=? AND ri.period_label=?
         AND COALESCE(NULLIF(s.master_student_id, 0), s.id) IN ($in)
         AND ri.status='locked'";
    $params = array_merge([$templateId, $schoolYear, $periodLabel], $studentIds);
  }

  $q = $pdo->prepare($sql);
  $q->execute($params);
  $changed = $q->rowCount();
  if ($mode === 'unlock') {
    $changed += reopen_incomplete_submitted_reports_for_class($pdo, $templateId, $classId, $schoolYear, $periodLabel);
  }
  return $changed;
}

function class_child_status_counts(PDO $pdo, int $templateId, int $classId, string $schoolYear, string $periodLabel): array {
  $periodLabel = normalize_class_period_label($periodLabel);
  $st = $pdo->prepare("SELECT student_id AS id FROM student_class_assignments WHERE class_id=?");
  $st->execute([$classId]);
  $studentIds = array_map(fn($r)=>(int)$r['id'], $st->fetchAll(PDO::FETCH_ASSOC));
  $total = count($studentIds);
  if ($total === 0) return ['draft'=>0,'locked'=>0,'submitted'=>0,'resettable_submitted'=>0,'total'=>0];

  $statusMap = load_child_status_map($pdo, $studentIds, $periodLabel, $templateId, $schoolYear);

  $counts = ['draft'=>0,'locked'=>0,'submitted'=>0,'resettable_submitted'=>0,'total'=>$total];
  foreach ($statusMap as $status) {
    if ($status === 'submitted') $counts['resettable_submitted']++;
    if ($status === 'final') $status = 'submitted';
    if (!isset($counts[$status])) continue;
    $counts[$status]++;
  }

  return $counts;
}

/**
 * NEW: per-student child status map + badge rendering
 */
function load_child_status_map(PDO $pdo, array $studentIds, string $periodLabel, int $templateId = 0, string $schoolYear = ''): array {
  $periodLabel = normalize_class_period_label($periodLabel);
  $canonicalByRequested = requested_student_canonical_map($pdo, $studentIds);
  if (!$canonicalByRequested) return [];
  $canonicalIds = array_values(array_unique(array_values($canonicalByRequested)));

  $in = implode(',', array_fill(0, count($canonicalIds), '?'));
  $params = array_merge($canonicalIds, [$periodLabel]);
  $filters = "COALESCE(NULLIF(s.master_student_id, 0), s.id) IN ($in) AND r.period_label=?";
  if ($templateId > 0) {
    $filters .= " AND r.template_id=?";
    $params[] = $templateId;
  }
  $schoolYear = trim($schoolYear);
  if ($schoolYear !== '') {
    $filters .= " AND r.school_year=?";
    $params[] = $schoolYear;
  }
  $sql =
    "SELECT COALESCE(NULLIF(s.master_student_id, 0), s.id) AS canonical_student_id,
            r.student_id AS report_student_id, r.status, r.created_at, r.updated_at, r.id
     FROM report_instances r
     INNER JOIN students s ON s.id=r.student_id
     WHERE $filters
     ORDER BY IFNULL(r.updated_at, r.created_at) DESC, r.id DESC";
  $q = $pdo->prepare($sql);
  $q->execute($params);

  $statusesByCanonical = [];
  foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $canonicalId = (int)($r['canonical_student_id'] ?? 0);
    if ($canonicalId <= 0) continue;
    if (!isset($statusesByCanonical[$canonicalId])) $statusesByCanonical[$canonicalId] = [];
    $statusesByCanonical[$canonicalId][] = [
      'report_student_id' => (int)($r['report_student_id'] ?? 0),
      'status' => (string)($r['status'] ?? ''),
    ];
  }
  $map = [];
  foreach ($canonicalByRequested as $requestedId => $canonicalId) {
    $candidates = $statusesByCanonical[$canonicalId] ?? [];
    if (!$candidates) continue;
    $chosen = $candidates[0];
    foreach ($candidates as $candidate) {
      if ((int)$candidate['report_student_id'] === (int)$requestedId) {
        $chosen = $candidate;
        break;
      }
    }
    $map[$requestedId] = (string)$chosen['status'];
  }
  return $map;
}


/**
 * NEW: report_instance_id map per student (for active template / school year / period label)
 */
function load_report_instance_map(PDO $pdo, array $studentIds, string $periodLabel): array {
  $periodLabel = normalize_class_period_label($periodLabel);
  $canonicalByRequested = requested_student_canonical_map($pdo, $studentIds);
  if (!$canonicalByRequested) return [];
  $canonicalIds = array_values(array_unique(array_values($canonicalByRequested)));

  $in = implode(',', array_fill(0, count($canonicalIds), '?'));
  $sql =
    "SELECT COALESCE(NULLIF(s.master_student_id, 0), s.id) AS canonical_student_id,
            r.student_id AS report_student_id, r.id AS report_instance_id, r.status, r.created_at, r.updated_at
     FROM report_instances r
     INNER JOIN students s ON s.id=r.student_id
     WHERE COALESCE(NULLIF(s.master_student_id, 0), s.id) IN ($in)
       AND r.period_label=?
     ORDER BY IFNULL(r.updated_at, r.created_at) DESC, r.id DESC";
  $q = $pdo->prepare($sql);
  $q->execute(array_merge($canonicalIds, [$periodLabel]));

  $reportsByCanonical = [];
  foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $canonicalId = (int)($r['canonical_student_id'] ?? 0);
    if ($canonicalId <= 0) continue;
    if (!isset($reportsByCanonical[$canonicalId])) $reportsByCanonical[$canonicalId] = [];
    $reportsByCanonical[$canonicalId][] = [
      'report_student_id' => (int)($r['report_student_id'] ?? 0),
      'report_instance_id' => (int)$r['report_instance_id'],
      'status' => (string)$r['status'],
    ];
  }
  $map = [];
  foreach ($canonicalByRequested as $requestedId => $canonicalId) {
    $candidates = $reportsByCanonical[$canonicalId] ?? [];
    if (!$candidates) continue;
    $chosen = $candidates[0];
    foreach ($candidates as $candidate) {
      if ((int)$candidate['report_student_id'] === (int)$requestedId) {
        $chosen = $candidate;
        break;
      }
    }
    unset($chosen['report_student_id']);
    $map[$requestedId] = $chosen;
  }
  return $map;
}

function load_student_form_value_counts(PDO $pdo, array $studentIds): array {
  $studentIds = array_values(array_filter(array_map('intval', $studentIds), fn($x)=>$x>0));
  if (!$studentIds) return [];

  $in = implode(',', array_fill(0, count($studentIds), '?'));
  $sql =
    "SELECT COALESCE(NULLIF(s.master_student_id, 0), s.id) AS student_id,
            SUM(CASE
                  WHEN fv.id IS NOT NULL AND (fv.source IS NULL OR fv.source <> 'system') THEN 1
                  ELSE 0
                END) AS value_count
     FROM report_instances r
     INNER JOIN students s ON s.id=r.student_id
     LEFT JOIN field_values fv ON fv.report_instance_id = r.id
     WHERE COALESCE(NULLIF(s.master_student_id, 0), s.id) IN ($in)
     GROUP BY COALESCE(NULLIF(s.master_student_id, 0), s.id)";
  $q = $pdo->prepare($sql);
  $q->execute($studentIds);

  $map = [];
  foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $sid = (int)$r['student_id'];
    $map[$sid] = (int)($r['value_count'] ?? 0);
  }
  return $map;
}

function child_status_label_key(?string $status, ?string $progressStatus = null): string {
  $status = (string)$status;
  $progressStatus = (string)$progressStatus;
  if ($status === 'submitted' || $status === 'final') return 'teacher.students.child_status_submitted';
  if ($status === 'draft') {
    return $progressStatus === 'in_progress' || $progressStatus === 'complete'
      ? 'teacher.students.child_status_in_progress'
      : 'teacher.students.child_status_not_started';
  }
  return 'teacher.students.child_status_not_released';
}

function child_status_badge(?string $status, ?string $progressStatus = null): string {
  $status = (string)$status;
  $key = child_status_label_key($status, $progressStatus);
  $label = t($key, match ($key) {
    'teacher.students.child_status_submitted' => 'Abgegeben',
    'teacher.students.child_status_in_progress' => 'In Bearbeitung',
    'teacher.students.child_status_not_started' => 'Noch nicht begonnen',
    default => 'Nicht freigegeben',
  });
  $class = match ($key) {
    'teacher.students.child_status_submitted' => 'success',
    'teacher.students.child_status_in_progress' => 'blue',
    'teacher.students.child_status_not_started' => 'warn',
    default => 'danger',
  };
  return '<span class="badge ' . h($class) . '">' . h($label) . '</span>';
}

function delegate_generate_missing_student_logins(PDO $pdo, int $classId): array {
  $st = $pdo->prepare(
    "SELECT s.id, s.qr_token, s.login_code
     FROM students s
     INNER JOIN student_class_assignments sca ON sca.student_id=s.id
     WHERE sca.class_id=? AND sca.is_active=1
     ORDER BY s.last_name ASC, s.first_name ASC"
  );
  $st->execute([$classId]);
  $students = $st->fetchAll(PDO::FETCH_ASSOC);
  if (!$students) return ['generated' => 0, 'skipped' => 0];

  $pdo->beginTransaction();
  try {
    $upd = $pdo->prepare("UPDATE students SET qr_token=?, login_code=? WHERE id=?");
    $chkToken = $pdo->prepare("SELECT 1 FROM students WHERE qr_token=? LIMIT 1");
    $chkCode = $pdo->prepare("SELECT 1 FROM students WHERE login_code=? LIMIT 1");
    $generated = 0;
    $skipped = 0;
    foreach ($students as $student) {
      if (trim((string)($student['qr_token'] ?? '')) !== '' && trim((string)($student['login_code'] ?? '')) !== '') {
        $skipped++;
        continue;
      }

      $token = trim((string)($student['qr_token'] ?? ''));
      if ($token === '') {
        for ($i = 0; $i < 40; $i++) {
          $candidate = random_student_token();
          $chkToken->execute([$candidate]);
          if (!$chkToken->fetchColumn()) { $token = $candidate; break; }
        }
        if ($token === '') throw new RuntimeException(t('teacher.students.error_token_generation', 'Konnte keinen eindeutigen QR-Token erzeugen.'));
      }

      $code = trim((string)($student['login_code'] ?? ''));
      if ($code === '') {
        for ($i = 0; $i < 40; $i++) {
          $candidate = random_login_code();
          $chkCode->execute([$candidate]);
          if (!$chkCode->fetchColumn()) { $code = $candidate; break; }
        }
        if ($code === '') throw new RuntimeException(t('teacher.students.error_code_generation', 'Konnte keinen eindeutigen Login-Code erzeugen.'));
      }

      $upd->execute([$token, $code, (int)$student['id']]);
      $generated++;
    }
    $pdo->commit();
    return ['generated' => $generated, 'skipped' => $skipped];
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }
}

function save_delegate_child_scope_unlocks(
  PDO $pdo,
  int $classId,
  int $templateId,
  string $schoolYear,
  string $periodLabel,
  int $userId,
  array $scopes,
  array $selectedKeys
): void {
  $validKeys = array_keys($scopes);
  $selectedKeys = array_values(array_intersect($validKeys, array_values(array_unique(array_map('strval', $selectedKeys)))));
  $allGroups = load_child_groups_for_template($pdo, $templateId, ui_lang());
  $allKeys = array_keys($allGroups);

  $pdo->beginTransaction();
  try {
    $pdo->prepare(
      "DELETE FROM class_child_group_unlocks
       WHERE class_id=? AND school_year=? AND period_label=?"
    )->execute([$classId, $schoolYear, $periodLabel]);

    $insert = $pdo->prepare(
      "INSERT INTO class_child_group_unlocks
       (class_id, school_year, period_label, group_key, is_unlocked, created_by_user_id, updated_by_user_id)
       VALUES (?, ?, ?, ?, ?, ?, ?)"
    );
    foreach ($allKeys as $scopeKey) {
      $isUnlocked = in_array($scopeKey, $selectedKeys, true) ? 1 : 0;
      $insert->execute([$classId, $schoolYear, $periodLabel, $scopeKey, $isUnlocked, $userId, $userId]);
    }
    $pdo->commit();
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }
}

function delegate_self_assessment_data(
  PDO $pdo,
  int $classId,
  int $templateId,
  string $schoolYear,
  string $periodLabel,
  array $scopes,
  array $groupUnlockInfo
): array {
  $st = $pdo->prepare(
    "SELECT s.id, s.first_name, s.last_name
     FROM students s
     INNER JOIN student_class_assignments sca ON sca.student_id=s.id
     WHERE sca.class_id=? AND sca.is_active=1
     ORDER BY s.last_name ASC, s.first_name ASC"
  );
  $st->execute([$classId]);
  $students = $st->fetchAll(PDO::FETCH_ASSOC);
  $studentIds = array_map(static fn($row)=>(int)($row['id'] ?? 0), $students ?: []);

  $progress = $students
    ? build_student_child_entry_progress($pdo, $students, $templateId, $schoolYear, $periodLabel, $scopes, $groupUnlockInfo)
    : [];
  $statusMap = $studentIds ? load_child_status_map($pdo, $studentIds, $periodLabel, $templateId, $schoolYear) : [];
  foreach ($progress as &$row) {
    $row['child_status'] = $statusMap[(int)($row['student_id'] ?? 0)] ?? null;
  }
  unset($row);

  $reportMap = $studentIds
    ? load_report_instance_map_for_template($pdo, $studentIds, $templateId, $schoolYear, $periodLabel)
    : [];
  $scopeProgress = ($scopes && $studentIds)
    ? build_child_group_progress($pdo, $scopes, $studentIds, $reportMap)
    : [];

  return ['students' => $students, 'progress' => $progress, 'scope_progress' => $scopeProgress];
}

function normalize_delegate_student_display(string $value): string {
  $value = strtolower(trim($value));
  return in_array($value, ['groups', 'items', 'beginner'], true) ? $value : 'groups';
}

function render_delegate_self_assessment_page(PDO $pdo, array $user, array $class, int $classId, int $userId): never {
  $periodLabel = normalize_class_period_label($class['period_label'] ?? 'Standard');
  $schoolYear = trim((string)($class['school_year'] ?? ''));
  if ($schoolYear === '') $schoolYear = (string)(app_config()['app']['default_school_year'] ?? '');
  $activeTemplate = get_active_template($pdo, $classId);
  $templateId = (int)($activeTemplate['id'] ?? 0);
  $scopes = $templateId > 0
    ? load_delegate_child_scopes($pdo, $userId, $classId, $templateId, $schoolYear, $periodLabel, ui_lang())
    : [];
  $err = '';
  $ok = '';

  if ($_SERVER['REQUEST_METHOD'] === 'GET' && (string)($_GET['action'] ?? '') === 'student_progress') {
    $unlocks = ($templateId > 0 && $schoolYear !== '')
      ? load_child_group_unlocks($pdo, $classId, $schoolYear, $periodLabel)
      : ['active' => false, 'map' => []];
    $data = $templateId > 0
      ? delegate_self_assessment_data($pdo, $classId, $templateId, $schoolYear, $periodLabel, $scopes, $unlocks)
      : ['progress' => []];
    students_json_out(['ok' => true, 'students' => $data['progress'] ?? [], 'server_time' => date(DATE_ATOM)]);
  }

  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');
    try {
      if (!in_array($action, ['delegate_self_assessment_prepare', 'delegate_self_assessment_lock', 'delegate_self_assessment_reset_incomplete', 'delegate_self_assessment_scopes', 'delegate_self_assessment_display', 'delegate_self_assessment_display_demo', 'delegate_generate_login'], true)) {
        throw new RuntimeException(t('teacher.delegate_self_assessment.error_action', 'Diese Aktion ist für Delegierte nicht erlaubt.'));
      }
      if ($action !== 'delegate_generate_login' && (!$activeTemplate || !$scopes)) {
        throw new RuntimeException(t('teacher.delegate_self_assessment.error_no_fields', 'In den delegierten Bereichen sind keine Schülerfelder verfügbar.'));
      }

      if ($action === 'delegate_generate_login') {
        $codes = delegate_generate_missing_student_logins($pdo, $classId);
        audit('delegate_self_assessment_generate_login', $userId, ['class_id'=>$classId] + $codes);
        $ok = strtr(t('teacher.delegate_self_assessment.codes_created', 'Zugangscodes erstellt: {generated}; bereits vorhanden: {skipped}.'), [
          '{generated}' => (string)$codes['generated'],
          '{skipped}' => (string)$codes['skipped'],
        ]);
      } elseif ($action === 'delegate_self_assessment_lock') {
        save_delegate_child_scope_unlocks($pdo, $classId, $templateId, $schoolYear, $periodLabel, $userId, $scopes, []);
        $locked = lock_or_unlock_class($pdo, $templateId, $classId, $schoolYear, $periodLabel, $userId, 'lock');
        audit('delegate_self_assessment_lock', $userId, [
          'class_id'=>$classId,
          'template_id'=>$templateId,
          'scopes'=>array_keys($scopes),
          'reports_locked'=>$locked,
        ]);
        $ok = strtr(t('teacher.delegate_self_assessment.locked', 'Schülereingaben gesperrt: {locked} Berichte. Gespeicherte Antworten bleiben erhalten.'), [
          '{locked}' => (string)$locked,
        ]);
      } elseif ($action === 'delegate_self_assessment_reset_incomplete') {
        $reopened = reopen_incomplete_submitted_reports_for_class($pdo, $templateId, $classId, $schoolYear, $periodLabel);
        audit('delegate_self_assessment_reset_incomplete', $userId, [
          'class_id'=>$classId,
          'template_id'=>$templateId,
          'reports_reopened'=>$reopened,
        ]);
        $ok = strtr(t('teacher.delegate_self_assessment.reset_incomplete_done', 'Unvollständige Abgaben wurden wieder geöffnet: {count} Berichte.'), [
          '{count}' => (string)$reopened,
        ]);
      } elseif ($action === 'delegate_self_assessment_display' || $action === 'delegate_self_assessment_display_demo') {
        $displayMode = normalize_delegate_student_display((string)($_POST['student_wizard_display'] ?? 'groups'));
        $syllableColoring = (int)($_POST['syllable_coloring_enabled'] ?? 0) === 1 ? 1 : 0;
        $pdo->prepare("UPDATE classes SET student_wizard_display=?, syllable_coloring_enabled=? WHERE id=?")
          ->execute([$displayMode, $syllableColoring, $classId]);
        $class['student_wizard_display'] = $displayMode;
        $class['syllable_coloring_enabled'] = $syllableColoring;
        audit('delegate_self_assessment_display', $userId, [
          'class_id'=>$classId,
          'student_wizard_display'=>$displayMode,
          'syllable_coloring_enabled'=>$syllableColoring,
        ]);
        if ($action === 'delegate_self_assessment_display_demo') {
          redirect('teacher/student_demo.php?class_id=' . $classId
            . '&display_mode=' . rawurlencode($displayMode)
            . '&syllable_coloring_enabled=' . ($syllableColoring === 1 ? '1' : '0'));
        }
        $ok = t('teacher.delegate_self_assessment.display_saved', 'Die Darstellung für diesen Durchlauf wurde gespeichert.');
      } elseif ($action === 'delegate_self_assessment_scopes') {
        $selected = $_POST['group_unlocks'] ?? [];
        $selected = is_array($selected) ? $selected : [];
        save_delegate_child_scope_unlocks($pdo, $classId, $templateId, $schoolYear, $periodLabel, $userId, $scopes, $selected);
        audit('delegate_self_assessment_scopes', $userId, [
          'class_id'=>$classId,
          'scope_keys'=>array_values(array_intersect(array_keys($scopes), array_map('strval', $selected))),
        ]);
        $ok = t('teacher.delegate_self_assessment.scopes_saved', 'Die Freigaben der delegierten Bereiche wurden gespeichert.');
      } else {
        $selected = $_POST['group_unlocks'] ?? [];
        $selected = is_array($selected) ? $selected : [];
        $selected = array_values(array_intersect(array_keys($scopes), array_map('strval', $selected)));
        $created = ensure_reports_for_class($pdo, $templateId, $classId, $schoolYear, $periodLabel, $userId, false);
        save_delegate_child_scope_unlocks($pdo, $classId, $templateId, $schoolYear, $periodLabel, $userId, $scopes, $selected);
        $unlocked = lock_or_unlock_class($pdo, $templateId, $classId, $schoolYear, $periodLabel, $userId, 'unlock');
        $codes = delegate_generate_missing_student_logins($pdo, $classId);
        audit('delegate_self_assessment_prepare', $userId, [
          'class_id'=>$classId,
          'template_id'=>$templateId,
          'scopes'=>$selected,
          'reports_created'=>$created,
          'reports_unlocked'=>$unlocked,
          'codes_generated'=>$codes['generated'],
        ]);
        $ok = strtr(t('teacher.delegate_self_assessment.prepared', 'Selbsteinschätzung vorbereitet: {reports} Berichte neu, {unlocked} freigegeben, {codes} Zugangscodes neu.'), [
          '{reports}' => (string)$created,
          '{unlocked}' => (string)$unlocked,
          '{codes}' => (string)$codes['generated'],
        ]);
      }
    } catch (Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      $err = $e->getMessage();
    }
  }

  $unlocks = ($templateId > 0 && $schoolYear !== '')
    ? load_child_group_unlocks($pdo, $classId, $schoolYear, $periodLabel)
    : ['active' => false, 'map' => []];
  $pageData = $templateId > 0
    ? delegate_self_assessment_data($pdo, $classId, $templateId, $schoolYear, $periodLabel, $scopes, $unlocks)
    : ['students'=>[], 'progress'=>[], 'scope_progress'=>[]];
  $progressMap = [];
  foreach ($pageData['progress'] as $row) $progressMap[(int)($row['student_id'] ?? 0)] = $row;
  $studentDisplay = normalize_delegate_student_display((string)($class['student_wizard_display'] ?? 'groups'));
  $syllableColoring = (int)($class['syllable_coloring_enabled'] ?? 0) === 1;

  $title = t('teacher.delegate_self_assessment.title', 'Selbsteinschätzung durchführen');
  render_teacher_header($title . ' – ' . class_display($class));
  ?>
  <div class="card">
    <div class="row-actions" style="float:right;">
      <a class="btn secondary" href="<?=h(url('teacher/delegations.php'))?>"><?=h(t('teacher.delegate_self_assessment.back', '← zurück zu den Delegationen'))?></a>
    </div>
    <h1><?=h($title)?></h1>
    <p class="muted"><?=h((string)$class['school_year'])?> · <?=h(period_label_display($class['period_label'] ?? 'Standard'))?> · <?=h(class_display($class))?></p>
  </div>

  <?php if ($err): ?><div class="alert danger"><strong><?=h($err)?></strong></div><?php endif; ?>
  <?php if ($ok): ?><div class="alert success"><strong><?=h($ok)?></strong></div><?php endif; ?>

  <div class="card">
    <h2><?=h(t('teacher.delegate_self_assessment.scope_title', 'Eingeschränkter Delegationszugriff'))?></h2>
    <p><?=h(t('teacher.delegate_self_assessment.scope_hint', 'Du kannst die Selbsteinschätzung nur für deine aktuell delegierten Bereiche vorbereiten, freigeben und verfolgen. Schülerstammdaten, Klassenzuordnungen, Fehltage und weitere Schüleraktionen können hier nicht bearbeitet werden.'))?></p>
    <?php if (!$activeTemplate): ?>
      <div class="alert"><?=h(t('teacher.students.no_active_template', 'Kein aktives Template – Kinder-Eingabe kann nicht gesteuert werden.'))?></div>
    <?php elseif (!$scopes): ?>
      <div class="alert"><?=h(t('teacher.delegate_self_assessment.no_scopes', 'In deinen delegierten Bereichen sind keine Felder für die Selbsteinschätzung vorhanden.'))?></div>
    <?php else: ?>
      <div class="actions" style="justify-content:flex-start; flex-wrap:wrap;">
        <button class="btn primary" type="submit" form="delegateScopeForm" name="action" value="delegate_self_assessment_prepare" onclick="return confirm('<?=h(t('teacher.delegate_self_assessment.prepare_confirm', 'Die aktuell eingestellten delegierten Bereiche jetzt exklusiv für die Schüler freigeben und alle anderen Kategorien sperren? Fehlende Berichte und Zugangscodes werden angelegt.'))?>');"><?=h(t('teacher.delegate_self_assessment.prepare', 'Vorbereiten und freigeben'))?></button>
        <a class="btn primary" href="<?=h(url('teacher/qr_print.php?class_id=' . (int)$classId))?>" target="_blank"><?=h(t('teacher.students.print_qr', 'QR-Codes drucken'))?></a>
        <form method="post" style="margin:0;">
          <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
          <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">
          <input type="hidden" name="action" value="delegate_generate_login">
          <button class="btn secondary" type="submit"><?=h(t('teacher.delegate_self_assessment.create_codes', 'Fehlende Zugangscodes erstellen'))?></button>
        </form>
        <form method="post" style="margin:0;">
          <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
          <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">
          <input type="hidden" name="action" value="delegate_self_assessment_lock">
          <button class="btn danger" type="submit" onclick="return confirm('<?=h(t('teacher.delegate_self_assessment.lock_confirm', 'Schülereingaben für die gesamte Klasse jetzt sperren? Gespeicherte Antworten bleiben erhalten.'))?>');"><?=h(t('teacher.delegate_self_assessment.lock', 'Schülereingaben sperren'))?></button>
        </form>
        <form method="post" style="margin:0;">
          <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
          <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">
          <input type="hidden" name="action" value="delegate_self_assessment_reset_incomplete">
          <button class="btn secondary" type="submit" onclick="return confirm('<?=h(t('teacher.delegate_self_assessment.reset_incomplete_confirm', 'Abgegeben-Status für unvollständige Berichte zurücksetzen? Gespeicherte Antworten bleiben erhalten.'))?>');"><?=h(t('teacher.delegate_self_assessment.reset_incomplete', 'Unvollständige Abgaben öffnen'))?></button>
        </form>
      </div>
    <?php endif; ?>
  </div>

  <?php if ($activeTemplate && $scopes): ?>
  <div class="card">
    <h2><?=h(t('teacher.delegate_self_assessment.display_title', 'Darstellung für diesen Durchlauf'))?></h2>
    <p class="muted"><?=h(t('teacher.delegate_self_assessment.display_hint', 'Ansicht und Silbenschrift werden unabhängig voneinander eingestellt. Die Auswahl gilt während dieses Durchlaufs für alle Schüler dieser Klasse und kann vor dem nächsten Durchlauf wieder geändert werden.'))?></p>
    <form method="post">
      <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
      <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">
      <div style="display:grid; gap:10px; max-width:760px;">
        <label class="panel" style="padding:12px; cursor:pointer;"><input type="radio" name="student_wizard_display" value="groups" <?=$studentDisplay === 'groups' ? 'checked' : ''?>> <strong><?=h(t('teacher.classes.wizard.groups', 'Gruppen'))?></strong><br><span class="muted"><?=h(t('student_demo.view.groups_hint', 'Mehrere Kompetenzen einer Kategorie gemeinsam anzeigen.'))?></span></label>
        <label class="panel" style="padding:12px; cursor:pointer;"><input type="radio" name="student_wizard_display" value="items" <?=$studentDisplay === 'items' ? 'checked' : ''?>> <strong><?=h(t('teacher.classes.wizard.items', 'Items'))?></strong><br><span class="muted"><?=h(t('student_demo.view.items_hint', 'Kompetenzen einzeln Schritt für Schritt anzeigen.'))?></span></label>
        <label class="panel" style="padding:12px; cursor:pointer;"><input type="radio" name="student_wizard_display" value="beginner" <?=$studentDisplay === 'beginner' ? 'checked' : ''?>> <strong><?=h(t('teacher.classes.wizard.beginner', 'Leseanfänger'))?></strong><br><span class="muted"><?=h(t('student_demo.view.beginner_hint', 'Große, reduzierte Schrittansicht mit automatischer Vorlese-Unterstützung.'))?></span></label>
        <label class="panel" style="padding:12px; cursor:pointer;"><input type="checkbox" name="syllable_coloring_enabled" value="1" <?=$syllableColoring ? 'checked' : ''?>> <strong><?=h(t('teacher.delegate_self_assessment.syllable_label', 'Silbenschrift verwenden'))?></strong><br><span class="muted"><?=h(t('teacher.delegate_self_assessment.syllable_hint', 'Färbt erkannte deutsche Silben abwechselnd blau und rot; unabhängig von der gewählten Ansicht.'))?></span></label>
      </div>
      <div class="actions" style="justify-content:flex-start; margin-top:12px;">
        <button class="btn primary" type="submit" name="action" value="delegate_self_assessment_display"><?=h(t('teacher.delegate_self_assessment.save_display', 'Darstellung speichern'))?></button>
        <button class="btn secondary" type="submit" name="action" value="delegate_self_assessment_display_demo"><?=h(t('teacher.delegate_self_assessment.demo', 'Schüleransicht testen'))?></button>
      </div>
    </form>
  </div>

  <div class="card">
    <h2><?=h(t('teacher.delegate_self_assessment.areas', 'Delegierte Bereiche für Schüler'))?></h2>
    <p class="muted"><?=h(t('teacher.delegate_self_assessment.areas_hint', 'Nur die hier ausgewählten Kategorien sind für die Schüler freigegeben. Alle übrigen Gruppen und Untergruppen werden gesperrt.'))?></p>
    <form method="post" id="delegateScopeForm">
      <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
      <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">
      <table class="table">
        <thead><tr>
          <th><?=h(t('teacher.students.child_group_col_name', 'Kategorie'))?></th>
          <th><?=h(t('teacher.students.child_group_col_unlock', 'Freigabe'))?></th>
          <th><?=h(t('teacher.students.child_group_col_progress', 'Bearbeitungsstand'))?></th>
          <th><?=h(t('teacher.students.child_group_col_fields', 'Felder'))?></th>
        </tr></thead>
        <tbody>
        <?php foreach ($scopes as $scopeKey => $scope):
          $isUnlocked = !($unlocks['active'] ?? false) || app_child_scope_unlocked($unlocks['map'] ?? [], (string)$scopeKey);
          $scopeProgress = $pageData['scope_progress'][$scopeKey] ?? ['students_done'=>0,'students_total'=>0,'students_percent'=>null];
          $percent = $scopeProgress['students_percent'] !== null ? (string)$scopeProgress['students_percent'] : '–';
        ?>
          <tr>
            <td><strong><?=h((string)($scope['title'] ?? $scopeKey))?></strong></td>
            <td><label style="display:flex; gap:8px; align-items:center;"><input type="checkbox" name="group_unlocks[]" value="<?=h((string)$scopeKey)?>" <?=$isUnlocked ? 'checked' : ''?>> <span><?=h($isUnlocked ? t('teacher.students.child_group_unlocked', 'freigegeben') : t('teacher.students.child_group_locked', 'gesperrt'))?></span></label></td>
            <td><?=h((string)($scopeProgress['students_done'] ?? 0))?> / <?=h((string)($scopeProgress['students_total'] ?? 0))?> <span class="muted small">(<?=h($percent)?> %)</span></td>
            <td><?=h((string)count($scope['field_ids'] ?? []))?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <div class="actions" style="justify-content:flex-start; margin-top:12px;"><button class="btn primary" type="submit" name="action" value="delegate_self_assessment_scopes"><?=h(t('teacher.delegate_self_assessment.save_areas', 'Freigaben speichern'))?></button></div>
    </form>
  </div>
  <?php endif; ?>

  <div class="card">
    <h2><?=h(t('teacher.delegate_self_assessment.progress', 'Fortschritt der Schüler'))?></h2>
    <?php if (!$pageData['students']): ?>
      <p class="muted"><?=h(t('teacher.students.none', 'Noch keine Schüler in dieser Klasse.'))?></p>
    <?php else: ?>
      <table class="table">
        <thead><tr><th><?=h(t('teacher.students.col_name', 'Name'))?></th><th><?=h(t('teacher.students.col_child_status', 'Kinder-Status'))?></th><th><?=h(t('teacher.students.col_child_progress', 'Fortschritt'))?></th></tr></thead>
        <tbody>
        <?php foreach ($pageData['students'] as $student):
          $sid = (int)($student['id'] ?? 0);
          $prog = $progressMap[$sid] ?? ['completed'=>0,'total'=>0,'percent'=>0,'status'=>'no_fields','child_status'=>null];
          $progStatus = (string)($prog['status'] ?? 'no_fields');
          $progLabel = match ($progStatus) {
            'complete' => t('teacher.students.progress_complete', 'fertig'),
            'in_progress' => t('teacher.students.progress_in_progress', 'in Bearbeitung'),
            'not_started' => t('teacher.students.progress_not_started', 'noch nicht begonnen'),
            default => t('teacher.students.progress_no_fields', 'keine freigegebenen Felder'),
          };
          $percent = max(0, min(100, (int)($prog['percent'] ?? 0)));
        ?>
          <tr>
            <td><?=h((string)$student['last_name'])?>, <?=h((string)$student['first_name'])?></td>
            <td><span data-child-status="<?=h((string)$sid)?>"><?=child_status_badge($prog['child_status'] ?? null, $progStatus)?></span></td>
            <td>
              <div class="student-progress" data-student-progress="<?=h((string)$sid)?>" data-status="<?=h($progStatus)?>">
                <div class="student-progress-meta"><span data-progress-percent><?=h((string)$percent)?>%</span><span data-progress-count><?=h((string)(int)($prog['completed'] ?? 0))?>/<?=h((string)(int)($prog['total'] ?? 0))?></span></div>
                <div class="student-progress-track"><div class="student-progress-fill" style="width:<?=h((string)$percent)?>%;"></div></div>
                <div class="student-progress-label" data-progress-status><?=h($progLabel)?></div>
              </div>
              <?php $progressItems = is_array($prog['items'] ?? null) ? $prog['items'] : []; ?>
                <details class="student-item-progress" data-item-progress="<?=h((string)$sid)?>" <?=$progressItems ? '' : 'hidden'?>>
                  <summary data-item-progress-summary="<?=h((string)$sid)?>"><?=h(strtr(t('teacher.students.items_summary', 'Einzel-Items: {completed}/{total}'), [
                    '{completed}' => (string)(int)($prog['completed'] ?? 0),
                    '{total}' => (string)count($progressItems),
                  ]))?></summary>
                  <ul data-item-progress-list="<?=h((string)$sid)?>">
                    <?php foreach ($progressItems as $item):
                      $itemId = (int)($item['id'] ?? 0);
                      $itemComplete = !empty($item['complete']);
                      $itemLabel = trim((string)($item['scope_title'] ?? ''));
                      if ($itemLabel !== '') $itemLabel .= ' – ';
                      $itemLabel .= (string)($item['label'] ?? ('#' . $itemId));
                    ?>
                      <li data-student-item="<?=h($sid . ':' . $itemId)?>" data-complete="<?=$itemComplete ? '1' : '0'?>">
                        <span class="student-item-state" data-item-state aria-label="<?=h($itemComplete ? t('teacher.students.item_done', 'erledigt') : t('teacher.students.item_open', 'offen'))?>"><?=$itemComplete ? '✓' : '○'?></span>
                        <span><?=h($itemLabel)?></span>
                      </li>
                    <?php endforeach; ?>
                  </ul>
                </details>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
  <style>
  .student-progress{min-width:180px}.student-progress-meta{display:flex;justify-content:space-between;gap:8px;font-size:12px;color:#475569;margin-bottom:4px}.student-progress-track{height:8px;background:#e5e7eb;border-radius:999px;overflow:hidden}.student-progress-fill{height:100%;background:#2563eb;transition:width .25s ease}.student-progress[data-status="complete"] .student-progress-fill{background:#16a34a}.student-progress[data-status="not_started"] .student-progress-fill,.student-progress[data-status="no_fields"] .student-progress-fill{background:#94a3b8}.student-progress-label{margin-top:4px;font-size:12px;color:#64748b}.student-item-progress{margin-top:8px;font-size:12px}.student-item-progress summary{cursor:pointer;color:#334155}.student-item-progress ul{list-style:none;margin:6px 0 0;padding:0;display:grid;gap:4px}.student-item-progress li{display:flex;gap:6px;align-items:flex-start;color:#64748b}.student-item-progress li[data-complete="1"]{color:#166534}.student-item-state{display:inline-flex;min-width:16px;font-weight:700}
  </style>
  <script>
  (() => {
    const progressUrl = <?=json_encode(url('teacher/students.php?class_id=' . (int)$classId . '&action=student_progress'))?>;
    const labels = <?=json_encode([
      'complete'=>t('teacher.students.progress_complete', 'fertig'),
      'in_progress'=>t('teacher.students.progress_in_progress', 'in Bearbeitung'),
      'not_started'=>t('teacher.students.progress_not_started', 'noch nicht begonnen'),
      'no_fields'=>t('teacher.students.progress_no_fields', 'keine freigegebenen Felder'),
    ], JSON_UNESCAPED_UNICODE)?>;
    const childLabels = <?=json_encode([
      'submitted'=>t('teacher.students.child_status_submitted', 'Abgegeben'),
      'in_progress'=>t('teacher.students.child_status_in_progress', 'In Bearbeitung'),
      'not_started'=>t('teacher.students.child_status_not_started', 'Noch nicht begonnen'),
      'not_released'=>t('teacher.students.child_status_not_released', 'Nicht freigegeben'),
    ], JSON_UNESCAPED_UNICODE)?>;
    const itemLabels = <?=json_encode([
      'summary'=>t('teacher.students.items_summary', 'Einzel-Items: {completed}/{total}'),
      'done'=>t('teacher.students.item_done', 'erledigt'),
      'open'=>t('teacher.students.item_open', 'offen'),
    ], JSON_UNESCAPED_UNICODE)?>;
    const refreshEveryMs = 2000;
    function childView(status, progress){ if(status==='submitted'||status==='final')return['submitted','success']; if(status==='draft')return[(progress==='in_progress'||progress==='complete')?'in_progress':'not_started',(progress==='in_progress'||progress==='complete')?'blue':'warn']; return['not_released','danger']; }
    function apply(row){
      const el=document.querySelector(`[data-student-progress="${CSS.escape(String(row.student_id))}"]`); if(!el)return;
      const status=String(row.status||'no_fields'), pct=Math.max(0,Math.min(100,Number(row.percent||0)));
      el.dataset.status=status; el.querySelector('[data-progress-percent]').textContent=`${pct}%`; el.querySelector('[data-progress-count]').textContent=`${Number(row.completed||0)}/${Number(row.total||0)}`; el.querySelector('.student-progress-fill').style.width=`${pct}%`; el.querySelector('[data-progress-status]').textContent=labels[status]||labels.no_fields;
      if(Array.isArray(row.items)){
        const items=row.items, done=items.reduce((sum,item)=>sum+(item.complete?1:0),0);
        const details=document.querySelector(`[data-item-progress="${CSS.escape(String(row.student_id))}"]`);
        const summary=document.querySelector(`[data-item-progress-summary="${CSS.escape(String(row.student_id))}"]`);
        const list=document.querySelector(`[data-item-progress-list="${CSS.escape(String(row.student_id))}"]`);
        if(details)details.hidden=items.length===0;
        if(summary)summary.textContent=itemLabels.summary.replace('{completed}',String(done)).replace('{total}',String(items.length));
        if(list){
          list.textContent='';
          items.forEach(item=>{
            const complete=Boolean(item.complete), li=document.createElement('li'), state=document.createElement('span'), label=document.createElement('span');
            li.dataset.studentItem=`${row.student_id}:${item.id}`;li.dataset.complete=complete?'1':'0';
            state.className='student-item-state';state.dataset.itemState='';state.textContent=complete?'✓':'○';state.setAttribute('aria-label',complete?itemLabels.done:itemLabels.open);
            const scope=String(item.scope_title||'').trim(), text=String(item.label||`#${item.id}`);label.textContent=scope?`${scope} – ${text}`:text;
            li.append(state,label);list.append(li);
          });
        }
      }
      const holder=document.querySelector(`[data-child-status="${CSS.escape(String(row.student_id))}"]`); if(holder){const [key,badge]=childView(String(row.child_status||''),status);holder.innerHTML=`<span class="badge ${badge}">${childLabels[key]||key}</span>`;}
    }
    let refreshInFlight = false;
    async function refresh(){
      if (refreshInFlight) return;
      refreshInFlight = true;
      try {
        const requestUrl=progressUrl+(progressUrl.includes('?')?'&':'?')+'_='+Date.now();
        const res=await fetch(requestUrl,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
        if(!res.ok)return;
        const data=await res.json();
        if(data&&Array.isArray(data.students)){
          data.students.forEach(app);
          document.documentElement.dataset.studentProgressRefreshedAt=String(Date.now());
        }
      } catch(e) {
        // Keep the current values visible; the next background tick retries.
      } finally {
        refreshInFlight = false;
      }
    }
    let refreshTimer = 0;
    function scheduleRefresh(delay = refreshEveryMs){
      if(refreshTimer)window.clearTimeout(refreshTimer);
      refreshTimer=window.setTimeout(async()=>{await refresh();scheduleRefresh(refreshEveryMs);},delay);
    }
    function refreshImmediately(){scheduleRefresh(0);}
    if(document.querySelector('[data-student-progress]')){
      refreshImmediately();
      document.addEventListener('visibilitychange', () => { if(!document.hidden)refreshImmediately(); });
      window.addEventListener('focus', refreshImmediately);
      window.addEventListener('pageshow', refreshImmediately);
      window.addEventListener('online', refreshImmediately);
    }
  })();
  </script>
  <?php
  render_teacher_footer();
  exit;
}

// POST actions: add, deactivate, copy, lock/unlock class
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  csrf_verify();
  $action = (string)($_POST['action'] ?? '');

  try {
    // class-wide child input lock/unlock
    if ($action === 'child_lock_class' || $action === 'child_unlock_class') {
      $tpl = get_active_template($pdo, $classId);
        if (!$tpl) throw new RuntimeException(t('teacher.students.error_no_active_template', 'Kein aktives Template gefunden.'));

      $templateId = (int)$tpl['id'];
      $schoolYear = (string)($class['school_year'] ?? '');
      if ($schoolYear === '') $schoolYear = (string)(app_config()['app']['default_school_year'] ?? '');

      $allowDeleteReports = ((int)($_POST['confirm_replace_reports'] ?? 0) === 1);
      ensure_reports_for_class($pdo, $templateId, $classId, $schoolYear, $periodLabel, $userId, $allowDeleteReports);

      $mode = ($action === 'child_lock_class') ? 'lock' : 'unlock';
      $changed = lock_or_unlock_class($pdo, $templateId, $classId, $schoolYear, $periodLabel, $userId, $mode);

      audit('teacher_child_' . $mode . '_class', $userId, [
        'class_id'=>$classId,
        'template_id'=>$templateId,
        'school_year'=>$schoolYear,
        'changed'=>$changed
      ]);

        if ($mode === 'lock') {
          $ok = strtr(t('teacher.students.ok_child_locked', 'Kinder-Eingabe gesperrt ({count} Reports).'), ['{count}' => (string)$changed]);
        } else {
          $ok = strtr(t('teacher.students.ok_child_unlocked', 'Kinder-Eingabe freigegeben ({count} Reports).'), ['{count}' => (string)$changed]);
        }
    }

    elseif ($action === 'child_reset_submitted_class') {
      $tpl = get_active_template($pdo, $classId);
      if (!$tpl) throw new RuntimeException(t('teacher.students.error_no_active_template', 'Kein aktives Template gefunden.'));

      $templateId = (int)$tpl['id'];
      $schoolYear = (string)($class['school_year'] ?? '');
      if ($schoolYear === '') $schoolYear = (string)(app_config()['app']['default_school_year'] ?? '');
      $changed = reset_submitted_reports_for_class($pdo, $templateId, $classId, $schoolYear, $periodLabel);

      audit('teacher_child_reset_submitted_class', $userId, [
        'class_id'=>$classId,
        'template_id'=>$templateId,
        'school_year'=>$schoolYear,
        'changed'=>$changed,
      ]);
      $ok = strtr(t('teacher.students.ok_child_reset_submitted', 'Abgegeben-Status zurückgesetzt ({count} Berichte).'), [
        '{count}' => (string)$changed,
      ]);
    }

    elseif ($action === 'create_missing_reports') {
      $tpl = get_active_template($pdo, $classId);
      if (!$tpl) throw new RuntimeException(t('teacher.students.error_no_active_template', 'Kein aktives Template gefunden.'));

      $templateId = (int)$tpl['id'];
      $schoolYear = (string)($class['school_year'] ?? '');
      if ($schoolYear === '') $schoolYear = (string)(app_config()['app']['default_school_year'] ?? '');

      $allowDeleteReports = ((int)($_POST['confirm_replace_reports'] ?? 0) === 1);
      $created = ensure_reports_for_class($pdo, $templateId, $classId, $schoolYear, $periodLabel, $userId, $allowDeleteReports);

      $ok = strtr(
        t('teacher.students.ok_missing_reports_created', 'Fehlende Berichte wurden erzeugt ({count} neu).'),
        ['{count}' => (string)$created]
      );
    }
    elseif ($action === 'child_group_unlocks') {
      $tpl = get_active_template($pdo, $classId);
      if (!$tpl) throw new RuntimeException(t('teacher.students.error_no_active_template', 'Kein aktives Template gefunden.'));

      $templateId = (int)$tpl['id'];
      $schoolYear = (string)($class['school_year'] ?? '');
      if ($schoolYear === '') $schoolYear = (string)(app_config()['app']['default_school_year'] ?? '');

      $lang = ui_lang();
      $groups = load_child_groups_for_template($pdo, $templateId, $lang);
      if (!$groups) throw new RuntimeException(t('teacher.students.error_no_child_groups', 'Keine Kategorien für Schülerfelder gefunden.'));

      $selected = $_POST['group_unlocks'] ?? [];
      $selected = is_array($selected) ? array_map('strval', $selected) : [];
      $selected = array_values(array_unique(array_filter(array_map('trim', $selected), fn($x)=>$x!=='')));
      $validKeys = array_keys($groups);
      $selected = array_values(array_intersect($selected, $validKeys));

      $pdo->beginTransaction();
      $classPeriodLabel = $periodLabel;
      $pdo->prepare(
        "DELETE FROM class_child_group_unlocks
         WHERE class_id=? AND school_year=? AND period_label=?"
      )->execute([$classId, $schoolYear, $classPeriodLabel]);

      $ins = $pdo->prepare(
        "INSERT INTO class_child_group_unlocks
         (class_id, school_year, period_label, group_key, is_unlocked, created_by_user_id, updated_by_user_id)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
      );
      foreach ($validKeys as $gk) {
        $isUnlocked = in_array($gk, $selected, true) ? 1 : 0;
        $ins->execute([$classId, $schoolYear, $classPeriodLabel, $gk, $isUnlocked, $userId, $userId]);
      }
      $pdo->commit();

      audit('teacher_child_group_unlocks_update', $userId, [
        'class_id' => $classId,
        'template_id' => $templateId,
        'school_year' => $schoolYear,
        'groups_total' => count($validKeys),
        'groups_unlocked' => count($selected),
      ]);

      $ok = t('teacher.students.ok_child_groups_updated', 'Kategorien wurden aktualisiert.');
    }

    elseif ($action === 'save_absences') {
      if (!$teacherAllowAbsenceEdit) {
        throw new RuntimeException(t('teacher.students.error_absence_edit_disabled', 'Die Bearbeitung der Fehltage wurde durch die Administration deaktiviert.'));
      }
      if (!db_has_table($pdo, 'student_period_absences')) {
        throw new RuntimeException(t('teacher.students.error_absence_table_missing', 'Fehltage-Tabelle ist nicht verfügbar.'));
      }
      $schoolYear = (string)($class['school_year'] ?? '');
      $period = (string)$periodLabel;
      if ($schoolYear === '') throw new RuntimeException(t('teacher.students.error_school_year_missing', 'Schuljahr fehlt.'));

      $input = $_POST['absences'] ?? [];
      if (!is_array($input)) $input = [];

      $st = $pdo->prepare("SELECT student_id AS id FROM student_class_assignments WHERE class_id=?");
      $st->execute([$classId]);
      $validIds = array_fill_keys(array_map(static fn($r)=>(int)$r['id'], $st->fetchAll(PDO::FETCH_ASSOC)), true);

      $up = $pdo->prepare(
        "INSERT INTO student_period_absences (student_id, class_id, school_year, period_label, absence_days_total, absence_days_unexcused)
         VALUES (?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
           class_id=VALUES(class_id),
           absence_days_total=VALUES(absence_days_total),
           absence_days_unexcused=VALUES(absence_days_unexcused),
           updated_at=CURRENT_TIMESTAMP"
      );

      $pdo->beginTransaction();
      foreach ($input as $sidRaw => $vals) {
        $sid = (int)$sidRaw;
        if ($sid <= 0 || !isset($validIds[$sid])) continue;
        $vals = is_array($vals) ? $vals : [];
        $total = read_non_negative_int_input($vals['total'] ?? '0', t('teacher.students.label_absence_days_total', 'Fehltage gesamt'));
        $unexcused = read_non_negative_int_input($vals['unexcused'] ?? '0', t('teacher.students.label_absence_days_unexcused', 'Fehltage unentschuldigt'));
        if ($unexcused > $total) {
          throw new RuntimeException(t('teacher.students.error_absence_unexcused_gt_total', 'Unentschuldigte Fehltage dürfen nicht größer als Fehltage gesamt sein.'));
        }
        $up->execute([$sid, $classId, $schoolYear, $period, $total, $unexcused]);
      }
      $pdo->commit();
      $ok = t('teacher.students.ok_absences_saved', 'Fehltage wurden gespeichert.');
    }

    elseif ($action === 'add') {
      $addFormValues = [
        'first_name' => trim((string)($_POST['first_name'] ?? '')),
        'last_name' => trim((string)($_POST['last_name'] ?? '')),
        'date_of_birth' => (string)($_POST['date_of_birth'] ?? ''),
        'email_student' => (string)($_POST['email_student'] ?? ''),
        'email_parent1' => (string)($_POST['email_parent1'] ?? ''),
        'email_parent2' => (string)($_POST['email_parent2'] ?? ''),
        'custom' => is_array($_POST['custom'] ?? null) ? $_POST['custom'] : [],
      ];
      $first = normalize_name((string)($addFormValues['first_name'] ?? ''));
      $last  = normalize_name((string)($addFormValues['last_name'] ?? ''));
      $dob   = normalize_date($addFormValues['date_of_birth'] ?? null);
      $emailStudent = read_email_input($addFormValues['email_student'] ?? null, t('teacher.students.label_email_student', 'E-Mail Kind'));
      $emailParent1 = read_email_input($addFormValues['email_parent1'] ?? null, t('teacher.students.label_email_parent1', 'E-Mail Parent 1'));
      $emailParent2 = read_email_input($addFormValues['email_parent2'] ?? null, t('teacher.students.label_email_parent2', 'E-Mail Parent 2'));
      $customInput = read_custom_field_input($customFields, $addFormValues['custom'] ?? []);

      if ($first === '' || $last === '') throw new RuntimeException(t('teacher.students.error_name_required', 'Vorname und Nachname sind erforderlich.'));
      if ($dob === null) throw new RuntimeException(t('teacher.students.error_dob_required', 'Geburtsdatum ist erforderlich.'));
      $existingStudentId = find_existing_student_id($pdo, $first, $last, $dob);
      if ($existingStudentId !== null) {
        if (student_is_assigned_to_class($pdo, $existingStudentId, $classId)) {
          throw new RuntimeException(t('teacher.students.error_duplicate_already_assigned', 'Dieser Schüler ist der Klasse bereits zugeordnet. Es wurde kein neues Profil angelegt.'));
        }
        queue_student_assignment_confirmation($classId, $existingStudentId);
        throw new RuntimeException(t('teacher.students.error_duplicate_student', 'Dublette erkannt: Ein Schüler mit gleichem Vorname, Nachname und Geburtsdatum existiert bereits. Bitte bestehendes Profil prüfen und die Zuordnung ausdrücklich bestätigen.'));
      }

      $ins = $pdo->prepare(
        "INSERT INTO students (master_student_id, identity_hash, class_id, first_name, last_name, date_of_birth, email_student, email_parent1, email_parent2, is_active)
         VALUES (NULL, ?, NULL, ?, ?, ?, ?, ?, ?, 1)"
      );
      $ins->execute([student_identity_hash($first, $last, $dob), $first, $last, $dob, $emailStudent, $emailParent1, $emailParent2]);
      $newId = (int)$pdo->lastInsertId();
      $pdo->prepare("UPDATE students SET master_student_id=? WHERE id=?")->execute([$newId, $newId]);
      assign_student_to_class($pdo, $newId, $classId, true);

      save_student_custom_values($pdo, $newId, $customInput, true);

        audit('teacher_student_add', $userId, ['class_id'=>$classId,'student_id'=>$newId]);
        $ok = t('teacher.students.ok_added', 'Schüler wurde angelegt.');
        $addFormValues = [
          'first_name' => '',
          'last_name' => '',
          'date_of_birth' => '',
          'email_student' => '',
          'email_parent1' => '',
          'email_parent2' => '',
          'custom' => [],
        ];
    }

    elseif ($action === 'confirm_duplicate_assignment') {
      $token = trim((string)($_POST['confirmation_token'] ?? ''));
      $pending = $_SESSION['pending_student_assignment_confirmations'] ?? [];
      $confirmation = is_array($pending) && isset($pending[$token]) && is_array($pending[$token])
        ? $pending[$token]
        : null;
      if (is_array($pending)) {
        unset($pending[$token]);
        $_SESSION['pending_student_assignment_confirmations'] = $pending;
      }
      if (!$confirmation || (int)($confirmation['expires_at'] ?? 0) < time()) {
        throw new RuntimeException(t('teacher.students.error_duplicate_confirmation_expired', 'Die Bestätigung ist abgelaufen. Bitte die Dublettenprüfung erneut auslösen.'));
      }
      if ((int)($confirmation['class_id'] ?? 0) !== $classId) {
        throw new RuntimeException(t('teacher.students.error_duplicate_confirmation_invalid', 'Die Bestätigung gehört nicht zu dieser Klasse.'));
      }
      $existingStudentId = app_canonical_student_id($pdo, (int)($confirmation['student_id'] ?? 0));
      if ($existingStudentId <= 0) {
        throw new RuntimeException(t('teacher.students.error_student_not_found', 'Schüler nicht gefunden.'));
      }
      assign_student_to_class($pdo, $existingStudentId, $classId, true);
      audit('teacher_student_duplicate_assignment_confirmed', $userId, [
        'class_id' => $classId,
        'student_id' => $existingStudentId,
      ]);
      $ok = t('teacher.students.ok_duplicate_assigned', 'Das bestehende Schülerprofil wurde nach ausdrücklicher Bestätigung der Klasse zugeordnet.');
    }

    elseif ($action === 'toggle_active') {
      $studentId = (int)($_POST['student_id'] ?? 0);
      if ($studentId <= 0) throw new RuntimeException(t('teacher.students.error_invalid_student', 'Ungültige student_id.'));

      $q = $pdo->prepare("SELECT is_active FROM student_class_assignments WHERE student_id=? AND class_id=? LIMIT 1");
      $q->execute([$studentId, $classId]);
      $row = $q->fetch();
      if (!$row) throw new RuntimeException(t('teacher.students.error_student_not_found', 'Schüler nicht gefunden.'));

      $new = ((int)$row['is_active'] === 1) ? 0 : 1;
      $pdo->prepare("UPDATE student_class_assignments SET is_active=? WHERE student_id=? AND class_id=?")
        ->execute([$new, $studentId, $classId]);
      audit('teacher_student_toggle_active', $userId, ['class_id'=>$classId,'student_id'=>$studentId,'is_active'=>$new]);
      $ok = $new
          ? t('teacher.students.ok_reactivated', 'Schüler wurde reaktiviert.')
          : t('teacher.students.ok_deactivated', 'Schüler wurde deaktiviert.');
    }

    elseif ($action === 'delete_student') {
      $studentId = (int)($_POST['student_id'] ?? 0);
      if ($studentId <= 0) throw new RuntimeException(t('teacher.students.error_invalid_student', 'Ungültige student_id.'));

      $q = $pdo->prepare("SELECT student_id FROM student_class_assignments WHERE student_id=? AND class_id=? LIMIT 1");
      $q->execute([$studentId, $classId]);
      if (!$q->fetch()) throw new RuntimeException(t('teacher.students.error_student_not_found', 'Schüler nicht gefunden.'));

      unassign_student_from_class($pdo, $studentId, $classId);
      $reportIds = [];

      audit('teacher_student_delete', $userId, [
        'class_id' => $classId,
        'student_id' => $studentId,
        'reports_deleted' => count($reportIds),
        'values_deleted' => 0,
      ]);

      $ok = t('teacher.students.ok_deleted', 'Schüler wurde aus der Klasse entfernt. Das zentrale Profil und vorhandene Berichte bleiben erhalten.');
    }

    elseif ($action === 'import_csv') {
      if (empty($_FILES['csv_file']) || !isset($_FILES['csv_file']['tmp_name'])) {
        throw new RuntimeException(t('teacher.students.error_no_csv', 'Bitte CSV-Datei auswählen.'));
      }
      $tmpPath = (string)$_FILES['csv_file']['tmp_name'];
      if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        throw new RuntimeException(t('teacher.students.error_upload_failed', 'Upload fehlgeschlagen.'));
      }

      $rows = read_csv_assoc($tmpPath);
      if (!$rows) throw new RuntimeException(t('teacher.students.error_empty_csv', 'CSV ist leer oder konnte nicht gelesen werden.'));
      $studentListPreview = build_teacher_student_list_preview(
        $pdo,
        $rows,
        (string)($_FILES['csv_file']['name'] ?? 'CSV'),
        $customFields,
        $classId,
        $userId
      );
      $previewToken = (string)$studentListPreview['token'];
      $_SESSION['student_list_import_previews'][$previewToken] = $studentListPreview;
      $previewStats = (array)$studentListPreview['stats'];
      audit('teacher_students_import_preview', $userId, [
        'class_id' => $classId,
        'new' => (int)($previewStats['new'] ?? 0),
        'changed' => (int)($previewStats['changed'] ?? 0),
        'unchanged' => (int)($previewStats['unchanged'] ?? 0),
        'missing' => (int)($previewStats['missing'] ?? 0),
        'skipped' => (int)($previewStats['skipped'] ?? 0),
      ]);
    }

    elseif ($action === 'apply_student_list_import') {
      $previewToken = trim((string)($_POST['preview_token'] ?? ''));
      $preview = $_SESSION['student_list_import_previews'][$previewToken] ?? null;
      if (!is_array($preview)
          || (int)($preview['class_id'] ?? 0) !== $classId
          || (int)($preview['user_id'] ?? 0) !== $userId
          || (int)($preview['created_at'] ?? 0) < time() - 3600) {
        throw new RuntimeException(t('teacher.students.error_import_preview_expired', 'Die Abgleich-Vorschau ist abgelaufen. Bitte lade die Liste erneut hoch.'));
      }
      $studentListPreview = $preview;
      if ((int)($_POST['confirm_reconciliation'] ?? 0) !== 1) {
        throw new RuntimeException(t('teacher.students.error_import_confirmation', 'Bitte bestätige den Abgleich vor der Übernahme.'));
      }
      $importStats = apply_teacher_student_list_preview($pdo, $preview, $_POST, $classId);
      unset($_SESSION['student_list_import_previews'][$previewToken]);
      $studentListPreview = null;
      audit('teacher_students_import_csv', $userId, [
        'class_id' => $classId,
        'created' => $importStats['created'],
        'assigned_existing' => $importStats['assigned'],
        'updated' => $importStats['updated'],
        'kept' => $importStats['kept'],
        'removed_from_class' => $importStats['removed'],
        'assignments_removed' => $importStats['assignments_removed'],
        'skipped' => count((array)($preview['skipped'] ?? [])),
      ]);
      $ok = strtr(t('teacher.students.ok_import_reconciled', 'Schülerliste übernommen: {created} neu angelegt, {assigned} vorhandene Profile zugeordnet, {updated} aktualisiert, {kept} Änderungen beibehalten, bei {removed} Schülern Zuordnungen ab diesem Halbjahr entfernt.'), [
        '{created}' => (string)$importStats['created'],
        '{assigned}' => (string)$importStats['assigned'],
        '{updated}' => (string)$importStats['updated'],
        '{kept}' => (string)$importStats['kept'],
        '{removed}' => (string)$importStats['removed'],
      ]);
    }

    elseif ($action === 'generate_login') {
      $regen = (int)($_POST['regen'] ?? 0) === 1;

      $st = $pdo->prepare(
        "SELECT s.id, s.qr_token, s.login_code
         FROM students s
         INNER JOIN student_class_assignments sca ON sca.student_id=s.id
         WHERE sca.class_id=? AND sca.is_active=1
         ORDER BY s.last_name ASC, s.first_name ASC"
      );
      $st->execute([$classId]);
        $students = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$students) {
          $ok = t('teacher.students.ok_no_active_students', 'Keine aktiven Schüler in dieser Klasse.');
        } else {
        $pdo->beginTransaction();

        $upd = $pdo->prepare("UPDATE students SET qr_token=?, login_code=? WHERE id=?");
        $chkToken = $pdo->prepare("SELECT 1 FROM students WHERE qr_token=? LIMIT 1");
        $chkCode  = $pdo->prepare("SELECT 1 FROM students WHERE login_code=? LIMIT 1");

        $generated = 0;
        $skipped = 0;

        foreach ($students as $s) {
          $sid = (int)$s['id'];
          $hasToken = (string)($s['qr_token'] ?? '');
          $hasCode  = (string)($s['login_code'] ?? '');

          if (!$regen && $hasToken !== '' && $hasCode !== '') {
            $skipped++;
            continue;
          }

          $token = '';
          for ($i=0; $i<40; $i++) {
            $cand = random_student_token();
            $chkToken->execute([$cand]);
            if (!$chkToken->fetch()) { $token = $cand; break; }
          }
            if ($token === '') throw new RuntimeException(t('teacher.students.error_token_generation', 'Konnte keinen eindeutigen QR-Token erzeugen.'));

          $code = '';
          for ($i=0; $i<40; $i++) {
            $cand = random_login_code();
            $chkCode->execute([$cand]);
            if (!$chkCode->fetch()) { $code = $cand; break; }
          }
            if ($code === '') throw new RuntimeException(t('teacher.students.error_code_generation', 'Konnte keinen eindeutigen Login-Code erzeugen.'));

          $upd->execute([$token, $code, $sid]);
          $generated++;
        }

        $pdo->commit();

        audit('teacher_students_generate_login', $userId, [
          'class_id' => $classId,
          'regen' => $regen,
          'generated' => $generated,
          'skipped' => $skipped,
        ]);

          $ok = $regen
            ? strtr(t('teacher.students.ok_regenerated', 'Login-Codes/QR neu generiert: {generated} (unverändert: {skipped}).'), [
                '{generated}' => (string)$generated,
                '{skipped}' => (string)$skipped,
              ])
            : strtr(t('teacher.students.ok_generated', 'Login-Codes/QR erstellt: {generated} (bereits vorhanden: {skipped}).'), [
                '{generated}' => (string)$generated,
                '{skipped}' => (string)$skipped,
              ]);
        }
      }

    elseif ($action === 'copy_from') {
      $sourceClassId = (int)($_POST['source_class_id'] ?? 0);
      $exclude = $_POST['exclude_ids'] ?? [];
      if ($sourceClassId <= 0) throw new RuntimeException(t('teacher.students.error_missing_source', 'Quelle fehlt.'));
      if (!is_array($exclude)) $exclude = [];

      if (!user_can_manage_class($pdo, $userId, $sourceClassId)) {
        throw new RuntimeException(t('teacher.students.error_source_forbidden', 'Keine Berechtigung für die Quellklasse.'));
      }

      $st = $pdo->prepare(
        "SELECT s.id, s.master_student_id, s.first_name, s.last_name, s.date_of_birth, s.email_student, s.email_parent1, s.email_parent2
         FROM students s
         INNER JOIN student_class_assignments sca ON sca.student_id=s.id
         WHERE sca.class_id=? AND sca.is_active=1
         ORDER BY s.last_name ASC, s.first_name ASC"
      );
      $st->execute([$sourceClassId]);
      $src = $st->fetchAll();

      $excludeIds = array_map('intval', $exclude);
      $excludeMap = array_flip($excludeIds);

      $pdo->beginTransaction();
      $checkAssignment = $pdo->prepare("SELECT 1 FROM student_class_assignments WHERE class_id=? AND student_id=? LIMIT 1");
      $insertAssignment = $pdo->prepare(
        "INSERT INTO student_class_assignments (student_id, class_id, is_active)
         VALUES (?, ?, 1)"
      );

      $sourceCount = count($src);
      $copied = 0;
      $skippedExcluded = 0;
      $skippedMissingDob = 0;
      $skippedExisting = 0;
      foreach ($src as $s) {
        $sid = (int)$s['id'];
        if (isset($excludeMap[$sid])) {
          $skippedExcluded++;
          continue;
        }
        if (empty($s['date_of_birth'])) {
          $skippedMissingDob++;
          continue;
        }

        $canonicalId = app_canonical_student_id($pdo, $sid);
        $checkAssignment->execute([$classId, $canonicalId]);
        if ($checkAssignment->fetchColumn()) {
          $skippedExisting++;
          continue;
        }
        $insertAssignment->execute([$canonicalId, $classId]);
        $copied++;
      }
      $pdo->commit();

      audit('teacher_students_copy', $userId, [
        'from_class_id'=>$sourceClassId,
        'to_class_id'=>$classId,
        'copied'=>$copied,
        'skipped_existing'=>$skippedExisting,
        'skipped_excluded'=>$skippedExcluded,
        'skipped_missing_dob'=>$skippedMissingDob,
        'exclude_ids'=>$excludeIds,
      ]);
      if ($sourceCount === 0) {
        $messageKey = 'teacher.students.ok_copied_no_source';
        $messageFallback = 'Keine Schüler übernommen. In der Quelle wurden keine aktiven Schüler gefunden.';
      } else {
        $messageKey = $copied > 0 ? 'teacher.students.ok_copied_detailed' : 'teacher.students.ok_copied_none';
        $messageFallback = $copied > 0
          ? 'Schüler übernommen: {copied}. Übersprungen: {existing} bereits vorhanden, {excluded} ausgeschlossen, {missing_dob} ohne Geburtsdatum.'
          : 'Keine Schüler übernommen. Übersprungen: {existing} bereits vorhanden, {excluded} ausgeschlossen, {missing_dob} ohne Geburtsdatum.';
      }
      $ok = strtr(t($messageKey, $messageFallback), [
        '{copied}' => (string)$copied,
        '{existing}' => (string)$skippedExisting,
        '{excluded}' => (string)$skippedExcluded,
        '{missing_dob}' => (string)$skippedMissingDob,
      ]);

    } elseif ($action === 'update') {
      $studentId = (int)($_POST['student_id'] ?? 0);
      if ($studentId <= 0) throw new RuntimeException(t('teacher.students.error_invalid_student', 'Ungültige student_id.'));

      $q = $pdo->prepare("SELECT student_id FROM student_class_assignments WHERE student_id=? AND class_id=? LIMIT 1");
      $q->execute([$studentId, $classId]);
      if (!$q->fetch()) throw new RuntimeException(t('teacher.students.error_student_not_found', 'Schüler nicht gefunden.'));

      $first = normalize_name((string)($_POST['first_name'] ?? ''));
      $last  = normalize_name((string)($_POST['last_name'] ?? ''));
      $dob   = normalize_date($_POST['date_of_birth'] ?? null);
      $emailStudent = read_email_input($_POST['email_student'] ?? null, t('teacher.students.label_email_student', 'E-Mail Kind'));
      $emailParent1 = read_email_input($_POST['email_parent1'] ?? null, t('teacher.students.label_email_parent1', 'E-Mail Parent 1'));
      $emailParent2 = read_email_input($_POST['email_parent2'] ?? null, t('teacher.students.label_email_parent2', 'E-Mail Parent 2'));
      $customInput = read_custom_field_input($customFields, $_POST['custom'] ?? []);

      if ($first === '' || $last === '') throw new RuntimeException(t('teacher.students.error_name_required', 'Vorname und Nachname sind erforderlich.'));
      if ($dob === null) throw new RuntimeException(t('teacher.students.error_dob_required', 'Geburtsdatum ist erforderlich.'));
      if (find_existing_student_id($pdo, $first, $last, $dob, $studentId) !== null) {
        throw new RuntimeException(t('teacher.students.error_duplicate_student', 'Schüler mit gleichem Namen und Geburtsdatum existiert bereits.'));
      }

      $upd = $pdo->prepare(
        "UPDATE students
         SET first_name=?, last_name=?, date_of_birth=?, identity_hash=?, email_student=?, email_parent1=?, email_parent2=?
         WHERE id=?"
      );
      $upd->execute([$first, $last, $dob, student_identity_hash($first, $last, $dob), $emailStudent, $emailParent1, $emailParent2, $studentId]);
      save_student_custom_values($pdo, $studentId, $customInput, false);

      audit('teacher_student_update', $userId, ['class_id'=>$classId,'student_id'=>$studentId]);
      $ok = t('teacher.students.ok_updated', 'Schüler wurde aktualisiert.');
    }

  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $err = $e->getMessage();
  }
}

$pendingSession = $_SESSION['pending_student_assignment_confirmations'] ?? [];
if (!is_array($pendingSession)) $pendingSession = [];
$now = time();
foreach ($pendingSession as $token => $pendingRow) {
  if (!is_array($pendingRow) || (int)($pendingRow['expires_at'] ?? 0) < $now) {
    unset($pendingSession[$token]);
    continue;
  }
  if ((int)($pendingRow['class_id'] ?? 0) !== $classId) continue;
  $pendingStudentId = app_canonical_student_id($pdo, (int)($pendingRow['student_id'] ?? 0));
  if ($pendingStudentId <= 0 || student_is_assigned_to_class($pdo, $pendingStudentId, $classId)) {
    unset($pendingSession[$token]);
    continue;
  }
  $stPendingStudent = $pdo->prepare("SELECT first_name, last_name, date_of_birth FROM students WHERE id=? LIMIT 1");
  $stPendingStudent->execute([$pendingStudentId]);
  $pendingStudent = $stPendingStudent->fetch(PDO::FETCH_ASSOC);
  if (!$pendingStudent) {
    unset($pendingSession[$token]);
    continue;
  }
  $pendingDuplicateAssignments[] = [
    'token' => (string)$token,
    'student_id' => $pendingStudentId,
    'name' => trim((string)$pendingStudent['first_name'] . ' ' . (string)$pendingStudent['last_name']),
    'date_of_birth' => (string)($pendingStudent['date_of_birth'] ?? ''),
  ];
}
$_SESSION['pending_student_assignment_confirmations'] = $pendingSession;

// Load students in this class
$st = $pdo->prepare(
  "SELECT s.id, s.first_name, s.last_name, s.date_of_birth, sca.is_active,
          s.email_student, s.email_parent1, s.email_parent2
   FROM students s
   INNER JOIN student_class_assignments sca ON sca.student_id=s.id
   WHERE sca.class_id=?
   ORDER BY s.last_name ASC, s.first_name ASC"
);
$st->execute([$classId]);
$students = $st->fetchAll();
$absenceMap = load_class_period_absence_map($pdo, $classId, (string)($class['school_year'] ?? ''), (string)$periodLabel);
$studentCustomValues = [];
if ($customFields && $students) {
  foreach ($students as $idx => $s) {
    $sid = (int)($s['id'] ?? 0);
    if ($sid <= 0) continue;
    $studentCustomValues[$sid] = student_custom_value_map($pdo, $sid);
    $students[$idx]['custom_values'] = $studentCustomValues[$sid];
  }
}
$studentsForJs = [];
foreach ($students as $s) {
  $sid = (int)($s['id'] ?? 0);
  if ($sid <= 0) continue;
  $studentsForJs[$sid] = [
    'id' => $sid,
    'first_name' => (string)($s['first_name'] ?? ''),
    'last_name' => (string)($s['last_name'] ?? ''),
    'date_of_birth' => (string)($s['date_of_birth'] ?? ''),
    'email_student' => (string)($s['email_student'] ?? ''),
    'email_parent1' => (string)($s['email_parent1'] ?? ''),
    'email_parent2' => (string)($s['email_parent2'] ?? ''),
    'custom' => $studentCustomValues[$sid] ?? [],
  ];
}

// Source classes for copy
if (($u['role'] ?? '') === 'admin') {
  $cs = $pdo->prepare("SELECT id, school_year, period_label, grade_level, label, name FROM classes WHERE id<>? ORDER BY school_year DESC, grade_level DESC, label ASC, name ASC");
  $cs->execute([$classId]);
  $sourceClasses = $cs->fetchAll();
} else {
  $cs = $pdo->prepare(
    "SELECT c.id, c.school_year, c.period_label, c.grade_level, c.label, c.name
     FROM classes c
     JOIN user_class_assignments uca ON uca.class_id=c.id
     WHERE uca.user_id=? AND c.id<>?
     ORDER BY c.school_year DESC, c.grade_level DESC, c.label ASC, c.name ASC"
  );
  $cs->execute([$userId, $classId]);
  $sourceClasses = $cs->fetchAll();
}

// Status overview + per-student status map
$activeTpl = get_active_template($pdo, $classId);
$tplIdForUi = $activeTpl ? (int)$activeTpl['id'] : 0;
$schoolYearUi = (string)($class['school_year'] ?? '');
if ($schoolYearUi === '') $schoolYearUi = (string)(app_config()['app']['default_school_year'] ?? '');

$counts = $tplIdForUi ? class_child_status_counts($pdo, $tplIdForUi, $classId, $schoolYearUi, $periodLabel) : ['draft'=>0,'locked'=>0,'submitted'=>0,'resettable_submitted'=>0,'total'=>0];

$studentIds = array_map(fn($r)=>(int)($r['id'] ?? 0), $students ?: []);
$childStatusMap = $tplIdForUi ? load_child_status_map($pdo, $studentIds, $periodLabel, $tplIdForUi, $schoolYearUi) : [];

$reportMap = $tplIdForUi ? load_report_instance_map($pdo, $studentIds, $periodLabel) : [];
$studentFormValueCounts = $students ? load_student_form_value_counts($pdo, $studentIds) : [];

$groupProgress = [];
$childGroups = $tplIdForUi ? load_child_groups_for_template($pdo, $tplIdForUi, ui_lang()) : [];
$groupUnlockInfo = ($tplIdForUi && $schoolYearUi !== '')
  ? load_child_group_unlocks($pdo, $classId, $schoolYearUi, $periodLabel)
  : ['active' => false, 'map' => []];
if ($childGroups && $studentIds && $tplIdForUi) {
  $groupReportMap = load_report_instance_map_for_template($pdo, $studentIds, $tplIdForUi, $schoolYearUi, $periodLabel);
  $groupProgress = build_child_group_progress($pdo, $childGroups, $studentIds, $groupReportMap);
}

$studentLiveProgress = ($tplIdForUi && $students)
  ? build_student_child_entry_progress($pdo, $students, $tplIdForUi, $schoolYearUi, $periodLabel, $childGroups, $groupUnlockInfo)
  : [];
$studentLiveProgressMap = [];
foreach ($studentLiveProgress as $row) {
  $studentLiveProgressMap[(int)($row['student_id'] ?? 0)] = $row;
}

$ai_enabled = ai_provider_enabled();

render_teacher_header(t('teacher.students.title', 'Schüler') . ' – ' . (string)$class['school_year'] . ' · ' . class_display($class));
?>

<div class="card">
    <div class="row-actions" style="float: right;">
    <a class="btn secondary" href="<?=h(url($toClassesUrl))?>"><?=h(t('teacher.students.back_to_classes', '← zurück zu den Klassen'))?></a>
  </div>
    
    <h1><?=h(t('teacher.students.class_heading', 'Klasse'))?> <?=h(class_display($class))?> <span class="muted">(<?=h((string)$class['school_year'])?> · <?=h(period_label_display($class['period_label'] ?? 'Standard'))?>)</span></h1>
</div>

<?php if ($err): ?><div class="alert danger"><strong><?=h($err)?></strong></div><?php endif; ?>
<?php if ($ok): ?><div class="alert success"><strong><?=h($ok)?></strong></div><?php endif; ?>
<?php if ($pendingDuplicateAssignments): ?>
  <div class="alert">
    <strong><?=h(t('teacher.students.duplicate_confirmation_heading', 'Dublette gefunden – Zuordnung bestätigen'))?></strong>
    <p><?=h(t('teacher.students.duplicate_confirmation_hint', 'Es wurde kein neues Profil angelegt. Prüfe den vorhandenen Schüler und bestätige nur dann die Zuordnung zu dieser Klasse.'))?></p>
    <?php foreach ($pendingDuplicateAssignments as $pendingDuplicate): ?>
      <form method="post" class="actions" style="justify-content:flex-start; margin-top:8px;">
        <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
        <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">
        <input type="hidden" name="action" value="confirm_duplicate_assignment">
        <input type="hidden" name="confirmation_token" value="<?=h((string)$pendingDuplicate['token'])?>">
        <span><strong><?=h((string)$pendingDuplicate['name'])?></strong> · <?=h(student_birth_date_display((string)$pendingDuplicate['date_of_birth']))?></span>
        <button class="btn primary" type="submit" onclick="return confirm('<?=h(t('teacher.students.duplicate_confirmation_confirm', 'Bestehendes Profil wirklich dieser Klasse zuordnen?'))?>');"><?=h(t('teacher.students.duplicate_confirmation_button', 'Bestehendes Profil zuordnen'))?></button>
      </form>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php if ($importSkippedDetails): ?>
  <div class="alert">
    <strong><?=h(t('teacher.students.import_skipped_title', 'Übersprungene Einträge:'))?></strong>
    <ul style="margin:6px 0 0 18px;">
      <?php foreach ($importSkippedDetails as $detail): ?>
        <li><?=h($detail['name'])?> — <?=h($detail['reason'])?></li>
      <?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>

<div class="card">
    <h2><?=h(t('teacher.students.card_access_codes', 'Schüler-Zugangscodes'))?></h2>
  <div class="actions" style="justify-content:flex-start; flex-wrap:wrap;">
    <a class="btn primary" href="<?=h(url('teacher/qr_print.php?class_id='.(int)$classId))?>" target="_blank"><?=h(t('teacher.students.print_qr', 'QR-Codes drucken'))?></a>

    <form method="post" style="display:inline-flex; gap:8px; align-items:center; margin:0;">
      <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
      <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">
      <input type="hidden" name="action" value="generate_login">
      <a class="btn secondary" type="submit" onclick="this.closest('form').submit(); return false;">
        <?=h(t('teacher.students.generate_logins', 'Login-Codes/QR erstellen'))?>
      </a>
    </form>

    <form method="post" style="display:inline-flex; gap:8px; align-items:center; margin:0;">
      <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
      <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">
      <input type="hidden" name="action" value="generate_login">
      <input type="hidden" name="regen" value="1">
      <a class="btn secondary" type="submit" onclick="if(confirm('<?=h(t('teacher.students.confirm_regenerate', 'Wirklich ALLE Login-Codes/QR neu generieren? Alte Ausdrucke sind dann ungültig.'))?>')) { this.closest('form').submit(); return false; }">
        <?=h(t('teacher.students.regenerate_logins', 'Neu generieren'))?>
      </a>
    </form>
  </div>
</div>

<div class="card">
  <h2 style="margin-top:0;"><?=h(t('teacher.students.child_entry_card', 'Kinder-Eingabe (Klasse)'))?></h2>
  <?php
    $canStartClassDemo = (int)$class['is_active'] === 1
      && count(array_filter($students, static fn($student) => (int)$student['is_active'] === 1)) > 0;
  ?>

  <?php if (!$activeTpl): ?>
    <div class="alert"><?=h(t('teacher.students.no_active_template', 'Kein aktives Template – Kinder-Eingabe kann nicht gesteuert werden.'))?></div>
  <?php else: ?>
    <p class="muted" style="margin:0 0 10px 0;">
      <?php
        echo h(strtr(
          t('teacher.students.child_status_intro', 'Status ({year}): Entwurf: {draft}, Gesperrt: {locked}, Abgegeben: {submitted}'),
          [
            '{year}' => $schoolYearUi,
            '{draft}' => (string)(int)$counts['draft'],
            '{locked}' => (string)(int)$counts['locked'],
            '{submitted}' => (string)(int)$counts['submitted'],
          ]
        ));
      ?>
    </p>

    <div class="actions" style="justify-content:flex-start; flex-wrap:wrap;">
      <?php if ($canStartClassDemo): ?>
        <form method="post" action="<?=h(url('teacher/student_demo.php'))?>" target="_blank" rel="noopener" style="margin:0;">
          <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
          <input type="hidden" name="class_id" value="<?=(int)$classId?>">
          <button class="btn secondary" type="submit" name="action" value="start_with_class_settings"><?=h(t('teacher.delegate_self_assessment.demo', 'Schüleransicht testen'))?></button>
        </form>
      <?php endif; ?>
      <form method="post" style="display:inline-flex; gap:8px; align-items:center; margin:0;">
        <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
        <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">
        <input type="hidden" name="action" value="child_unlock_class">
        <input type="hidden" name="confirm_replace_reports" value="1">
        <a class="btn primary" type="submit"onclick="if(confirm('<?=h(t('teacher.students.confirm_child_unlock', 'Kinder-Eingabe wirklich freigeben?'))?>')) { this.closest('form').submit(); return false; }">
          <?=h(t('teacher.students.child_unlock', 'Für Kinder freigeben'))?>
        </a>
      </form>

      <form method="post" style="display:inline-flex; gap:8px; align-items:center; margin:0;">
        <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
        <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">
        <input type="hidden" name="action" value="child_lock_class">
        <input type="hidden" name="confirm_replace_reports" value="1">
        <a class="btn danger" type="submit" onclick="if(confirm('<?=h(t('teacher.students.confirm_child_lock', 'Kinder-Eingabe wirklich sperren?'))?>')) { this.closest('form').submit(); return false; }">
          <?=h(t('teacher.students.child_lock', 'Für Kinder sperren'))?>
        </a>
      </form>

      <?php if ((int)$counts['resettable_submitted'] > 0): ?>
      <form method="post" style="display:inline-flex; gap:8px; align-items:center; margin:0;">
        <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
        <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">
        <input type="hidden" name="action" value="child_reset_submitted_class">
        <button class="btn secondary" type="submit" onclick="return confirm('<?=h(t('teacher.students.confirm_child_reset_submitted', 'Abgegeben-Status für alle Schüler dieser Klasse wirklich auf Entwurf zurücksetzen? Gespeicherte Antworten bleiben erhalten.'))?>');">
          <?=h(t('teacher.students.child_reset_submitted', 'Abgegeben-Status zurücksetzen'))?>
        </button>
      </form>
      <?php endif; ?>

      <form method="post" style="display:inline-flex; gap:8px; align-items:center; margin:0;">
        <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
        <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">
        <input type="hidden" name="action" value="create_missing_reports">
        <input type="hidden" name="confirm_replace_reports" value="1">
        <a class="btn secondary" type="submit" onclick="if(confirm('<?=h(t('teacher.students.confirm_create_missing_reports', 'Fehlende Berichte jetzt erzeugen? Bei Vorlagenkonflikt werden bestehende Berichte nach Sicherheitsabfrage ersetzt.'))?>')) { this.closest('form').submit(); return false; }">
          <?=h(t('teacher.students.create_missing_reports', 'Fehlende Berichte erzeugen'))?>
        </a>
      </form>
    </div>
  <?php endif; ?>
</div>

<div class="card">
  <style>
    .collapsible-details summary {
      display:flex;
      align-items:center;
      justify-content:space-between;
      cursor:pointer;
      list-style:none;
      padding:6px 2px;
    }
    .collapsible-details summary::-webkit-details-marker { display:none; }
    .collapsible-details .chevron {
      display:inline-block;
      transition:transform 0.2s ease;
      font-size:1.5em;
      line-height:1;
      color:#6b7280;
    }
    .collapsible-details[open] .chevron { transform:rotate(90deg); }
    .collapsible-details .collapsible-content {
      overflow:hidden;
      max-height:0;
      transition:max-height 0.25s ease;
    }
    .collapsible-details[open] .collapsible-content { max-height:2000px; }
    .collapsible-details.ai-prompt-details .collapsible-content {
      max-height:none;
      overflow:auto;
      transition:none;
    }
  </style>
  <details class="collapsible-details">
    <summary>
      <h2 style="margin:0;"><?=h(t('teacher.students.child_group_card', 'Kategorien für Schüler'))?></h2>
      <span class="chevron" aria-hidden="true">▸</span>
    </summary>

    <div class="collapsible-content" style="margin-top:12px;">
      <?php if (!$activeTpl): ?>
        <div class="alert"><?=h(t('teacher.students.no_active_template', 'Kein aktives Template – Kategorien können nicht gesteuert werden.'))?></div>
      <?php elseif (!$childGroups): ?>
        <div class="alert"><?=h(t('teacher.students.no_child_groups', 'Keine Schülerfelder mit Kategorien gefunden.'))?></div>
      <?php else: ?>
        <p class="muted" style="margin:0 0 10px 0;">
          <?=h(t('teacher.students.child_group_hint', 'Wähle aus, welche Kategorien die Schüler aktuell bearbeiten dürfen. Nicht ausgewählte Kategorien bleiben gesperrt.'))?>
        </p>

        <div class="row-actions" style="margin-bottom:10px;">
          <?php if ($groupUnlockInfo['active']): ?>
            <span class="pill"><?=h(t('teacher.students.child_group_mode_selected', 'Auswahl aktiv'))?></span>
          <?php else: ?>
            <span class="pill"><?=h(t('teacher.students.child_group_mode_all', 'Alle Kategorien freigegeben'))?></span>
          <?php endif; ?>
        </div>

        <form method="post">
          <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
          <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">
          <input type="hidden" name="action" value="child_group_unlocks">

          <table class="table">
            <thead>
              <tr>
                <th><?=h(t('teacher.students.child_group_col_name', 'Kategorie'))?></th>
                <th><?=h(t('teacher.students.child_group_col_unlock', 'Freigabe'))?></th>
                <th><?=h(t('teacher.students.child_group_col_progress', 'Bearbeitungsstand'))?></th>
                <th><?=h(t('teacher.students.child_group_col_fields', 'Felder'))?></th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($childGroups as $gKey => $gData): ?>
                <?php
                  $isUnlocked = $groupUnlockInfo['active']
                    ? app_child_scope_unlocked($groupUnlockInfo['map'], (string)$gKey)
                    : true;
                  $prog = $groupProgress[$gKey] ?? ['students_done'=>0,'students_total'=>0,'fields_total'=>count($gData['field_ids'] ?? []),'students_percent'=>null];
                  $pct = $prog['students_percent'] !== null ? (string)$prog['students_percent'] : '–';
                ?>
                <tr>
                  <td><?=h((string)($gData['title'] ?? $gKey))?></td>
                  <td>
                    <label style="display:flex; align-items:center; gap:8px;">
                      <input type="checkbox" name="group_unlocks[]" value="<?=h((string)$gKey)?>" <?= $isUnlocked ? 'checked' : '' ?>>
                      <span><?= $isUnlocked ? h(t('teacher.students.child_group_unlocked', 'freigegeben')) : h(t('teacher.students.child_group_locked', 'gesperrt')) ?></span>
                    </label>
                  </td>
                  <td>
                    <?=h((string)($prog['students_done'] ?? 0))?> / <?=h((string)($prog['students_total'] ?? 0))?>
                    <span class="muted small">(<?=h($pct)?> %)</span>
                  </td>
                  <td><?=h((string)($prog['fields_total'] ?? 0))?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>

          <div class="actions" style="justify-content:flex-start; margin-top:12px;">
            <button class="btn primary" type="submit"><?=h(t('teacher.students.child_group_save', 'Kategorien speichern'))?></button>
          </div>
        </form>
      <?php endif; ?>
    </div>
  </details>
</div>


<div class="card">
  <h2 style="margin-top:0;"><?=h(t('teacher.students.pdf_export', 'PDF-Export'))?></h2>
  <p class="muted" style="margin:0 0 10px 0;">
    <?=t('teacher.students.pdf_export_hint', 'Exportiert die ausgefüllten Daten in die der Klasse zugeordnete PDF-Vorlage. Die PDFs werden <strong>nicht</strong> dauerhaft auf dem Server gespeichert.')?>
  </p>
  <div class="actions" style="justify-content:flex-start; flex-wrap:wrap;">
    <a class="btn primary" href="<?=h(url('teacher/export.php?class_id=' . (int)$classId))?>"><?=h(t('teacher.students.export_open', 'Export öffnen'))?></a>
    <a class="btn secondary" href="<?=h(url('teacher/export.php?class_id=' . (int)$classId . '&mode=zip'))?>"><?=h(t('teacher.students.export_zip_all', 'ZIP (alle)'))?></a>
    <a class="btn secondary" href="<?=h(url('teacher/export.php?class_id=' . (int)$classId . '&mode=merged'))?>"><?=h(t('teacher.students.export_one_pdf', 'Eine PDF (alle)'))?></a>
    <a class="btn secondary" href="<?=h(url('teacher/export.php?class_id=' . (int)$classId . '&mode=zip&only_submitted=1'))?>"><?=h(t('teacher.students.export_zip_submitted', 'ZIP (nur abgegebene)'))?></a>
  </div>
</div>

<details class="card">
  <summary style="cursor:pointer;"><strong><?=h(t('teacher.students.absence_overview_title', 'Fehltage (Halbjahr)'))?></strong></summary>
  <div style="margin-top:10px;">
    <p class="muted" style="margin:0 0 10px 0;">
      <?=h(strtr(t('teacher.students.absence_overview_hint', 'Klasse {class} · Schuljahr {year} · Halbjahr {period}'), [
        '{class}' => class_display($class),
        '{year}' => (string)($class['school_year'] ?? ''),
        '{period}' => (string)$periodLabel,
      ]))?>
    </p>
    <?php if (!$teacherAllowAbsenceEdit): ?>
      <div class="alert" style="margin-bottom:10px;">
        <?=h(t('teacher.students.absence_readonly_hint', 'Fehltage können derzeit nur eingesehen werden. Die Bearbeitung ist durch die Administration deaktiviert.'))?>
      </div>
    <?php endif; ?>
    <form method="post">
      <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
      <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">
      <input type="hidden" name="action" value="save_absences">
      <table class="table">
        <thead>
          <tr>
            <th><?=h(t('teacher.students.col_name', 'Name'))?></th>
            <th style="width:180px;"><?=h(t('teacher.students.label_absence_days_total', 'Fehltage gesamt'))?></th>
            <th style="width:220px;"><?=h(t('teacher.students.label_absence_days_unexcused', 'Fehltage unentschuldigt'))?></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($students as $s): ?>
            <?php $sid = (int)($s['id'] ?? 0); if ($sid <= 0) continue; $a = $absenceMap[$sid] ?? ['absence_days_total'=>0,'absence_days_unexcused'=>0]; ?>
            <tr>
              <td><?=h((string)$s['last_name'])?>, <?=h((string)$s['first_name'])?></td>
              <td><input class="input" type="number" min="0" step="1" name="absences[<?=h((string)$sid)?>][total]" value="<?=h((string)(int)($a['absence_days_total'] ?? 0))?>" <?=$teacherAllowAbsenceEdit ? '' : 'readonly'?>></td>
              <td><input class="input" type="number" min="0" step="1" name="absences[<?=h((string)$sid)?>][unexcused]" value="<?=h((string)(int)($a['absence_days_unexcused'] ?? 0))?>" <?=$teacherAllowAbsenceEdit ? '' : 'readonly'?>></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php if ($teacherAllowAbsenceEdit): ?>
      <div class="actions" style="justify-content:flex-start; margin-top:10px;">
        <button class="btn primary" type="submit"><?=h(t('teacher.students.btn_save_absences', 'Fehltage speichern'))?></button>
      </div>
      <?php endif; ?>
    </form>
  </div>
</details>

<div class="card">
    <?php if ($ai_enabled): ?>
  <div class="row-actions" style="float: right;">
      <button class="btn secondary ai-btn" type="button" id="btnAiClassFeedback">
        <?= AI_ICON ?>
        <?=h(t('teacher.students.ai_class_feedback_btn', 'KI-Rückmeldung (Klasse)'))?>
      </button>
  </div>
    <?php endif; ?>
  <h2 style="margin-top:0;"><?=h(t('teacher.students.list_title', 'Schüler'))?></h2>
  

  <?php if (!$students): ?>
    <p class="muted"><?=h(t('teacher.students.none', 'Noch keine Schüler in dieser Klasse.'))?></p>
  <?php else: ?>
    <table class="table">
      <thead>
        <tr>
          <th><?=h(t('teacher.students.col_name', 'Name'))?></th>
          <th><?=h(t('teacher.students.col_dob', 'Geburtsdatum'))?></th>
          <th><?=h(t('teacher.students.col_status', 'Status'))?></th>
          <th><?=h(t('teacher.students.col_child_status', 'Kinder-Status'))?></th>
          <th style="min-width:180px;"><?=h(t('teacher.students.col_child_progress', 'Fortschritt'))?></th>
          <th style="width:260px;"><?=h(t('teacher.students.col_actions', 'Aktion'))?></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($students as $s): ?>
          <?php
            $sid = (int)($s['id'] ?? 0);
            $rid = (int)($reportMap[$sid]['report_instance_id'] ?? 0);
            $formValueCount = (int)($studentFormValueCounts[$sid] ?? 0);
            $prog = $studentLiveProgressMap[$sid] ?? ['completed'=>0,'total'=>0,'percent'=>0,'status'=>'no_fields','updated_at'=>null];
            $progStatus = (string)($prog['status'] ?? 'no_fields');
            $progLabel = match ($progStatus) {
              'complete' => t('teacher.students.progress_complete', 'fertig'),
              'in_progress' => t('teacher.students.progress_in_progress', 'in Bearbeitung'),
              'not_started' => t('teacher.students.progress_not_started', 'noch nicht begonnen'),
              default => t('teacher.students.progress_no_fields', 'keine Schülerfelder'),
            };
            $progPct = max(0, min(100, (int)($prog['percent'] ?? 0)));
            $progCompleted = (int)($prog['completed'] ?? 0);
            $progTotal = (int)($prog['total'] ?? 0);
          ?>
          <tr>
            <td><?=h((string)$s['last_name'])?>, <?=h((string)$s['first_name'])?></td>
            <td><?=h(student_birth_date_display((string)($s['date_of_birth'] ?? '')))?></td>
            <td><?=((int)$s['is_active']===1)?'<span class="badge success">'.h(t('teacher.students.status_active', 'aktiv')).'</span>':'<span class="badge warn">'.h(t('teacher.students.status_inactive', 'inaktiv')).'</span>'?></td>
            <td>
              <?php if (!$tplIdForUi): ?>
                <span class="muted">—</span>
              <?php else: ?>
                <span data-child-status="<?=h((string)$sid)?>"><?= child_status_badge($childStatusMap[$sid] ?? null, $progStatus) ?></span>
              <?php endif; ?>
            </td>
            <td>
              <div class="student-progress" data-student-progress="<?=h((string)$sid)?>" data-status="<?=h($progStatus)?>">
                <div class="student-progress-meta">
                  <span data-progress-percent><?=h((string)$progPct)?>%</span>
                  <span data-progress-count><?=h((string)$progCompleted)?>/<?=h((string)$progTotal)?></span>
                </div>
                <div class="student-progress-track" aria-hidden="true">
                  <div class="student-progress-fill" style="width:<?=h((string)$progPct)?>%;"></div>
                </div>
                <div class="student-progress-label" data-progress-status><?=h($progLabel)?></div>
              </div>
              <?php $progItems = is_array($prog['items'] ?? null) ? $prog['items'] : []; ?>
                <details class="student-item-progress" data-item-progress="<?=h((string)$sid)?>" <?=$progItems ? '' : 'hidden'?>>
                  <summary data-item-progress-summary="<?=h((string)$sid)?>"><?=h(strtr(t('teacher.students.items_summary', 'Einzel-Items: {completed}/{total}'), [
                    '{completed}' => (string)$progCompleted,
                    '{total}' => (string)count($progItems),
                  ]))?></summary>
                  <ul data-item-progress-list="<?=h((string)$sid)?>">
                    <?php foreach ($progItems as $item):
                      $itemId = (int)($item['id'] ?? 0);
                      $itemComplete = !empty($item['complete']);
                      $itemLabel = trim((string)($item['scope_title'] ?? ''));
                      if ($itemLabel !== '') $itemLabel .= ' – ';
                      $itemLabel .= (string)($item['label'] ?? ('#' . $itemId));
                    ?>
                      <li data-student-item="<?=h($sid . ':' . $itemId)?>" data-complete="<?=$itemComplete ? '1' : '0'?>">
                        <span class="student-item-state" data-item-state aria-label="<?=h($itemComplete ? t('teacher.students.item_done', 'erledigt') : t('teacher.students.item_open', 'offen'))?>"><?=$itemComplete ? '✓' : '○'?></span>
                        <span><?=h($itemLabel)?></span>
                      </li>
                    <?php endforeach; ?>
                  </ul>
                </details>
            </td>
            <td>
              <div class="action-menu">
                <button class="btn secondary action-menu-toggle" type="button" aria-haspopup="menu" aria-expanded="false">
                  <?=h(t('teacher.students.actions', 'Aktionen'))?> <span aria-hidden="true">▾</span>
                </button>
                <template class="action-menu-template">
                  <a class="btn secondary" type="button" onclick="openEditModal(<?=h((string)$sid)?>); return false;"><?=h(t('teacher.students.btn_edit', 'Bearbeiten…'))?></a>

                  <?php if ($ai_enabled) : ?>
                  <a class="btn secondary ai-btn" type="button" onclick='openAiSupportModal(<?=h((string)$sid)?>, <?=json_encode(trim((string)($s['first_name'] ?? '').' '.(string)($s['last_name'] ?? '')))?>); return false;'><svg class="ai-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M9 3l1.4 4.2L14.6 9 10.4 10.8 9 15l-1.4-4.2L3 9l4.6-1.8L9 3zm8-1l1.05 3.15L21.2 6.2 18.05 7.25 17 10.4 15.95 7.25 12.8 6.2l3.15-1.05L17 2zm-2 10l.9 2.7L18.6 16l-2.7.9L15 19.6l-.9-2.7L11.4 16l2.7-.9.9-2.7z"></path></svg> <?=h(t('teacher.students.btn_support', 'Förderideen'))?></a>

                  <?php endif; ?>

                  <form method="post">
                    <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
                    <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">
                    <input type="hidden" name="action" value="toggle_active">
                    <input type="hidden" name="student_id" value="<?=h((string)$sid)?>">
                    <a class="btn secondary" type="submit" onclick="this.closest('form').submit(); return false;">
                      <?=((int)$s['is_active']===1?h(t('teacher.students.btn_deactivate', 'Deaktivieren')):h(t('teacher.students.btn_activate', 'Aktivieren')))?></a>
                  </form>
                  <a class="btn secondary" href="<?=h(url('teacher/pdf_entry.php?class_id=' . (int)$classId . '&student_id=' . (int)$sid))?>"><?=h(t('teacher.students.btn_pdf_entry', 'PDF-Formular'))?></a>
                  <?php if ($formValueCount === 0): ?>
                    <form method="post" onsubmit="return confirm('<?=h(t('teacher.students.confirm_delete', 'Schüler wirklich löschen?'))?>');">
                      <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
                      <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">
                      <input type="hidden" name="action" value="delete_student">
                      <input type="hidden" name="student_id" value="<?=h((string)$sid)?>">
                      <button class="btn danger" type="submit"><?=h(t('teacher.students.btn_delete', 'Löschen'))?></button>
                    </form>
                  <?php else: ?>
                  <button class="btn danger" type="submit" disabled title="<?=h(t('teacher.students.delete_admin_only', 'Löschen nur durch Admin möglich (Formular-Daten vorhanden).'))?>"><?=h(t('teacher.students.btn_delete', 'Löschen'))?></button>
                  <?php endif; ?>
                  <a class="btn primary" href="<?=h(url('teacher/export.php?class_id=' . (int)$classId . '&mode=single&student_id=' . (int)$sid))?>"><?=h(t('teacher.students.btn_pdf', 'PDF exportieren'))?></a>
                </template>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>

    <div class="muted" style="margin-top:8px;">
      <?=t('teacher.students.child_status_hint', 'Kinder-Status und Fortschritt beziehen sich auf aktives Template, Schuljahr und Halbjahr; die Werte aktualisieren automatisch.')?>
    </div>
  <?php endif; ?>
</div>

<?php if ($students): ?>
  <div id="editModal" class="modal-overlay" aria-hidden="true">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="editModalTitle">
      <div class="modal-header">
        <h3 id="editModalTitle" style="margin:0;"><?=h(t('teacher.students.edit_modal_title', 'Schüler bearbeiten'))?></h3>
      </div>
      <form method="post" id="editForm" class="grid" style="grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap:12px; align-items:end; margin-top:10px;">
        <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
        <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">
        <input type="hidden" name="action" value="update">
        <input type="hidden" name="student_id" id="edit_student_id" value="">

        <div>
          <label><?=h(t('teacher.students.label_first_name', 'Vorname'))?></label>
          <input name="first_name" id="edit_first_name" type="text" required>
        </div>
        <div>
          <label><?=h(t('teacher.students.label_last_name', 'Nachname'))?></label>
          <input name="last_name" id="edit_last_name" type="text" required>
        </div>
        <div>
          <label><?=h(t('teacher.students.label_dob', 'Geburtsdatum'))?></label>
          <input name="date_of_birth" id="edit_date_of_birth" type="date">
        </div>
        <div>
          <label><?=h(t('teacher.students.label_email_student', 'E-Mail Kind'))?></label>
          <input name="email_student" id="edit_email_student" type="email" autocomplete="email">
        </div>
        <div>
          <label><?=h(t('teacher.students.label_email_parent1', 'E-Mail Parent 1'))?></label>
          <input name="email_parent1" id="edit_email_parent1" type="email" autocomplete="email">
        </div>
        <div>
          <label><?=h(t('teacher.students.label_email_parent2', 'E-Mail Parent 2'))?></label>
          <input name="email_parent2" id="edit_email_parent2" type="email" autocomplete="email">
        </div>

        <?php if ($customFields): ?>
          <div style="grid-column: 1 / -1; margin-top:6px;">
            <h3 style="margin:10px 0 0 0;"><?=h(t('teacher.students.additional_fields', 'Zusätzliche Felder'))?></h3>
          </div>
          <?php foreach ($customFields as $cf): ?>
            <?php $key = (string)($cf['field_key'] ?? ''); if ($key === '') continue; ?>
            <?php $label = student_custom_field_label($cf); ?>
            <div>
              <label><?=h($label)?></label>
              <input name="custom[<?=h($key)?>]" data-custom-key="<?=h($key)?>" type="text">
            </div>
          <?php endforeach; ?>
        <?php endif; ?>

        <div class="actions" style="justify-content:flex-start; grid-column: 1 / -1; gap:8px;">
          <button class="btn secondary" type="button" onclick="closeEditModal()"><?=h(t('teacher.students.edit_modal_cancel', 'Abbrechen'))?></button>
          <button class="btn primary" type="submit"><?=h(t('teacher.students.btn_save', 'Speichern'))?></button>
        </div>
      </form>
    </div>
  </div>
  
  <div id="aiSupportModal" class="modal-overlay" aria-hidden="true" style="display:none;">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="aiSupportModalTitle" style="max-width:980px;">
      <div class="modal-header" style="display:flex; align-items:center; justify-content:space-between; gap:10px;">
        <div>
          <h3 id="aiSupportModalTitle" style="margin:0;"><?=h(t('teacher.students.support_modal_title', 'Fördermöglichkeiten'))?></h3>
          <div class="muted" id="aiSupportModalSub" style="margin-top:4px;"></div>
        </div>
        <button class="btn secondary" type="button" onclick="closeAiSupportModal(); return false;"><?=h(t('teacher.students.btn_close', 'Schließen'))?></button>
      </div>

      <div class="row" style="gap:10px; align-items:center; flex-wrap:wrap; margin-top:10px;">
        <button class="btn" type="button" id="btnAiSupportRefresh"><?=h(t('teacher.students.btn_support_refresh', 'Neu generieren'))?></button>
        <span class="muted" id="aiSupportMeta"></span>
      </div>

      <div id="aiSupportStatus" class="alert" style="display:none; margin-top:10px;"></div>

      <div id="aiSupportContent" style="margin-top:12px;">
        <div class="muted"><?=h(t('teacher.students.support_hint', 'Fächerübergreifende Förderideen auf Basis aller bisherigen Eingaben.'))?></div>
      </div>
    </div>
  </div>

  <?php if ($ai_enabled): ?>
    <div id="aiClassModal" class="modal-overlay" aria-hidden="true" style="display:none;">
      <div class="modal" role="dialog" aria-modal="true" aria-labelledby="aiClassModalTitle" style="max-width:980px;">
        <div class="modal-header" style="display:flex; align-items:center; justify-content:space-between; gap:10px;">
          <div>
            <h3 id="aiClassModalTitle" style="margin:0;"><?=h(t('teacher.students.ai_class_title', 'KI-Rückmeldung zur Klasse'))?></h3>
            <div class="muted" id="aiClassMeta" style="margin-top:4px;"></div>
          </div>
          <button class="btn secondary" type="button" onclick="closeAiClassModal(); return false;"><?=h(t('teacher.students.btn_close', 'Schließen'))?></button>
        </div>

        <div class="row" style="gap:10px; align-items:center; flex-wrap:wrap; margin-top:10px;">
          <button class="btn" type="button" id="btnAiClassRefresh"><?=h(t('teacher.students.ai_class_refresh', 'Neu berechnen'))?></button>
          <button class="btn secondary" type="button" id="btnAiClassPrompt"><?=h(t('teacher.students.ai_class_prompt_btn', 'Prompt anzeigen'))?></button>
          <span class="muted" id="aiClassMetaInline"></span>
        </div>

        <div id="aiClassStatus" class="alert" style="display:none; margin-top:10px;"></div>
        <div id="aiClassContent" style="margin-top:12px;"></div>
        <details id="aiClassPromptWrap" class="collapsible-details ai-prompt-details" style="margin-top:12px; display:none;">
          <summary>
            <span><?=h(t('teacher.students.ai_class_prompt_title', 'Prompt an die KI'))?></span>
            <span class="chevron">▶</span>
          </summary>
          <div class="collapsible-content">
            <pre id="aiClassPromptContent" class="ai-prompt"></pre>
          </div>
        </details>
      </div>
    </div>
  <?php endif; ?>

<style>
    .modal-overlay { position: fixed; inset: 0; background: rgba(0,0,0,0.45); display: none; align-items: center; justify-content: center; z-index: 1000; padding: 12px; }
    .modal-overlay.is-open { display: flex; }
    .modal { background: #fff; color: inherit; border-radius: 8px; padding: 16px; width: min(720px, 100%); box-shadow: 0 10px 30px rgba(0,0,0,0.2); border: 1px solid var(--border); max-height: 90vh; overflow:auto; }
    .modal-header { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
    
    .ai-icon{ width:16px; height:16px; display:inline-block; vertical-align:middle; fill: dodgerblue; }
  .ai-btn{ display:inline-flex; align-items:center; gap:6px; }
  .ai-prompt{ margin:0; padding:12px; background:#0f172a; color:#e2e8f0; border-radius:8px; white-space:pre-wrap; font-size:12px; line-height:1.4; }
  .student-progress{ min-width:160px; }
  .student-progress-meta{ display:flex; justify-content:space-between; gap:8px; font-size:12px; color:#475569; margin-bottom:4px; }
  .student-progress-track{ height:8px; background:#e5e7eb; border-radius:999px; overflow:hidden; }
  .student-progress-fill{ height:100%; width:0; background:#2563eb; transition:width .25s ease, background-color .25s ease; }
  .student-progress[data-status="complete"] .student-progress-fill{ background:#16a34a; }
  .student-progress[data-status="not_started"] .student-progress-fill,
  .student-progress[data-status="no_fields"] .student-progress-fill{ background:#94a3b8; }
  .student-progress-label{ margin-top:4px; font-size:12px; color:#64748b; }
  .student-item-progress{ margin-top:8px; font-size:12px; }
  .student-item-progress summary{ cursor:pointer; color:#334155; }
  .student-item-progress ul{ list-style:none; margin:6px 0 0; padding:0; display:grid; gap:4px; }
  .student-item-progress li{ display:flex; gap:6px; align-items:flex-start; color:#64748b; }
  .student-item-progress li[data-complete="1"]{ color:#166534; }
  .student-item-state{ display:inline-flex; min-width:16px; font-weight:700; }
  </style>
  <script>
    const studentData = <?=json_encode($studentsForJs, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)?>;
    const customFieldKeys = <?=json_encode(array_values(array_map(fn($cf)=>(string)($cf['field_key'] ?? ''), $customFields ?? [])), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)?>;
    const studentProgressUrl = <?=json_encode(url('teacher/students.php?class_id=' . (int)$classId . '&action=student_progress'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)?>;
    const studentProgressLabels = <?=json_encode([
      'complete' => t('teacher.students.progress_complete', 'fertig'),
      'in_progress' => t('teacher.students.progress_in_progress', 'in Bearbeitung'),
      'not_started' => t('teacher.students.progress_not_started', 'noch nicht begonnen'),
      'no_fields' => t('teacher.students.progress_no_fields', 'keine Schülerfelder'),
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)?>;
    const childStatusLabels = <?=json_encode([
      'submitted' => t('teacher.students.child_status_submitted', 'Abgegeben'),
      'in_progress' => t('teacher.students.child_status_in_progress', 'In Bearbeitung'),
      'not_started' => t('teacher.students.child_status_not_started', 'Noch nicht begonnen'),
      'not_released' => t('teacher.students.child_status_not_released', 'Nicht freigegeben'),
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)?>;
    const studentItemProgressLabels = <?=json_encode([
      'summary' => t('teacher.students.items_summary', 'Einzel-Items: {completed}/{total}'),
      'done' => t('teacher.students.item_done', 'erledigt'),
      'open' => t('teacher.students.item_open', 'offen'),
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)?>;
    const studentProgressRefreshEveryMs = 2000;
    const editModal = document.getElementById('editModal');
    const editForm = document.getElementById('editForm');

    function childStatusView(status, progressStatus) {
      const rawStatus = String(status || '');
      const rawProgress = String(progressStatus || '');
      if (rawStatus === 'submitted' || rawStatus === 'final') return { key: 'submitted', badge: 'success' };
      if (rawStatus === 'draft') {
        if (rawProgress === 'in_progress' || rawProgress === 'complete') return { key: 'in_progress', badge: 'blue' };
        return { key: 'not_started', badge: 'warn' };
      }
      return { key: 'not_released', badge: 'danger' };
    }

    function updateChildStatus(row, progressStatus) {
      const holder = document.querySelector(`[data-child-status="${String(row.student_id).replace(/\"/g, '\\"')}"]`);
      if (!holder) return;
      const view = childStatusView(row.child_status, progressStatus);
      holder.innerHTML = `<span class="badge ${view.badge}">${childStatusLabels[view.key] || view.key}</span>`;
    }

    function applyStudentProgressRow(row) {
      if (!row || !row.student_id) return;
      const studentId = String(row.student_id).replace(/\"/g, '\\"');
      const el = document.querySelector(`[data-student-progress="${studentId}"]`);
      if (!el) return;
      const status = String(row.status || 'no_fields');
      const percent = Math.max(0, Math.min(100, Number(row.percent || 0)));
      const completed = Number(row.completed || 0);
      const total = Number(row.total || 0);
      el.dataset.status = status;
      const pctEl = el.querySelector('[data-progress-percent]');
      const countEl = el.querySelector('[data-progress-count]');
      const fillEl = el.querySelector('.student-progress-fill');
      const statusEl = el.querySelector('[data-progress-status]');
      if (pctEl) pctEl.textContent = `${percent}%`;
      if (countEl) countEl.textContent = `${completed}/${total}`;
      if (fillEl) fillEl.style.width = `${percent}%`;
      if (statusEl) statusEl.textContent = studentProgressLabels[status] || studentProgressLabels.no_fields || status;
      if (Array.isArray(row.items)) {
        const items = row.items;
        const done = items.reduce((sum, item) => sum + (item.complete ? 1 : 0), 0);
        const detailsEl = document.querySelector(`[data-item-progress="${CSS.escape(String(row.student_id))}"]`);
        const summaryEl = document.querySelector(`[data-item-progress-summary="${CSS.escape(String(row.student_id))}"]`);
        const listEl = document.querySelector(`[data-item-progress-list="${CSS.escape(String(row.student_id))}"]`);
        if (detailsEl) detailsEl.hidden = items.length === 0;
        if (summaryEl) summaryEl.textContent = studentItemProgressLabels.summary.replace('{completed}', String(done)).replace('{total}', String(items.length));
        if (listEl) {
          listEl.textContent = '';
          items.forEach((item) => {
            const complete = Boolean(item.complete);
            const itemEl = document.createElement('li');
            const stateEl = document.createElement('span');
            const labelEl = document.createElement('span');
            itemEl.dataset.studentItem = `${row.student_id}:${item.id}`;
            itemEl.dataset.complete = complete ? '1' : '0';
            stateEl.className = 'student-item-state';
            stateEl.dataset.itemState = '';
            stateEl.textContent = complete ? '✓' : '○';
            stateEl.setAttribute('aria-label', complete ? studentItemProgressLabels.done : studentItemProgressLabels.open);
            const scope = String(item.scope_title || '').trim();
            const text = String(item.label || `#${item.id}`);
            labelEl.textContent = scope ? `${scope} – ${text}` : text;
            itemEl.append(stateEl, labelEl);
            listEl.append(itemEl);
          });
        }
      }
      updateChildStatus(row, status);
    }

    let studentProgressRefreshInFlight = false;
    async function refreshStudentProgress() {
      if (!studentProgressUrl) return;
      if (studentProgressRefreshInFlight) return;
      studentProgressRefreshInFlight = true;
      try {
        const requestUrl = studentProgressUrl + (studentProgressUrl.includes('?') ? '&' : '?') + '_=' + Date.now();
        const res = await fetch(requestUrl, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
        if (!res.ok) throw new Error(`HTTP ${res.status}`);
        const json = await res.json();
        if (!json || json.ok === false || !Array.isArray(json.students)) return;
        json.students.forEach(applyStudentProgressRow);
        document.documentElement.dataset.studentProgressRefreshedAt = String(Date.now());
      } catch (e) {
        // Keep the existing values visible; the next polling tick will retry.
      } finally {
        studentProgressRefreshInFlight = false;
      }
    }

    let studentProgressRefreshTimer = 0;
    function scheduleStudentProgressRefresh(delay = studentProgressRefreshEveryMs) {
      if (studentProgressRefreshTimer) window.clearTimeout(studentProgressRefreshTimer);
      studentProgressRefreshTimer = window.setTimeout(async () => {
        await refreshStudentProgress();
        scheduleStudentProgressRefresh(studentProgressRefreshEveryMs);
      }, delay);
    }
    function refreshStudentProgressImmediately() {
      scheduleStudentProgressRefresh(0);
    }

    if (document.querySelector('[data-student-progress]')) {
      refreshStudentProgressImmediately();
      document.addEventListener('visibilitychange', () => {
        if (!document.hidden) refreshStudentProgressImmediately();
      });
      window.addEventListener('focus', refreshStudentProgressImmediately);
      window.addEventListener('pageshow', refreshStudentProgressImmediately);
      window.addEventListener('online', refreshStudentProgressImmediately);
    }

    function openEditModal(id) {
      if (!editModal || !editForm) return;
      const s = studentData[String(id)] || studentData[id];
      if (!s) return;
      document.getElementById('edit_student_id').value = s.id || '';
      document.getElementById('edit_first_name').value = s.first_name || '';
      document.getElementById('edit_last_name').value = s.last_name || '';
      document.getElementById('edit_date_of_birth').value = s.date_of_birth || '';
      document.getElementById('edit_email_student').value = s.email_student || '';
      document.getElementById('edit_email_parent1').value = s.email_parent1 || '';
      document.getElementById('edit_email_parent2').value = s.email_parent2 || '';
      customFieldKeys.forEach(key => {
        if (!key) return;
        const input = editForm.querySelector('[data-custom-key="' + key + '"]');
        if (input) input.value = (s.custom && s.custom[key]) ? s.custom[key] : '';
      });
      editModal.classList.add('is-open');
      editModal.setAttribute('aria-hidden', 'false');
      const first = document.getElementById('edit_first_name');
      if (first) first.focus();
    }

    function closeEditModal() {
      if (!editModal) return;
      editModal.classList.remove('is-open');
      editModal.setAttribute('aria-hidden', 'true');
    }

    if (editModal) {
      editModal.addEventListener('click', function(ev){
        if (ev.target === editModal) closeEditModal();
      });
    }
    document.addEventListener('keydown', function(ev){
      if (ev.key === 'Escape') closeEditModal();
  });


    // ===== KI: Fördermöglichkeiten (Popup + Cache) =====
    const aiApiUrl = <?=json_encode(url('teacher/ajax/student_ai_api.php'))?>;
    const aiClassApiUrl = <?=json_encode(url('teacher/ajax/entry_api.php'))?>;
    const classIdForAi = Number(<?= (int)$classId ?>);

    const aiSupportModal = document.getElementById('aiSupportModal');
    const aiSupportSub = document.getElementById('aiSupportModalSub');
    const aiSupportContent = document.getElementById('aiSupportContent');
    const aiSupportStatus = document.getElementById('aiSupportStatus');
    const aiSupportMeta = document.getElementById('aiSupportMeta');
    const btnAiSupportRefresh = document.getElementById('btnAiSupportRefresh');
    const btnAiClassFeedback = document.getElementById('btnAiClassFeedback');
    const aiClassModal = document.getElementById('aiClassModal');
    const aiClassMeta = document.getElementById('aiClassMeta');
    const aiClassMetaInline = document.getElementById('aiClassMetaInline');
    const aiClassStatus = document.getElementById('aiClassStatus');
    const aiClassContent = document.getElementById('aiClassContent');
    const btnAiClassRefresh = document.getElementById('btnAiClassRefresh');
    const btnAiClassPrompt = document.getElementById('btnAiClassPrompt');
    const aiClassPromptWrap = document.getElementById('aiClassPromptWrap');
    const aiClassPromptContent = document.getElementById('aiClassPromptContent');

    let aiSupport = { studentId: 0, studentName: '' };
    let aiSupportLoading = false;
    let aiClassLoading = false;
    let aiClassPromptLoading = false;
    let aiClassPromptLoaded = false;

    function escapeHtml(s){
      return String(s ?? '').replace(/[&<>"']/g, (c)=>({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[c]));
    }

    function showAiSupportStatus(msg, kind){
      if (!aiSupportStatus) return;
      aiSupportStatus.style.display = 'block';
      aiSupportStatus.className = 'alert ' + (kind || '');
      aiSupportStatus.textContent = msg || '';
    }

    function clearAiSupportStatus(){
      if (!aiSupportStatus) return;
      aiSupportStatus.style.display = 'none';
      aiSupportStatus.className = 'alert';
      aiSupportStatus.textContent = '';
    }

    function renderSupportPlan(plan){
      if (!aiSupportContent) return;

      const section = (title, arr)=>{
        const items = Array.isArray(arr) ? arr.filter(x=>String(x||'').trim()!=='') : [];
        if (!items.length) return '';
        return `
          <div class="card" style="margin-top:10px; background:#f8f9fb;">
            <h4 style="margin:0 0 8px 0;">${escapeHtml(title)}</h4>
            <ul style="margin:0; padding-left:18px;">
              ${items.map(it=>`<li style="margin:6px 0;">${escapeHtml(it)}</li>`).join('')}
            </ul>
          </div>
        `;
      };

      const kurzprofil = (plan && plan.kurzprofil) ? String(plan.kurzprofil) : '';
      let html = '';
      if (kurzprofil.trim() !== '') {
        html += `
          <div class="card" style="margin-top:10px; background:#f8f9fb;">
            <h4 style="margin:0 0 8px 0;"><?=h(t('teacher.students.support_short_profile', 'Kurzprofil'))?></h4>
            <div>${escapeHtml(kurzprofil)}</div>
          </div>
        `;
      }

      html += section('<?=h(t('teacher.students.support_cross', 'Übergreifend'))?>', plan?.foerder_uebergreifend);
      html += section('<?=h(t('teacher.students.support_deutsch', 'Deutsch'))?>', plan?.deutsch);
      html += section('<?=h(t('teacher.students.support_mathe', 'Mathe'))?>', plan?.mathe);
      html += section('<?=h(t('teacher.students.support_sachkunde', 'Sachkunde'))?>', plan?.sachkunde);
      html += section('<?=h(t('teacher.students.support_organization', 'Lernorganisation'))?>', plan?.lernorganisation);
      html += section('<?=h(t('teacher.students.support_social', 'Sozial/Emotional'))?>', plan?.sozial_emotional);
      html += section('<?=h(t('teacher.students.support_home', 'Zu Hause'))?>', plan?.zu_hause);
      html += section('<?=h(t('teacher.students.support_next', 'Diagnostik und nächste Schritte'))?>', plan?.diagnostik_naechste_schritte);

      if (html.trim() === '') {
        html = '<div class="muted"><?=h(t('teacher.students.support_no_data', 'Keine verwertbaren Vorschläge erhalten.'))?></div>';
      }

      aiSupportContent.innerHTML = html;
    }

    function renderAiClassSection(title, bodyHtml){
      return `
        <div class="card" style="margin-top:10px; background:#f8f9fb;">
          <h4 style="margin:0 0 8px 0;">${escapeHtml(title)}</h4>
          <div>${bodyHtml}</div>
        </div>
      `;
    }

    function renderAiClassList(list){
      const items = Array.isArray(list) ? list.filter(x=>String(x||'').trim()!=='') : [];
      if (!items.length) return '<span class="muted"><?=h(t('teacher.students.ai_class_empty', 'Keine Angaben.'))?></span>';
      return `<ul style="margin:0; padding-left:18px;">${items.map(it=>`<li style="margin:6px 0;">${escapeHtml(it)}</li>`).join('')}</ul>`;
    }

    function renderAiClassAreas(areas){
      const items = Array.isArray(areas) ? areas : [];
      const rows = items.filter(item => item && (String(item.bereich||'').trim() || String(item.rueckmeldung||'').trim() || String(item.foerderung||'').trim()));
      if (!rows.length) return '<span class="muted"><?=h(t('teacher.students.ai_class_empty', 'Keine Angaben.'))?></span>';
      return `
        <div style="display:flex; flex-direction:column; gap:10px;">
          ${rows.map(item => `
            <div style="border:1px solid var(--border); border-radius:10px; padding:10px; background:#fff;">
              <div style="font-weight:700;">${escapeHtml(item.bereich || '<?=h(t('teacher.students.ai_class_area_fallback', 'Bereich'))?>')}</div>
              <div class="muted" style="margin-top:4px;">${escapeHtml(item.rueckmeldung || '')}</div>
              ${String(item.foerderung || '').trim() !== '' ? `<div style="margin-top:6px;"><strong><?=h(t('teacher.students.ai_class_area_support', 'Förderempfehlung'))?>:</strong> ${escapeHtml(item.foerderung)}</div>` : ''}
            </div>
          `).join('')}
        </div>
      `;
    }

    function renderAiClassFeedback(feedback){
      if (!aiClassContent) return;
      const overall = String(feedback?.rueckmeldung_gesamt || '').trim();
      const grades = String(feedback?.noten_leistungsschnitt || '').trim();
      const support = Array.isArray(feedback?.foerdermoeglichkeiten) ? feedback.foerdermoeglichkeiten : [];
      const focus = Array.isArray(feedback?.schwerpunkte_faecher) ? feedback.schwerpunkte_faecher : [];
      const areas = Array.isArray(feedback?.bereiche) ? feedback.bereiche : [];

      let html = '';
      if (overall) html += renderAiClassSection('<?=h(t('teacher.students.ai_class_overall', 'Rückmeldung'))?>', escapeHtml(overall));
      if (grades) html += renderAiClassSection('<?=h(t('teacher.students.ai_class_grades', 'Noten- und Leistungsschnitt'))?>', escapeHtml(grades));
      html += renderAiClassSection('<?=h(t('teacher.students.ai_class_support', 'Fördermöglichkeiten'))?>', renderAiClassList(support));
      html += renderAiClassSection('<?=h(t('teacher.students.ai_class_focus', 'Fachliche Schwerpunkte'))?>', renderAiClassList(focus));
      html += renderAiClassSection('<?=h(t('teacher.students.ai_class_areas', 'Bereichsfeedback'))?>', renderAiClassAreas(areas));

      aiClassContent.innerHTML = html;
    }

    function showAiClassStatus(msg, kind){
      if (!aiClassStatus) return;
      aiClassStatus.style.display = 'block';
      aiClassStatus.className = 'alert ' + (kind || '');
      aiClassStatus.textContent = msg || '';
    }

    function clearAiClassStatus(){
      if (!aiClassStatus) return;
      aiClassStatus.style.display = 'none';
      aiClassStatus.className = 'alert';
      aiClassStatus.textContent = '';
    }

    function resetAiClassPrompt(){
      aiClassPromptLoaded = false;
      if (aiClassPromptWrap) {
        aiClassPromptWrap.style.display = 'none';
        aiClassPromptWrap.open = false;
      }
      if (aiClassPromptContent) aiClassPromptContent.textContent = '';
    }

    async function loadAiClassFeedback(force){
      if (aiClassLoading) return;
      aiClassLoading = true;
      clearAiClassStatus();
      resetAiClassPrompt();
      if (aiClassMeta) aiClassMeta.textContent = '<?=h(t('teacher.students.ai_class_loading', 'Rückmeldung wird geladen…'))?>';
      if (aiClassMetaInline) aiClassMetaInline.textContent = '';
      if (aiClassContent) aiClassContent.innerHTML = '<div class="muted"><?=h(t('teacher.students.ai_class_loading2', 'KI erstellt eine Rückmeldung…'))?></div>';
      if (btnAiClassRefresh) btnAiClassRefresh.disabled = true;

      try {
        const res = await fetch(aiClassApiUrl, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': csrfToken
          },
          body: JSON.stringify({
            action: 'ai_class_feedback',
            class_id: classIdForAi,
            force: force ? 1 : 0
          })
        });
        const json = await res.json();
        if (!res.ok || !json || json.ok !== true) {
          throw new Error((json && (json.error || json.message)) ? (json.error || json.message) : ('HTTP ' + res.status));
        }

        renderAiClassFeedback(json.feedback || {});
        const meta = json.meta || {};
        if (aiClassMeta) {
          if (meta.cached) {
            const age = typeof meta.cache_age_seconds === 'number' ? Math.round(meta.cache_age_seconds / 60) + ' min' : '<?=h(t('teacher.students.ai_class_cached_yes', 'ja'))?>';
            aiClassMeta.textContent = '<?=h(t('teacher.students.ai_class_cached', 'Cache:'))?> ' + age;
          } else {
            const students = typeof meta.students === 'number' ? meta.students : null;
            const gradeValues = typeof meta.grade_values === 'number' ? meta.grade_values : null;
            aiClassMeta.textContent = (students !== null ? ('<?=h(t('teacher.students.ai_class_students', 'Schüler:'))?> ' + students) : '');
            aiClassMetaInline.textContent = gradeValues !== null ? ('<?=h(t('teacher.students.ai_class_values', 'Notenwerte:'))?> ' + gradeValues) : '';
          }
        }
      } catch (e) {
        showAiClassStatus('<?=h(t('teacher.students.ai_class_error', 'Konnte KI-Rückmeldung nicht laden:'))?> ' + (e && e.message ? e.message : String(e)), 'danger');
        if (aiClassMeta) aiClassMeta.textContent = '';
        if (aiClassMetaInline) aiClassMetaInline.textContent = '';
        if (aiClassContent) aiClassContent.innerHTML = '<div class="muted"><?=h(t('teacher.students.ai_class_try_again', 'Bitte erneut versuchen.'))?></div>';
      } finally {
        aiClassLoading = false;
        if (btnAiClassRefresh) btnAiClassRefresh.disabled = false;
      }
    }

    async function loadAiClassPrompt(){
      if (aiClassPromptLoading) return;
      aiClassPromptLoading = true;
      clearAiClassStatus();
      if (btnAiClassPrompt) btnAiClassPrompt.disabled = true;
      if (aiClassPromptWrap) aiClassPromptWrap.style.display = 'block';
      if (aiClassPromptContent) aiClassPromptContent.textContent = '<?=h(t('teacher.students.ai_class_prompt_loading', 'Prompt wird geladen…'))?>';

      try {
        const res = await fetch(aiClassApiUrl, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': csrfToken
          },
          body: JSON.stringify({
            action: 'ai_class_feedback_prompt',
            class_id: classIdForAi
          })
        });
        const json = await res.json();
        if (!res.ok || !json || json.ok !== true) {
          throw new Error((json && (json.error || json.message)) ? (json.error || json.message) : ('HTTP ' + res.status));
        }
        const prompt = json.prompt || {};
        const systemText = String(prompt.system || '').trim();
        const userText = String(prompt.user || '').trim();
        const parts = [];
        if (systemText) parts.push('SYSTEM:\n' + systemText);
        if (userText) parts.push('USER:\n' + userText);
        const combined = parts.join('\n\n');
        if (aiClassPromptContent) {
          aiClassPromptContent.textContent = combined || '<?=h(t('teacher.students.ai_class_prompt_empty', 'Kein Prompt verfügbar.'))?>';
        }
        if (aiClassPromptWrap) aiClassPromptWrap.open = true;
        aiClassPromptLoaded = true;
      } catch (e) {
        showAiClassStatus('<?=h(t('teacher.students.ai_class_prompt_error', 'Konnte Prompt nicht laden:'))?> ' + (e && e.message ? e.message : String(e)), 'danger');
        if (aiClassPromptContent) {
          aiClassPromptContent.textContent = '<?=h(t('teacher.students.ai_class_prompt_empty', 'Kein Prompt verfügbar.'))?>';
        }
      } finally {
        aiClassPromptLoading = false;
        if (btnAiClassPrompt) btnAiClassPrompt.disabled = false;
      }
    }

    async function loadAiSupportPlan(force){
      if (aiSupportLoading) return;
aiSupportLoading = true;
      if (btnAiSupportRefresh) btnAiSupportRefresh.disabled = true;

      clearAiSupportStatus();
      aiSupportMeta.textContent = '<?=h(t('teacher.students.support_loading', 'Lädt…'))?>';
      aiSupportContent.innerHTML = '<div class="muted"><?=h(t('teacher.students.support_loading2', 'KI erstellt Vorschläge…'))?></div>';

      try {
        const res = await fetch(aiApiUrl, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': csrfToken
          },
          body: JSON.stringify({
            action: 'ai_student_support_plan',
            class_id: classIdForAi,
            student_id: aiSupport.studentId,
            force: force ? 1 : 0
          })
        });

        const json = await res.json();
        if (!res.ok || !json || json.ok !== true) {
          throw new Error((json && (json.error || json.message)) ? (json.error || json.message) : ('HTTP ' + res.status));
        }

        const plan = json.support_plan || {};
        renderSupportPlan(plan);

        const meta = json.meta || {};
        const cached = meta.cached === true;
        const age = (typeof meta.cache_age_seconds === 'number') ? meta.cache_age_seconds : null;
        const filled = (typeof meta.filled_fields === 'number') ? meta.filled_fields : null;

        let metaTxt = '';
        if (cached) {
          metaTxt = '<?=h(t('teacher.students.support_cached', 'Cache:'))?> ' + (age !== null ? (Math.round(age/60) + ' min') : '<?=h(t('teacher.students.support_cached_yes', 'ja'))?>');
        } else if (filled !== null) {
          metaTxt = '<?=h(t('teacher.students.support_meta', 'Berücksichtigte Felder:'))?> ' + filled;
        }
        aiSupportMeta.textContent = metaTxt;

      } catch (e) {
        showAiSupportStatus('<?=h(t('teacher.students.support_error', 'Konnte Fördermöglichkeiten nicht laden:'))?> ' + (e && e.message ? e.message : String(e)), 'danger');
        aiSupportMeta.textContent = '';
        aiSupportContent.innerHTML = '<div class="muted"><?=h(t('teacher.students.support_try_again', 'Bitte erneut versuchen.'))?></div>';
      } finally {
        aiSupportLoading = false;
        if (btnAiSupportRefresh) btnAiSupportRefresh.disabled = false;
      }
    }

    function openAiSupportModal(studentId, studentName){
      aiSupport = { studentId: Number(studentId||0), studentName: String(studentName||'') };

      if (aiSupportSub) {
        aiSupportSub.textContent = aiSupport.studentName ? aiSupport.studentName : ('#' + aiSupport.studentId);
      }

      if (aiSupportModal) {
        aiSupportModal.style.display = 'flex';
        aiSupportModal.setAttribute('aria-hidden', 'false');
      }
      clearAiSupportStatus();
      aiSupportMeta.textContent = '';
      aiSupportContent.innerHTML = '<div class="muted"><?=h(t('teacher.students.support_loading2', 'KI erstellt Vorschläge…'))?></div>';

      // Autoload (uses cache)
      loadAiSupportPlan(false);
    }

    function closeAiSupportModal(){
      if (!aiSupportModal) return;
      aiSupportModal.style.display = 'none';
      aiSupportModal.setAttribute('aria-hidden', 'true');
      aiSupport = { studentId: 0, studentName: '' };
      aiSupportLoading = false;
    }

    if (aiSupportModal) {
      aiSupportModal.addEventListener('click', (ev)=>{
        if (ev.target === aiSupportModal) closeAiSupportModal();
      });
    }
    if (btnAiSupportRefresh) btnAiSupportRefresh.addEventListener('click', ()=>{
      loadAiSupportPlan(true); // force refresh, bypass cache
    });

    function openAiClassModal(){
      if (!aiClassModal) return;
      aiClassModal.style.display = 'flex';
      aiClassModal.setAttribute('aria-hidden', 'false');
      resetAiClassPrompt();
      loadAiClassFeedback(false);
    }

    function closeAiClassModal(){
      if (!aiClassModal) return;
      aiClassModal.style.display = 'none';
      aiClassModal.setAttribute('aria-hidden', 'true');
      aiClassLoading = false;
    }

    if (aiClassModal) {
      aiClassModal.addEventListener('click', (ev)=>{
        if (ev.target === aiClassModal) closeAiClassModal();
      });
    }
    if (btnAiClassFeedback) btnAiClassFeedback.addEventListener('click', openAiClassModal);
    if (btnAiClassRefresh) btnAiClassRefresh.addEventListener('click', ()=>loadAiClassFeedback(true));
    if (btnAiClassPrompt) btnAiClassPrompt.addEventListener('click', ()=>{
      if (!aiClassPromptLoaded) {
        loadAiClassPrompt();
        return;
      }
      if (aiClassPromptWrap) {
        const visible = aiClassPromptWrap.style.display !== 'none';
        aiClassPromptWrap.style.display = visible ? 'none' : 'block';
        aiClassPromptWrap.open = !visible;
      }
    });
  </script>
<?php endif; ?>

<div class="card">
  <h2><?=h(t('teacher.students.add_manual', 'Schüler manuell anlegen'))?></h2>
  <form method="post" class="grid" style="grid-template-columns: 1fr 1fr 1fr; gap:12px; align-items:end;">
    <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
    <input type="hidden" name="action" value="add">
    <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">

    <div>
      <label><?=h(t('teacher.students.label_first_name', 'Vorname'))?></label>
      <input name="first_name" type="text" required value="<?=h((string)($addFormValues['first_name'] ?? ''))?>">
    </div>
    <div>
      <label><?=h(t('teacher.students.label_last_name', 'Nachname'))?></label>
      <input name="last_name" type="text" required value="<?=h((string)($addFormValues['last_name'] ?? ''))?>">
    </div>
    <div>
      <label><?=h(t('teacher.students.label_dob', 'Geburtsdatum'))?></label>
      <input name="date_of_birth" type="date" placeholder="<?=h(t('teacher.students.placeholder_dob', 'YYYY-MM-DD oder DD.MM.YYYY'))?>" value="<?=h((string)($addFormValues['date_of_birth'] ?? ''))?>">
    </div>
    <div>
      <label><?=h(t('teacher.students.label_email_student', 'E-Mail Kind'))?></label>
      <input name="email_student" type="email" autocomplete="email" value="<?=h((string)($addFormValues['email_student'] ?? ''))?>">
    </div>
    <div>
      <label><?=h(t('teacher.students.label_email_parent1', 'E-Mail Parent 1'))?></label>
      <input name="email_parent1" type="email" autocomplete="email" value="<?=h((string)($addFormValues['email_parent1'] ?? ''))?>">
    </div>
    <div>
      <label><?=h(t('teacher.students.label_email_parent2', 'E-Mail Parent 2'))?></label>
      <input name="email_parent2" type="email" autocomplete="email" value="<?=h((string)($addFormValues['email_parent2'] ?? ''))?>">
    </div>
    <?php if ($customFields): ?>
      <div style="grid-column: 1 / span 3; margin-top:6px;">
        <h3 style="margin:10px 0 0 0;"><?=h(t('teacher.students.additional_fields', 'Zusätzliche Felder'))?></h3>
      </div>
      <?php foreach ($customFields as $cf): ?>
        <div>
          <?php $label = student_custom_field_label($cf); ?>
          <label><?=h($label)?></label>
          <input name="custom[<?=h((string)$cf['field_key'])?>]" type="text" value="<?=h((string)($addFormValues['custom'][(string)$cf['field_key']] ?? ($cf['default_value'] ?? '')))?>">
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
    <div class="actions" style="justify-content:flex-start;">
      <button class="btn primary" type="submit"><?=h(t('teacher.students.btn_add', 'Anlegen'))?></button>
    </div>
  </form>
</div>

<div class="card">
  <h2><?=h(t('teacher.students.import_title', 'Schüler per Blackbaud-CSV importieren'))?></h2>
  <p class="muted"><?=t('teacher.students.import_hint', 'CSV-Export aus Blackbaud (oder ähnlich). Erwartete Spalten: <code>Student First Name</code>, <code>Student Last Name</code>, <code>Birth Date</code>. E-Mail-Spalten (optional): <code>Student Email</code>, <code>E-Mail Parent 1</code>, <code>E-Mail Parent 2</code>. Zusätzliche Felder werden per Spaltenname (Feld-Schlüssel oder Beschriftung, optional mit Präfix „Custom:“) zugeordnet. Vor dem Speichern wird die gesamte Liste mit der Klasse abgeglichen.')?></p>

  <form method="post" enctype="multipart/form-data" class="grid" style="grid-template-columns: 1fr auto; gap:12px; align-items:end;">
    <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
    <input type="hidden" name="action" value="import_csv">
    <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">

    <div>
      <label><?=h(t('teacher.students.import_label', 'CSV-Datei'))?></label>
      <input type="file" name="csv_file" accept=".csv,text/csv" required>
    </div>
    <div class="actions" style="justify-content:flex-start;">
      <a class="btn primary" type="submit" onclick="this.closest('form').submit(); return false;">
        <?=h(t('teacher.students.btn_import', 'Liste prüfen'))?>
      </a>
    </div>
  </form>
</div>

<?php if (is_array($studentListPreview)): ?>
  <?php
    $previewPlan = (array)($studentListPreview['plan'] ?? []);
    $previewStats = (array)($studentListPreview['stats'] ?? []);
    $previewMatches = (array)($previewPlan['matched'] ?? []);
    $previewNew = (array)($previewPlan['new'] ?? []);
    $previewMissing = (array)($previewPlan['missing'] ?? []);
    $previewSkipped = (array)($studentListPreview['skipped'] ?? []);
    $previewChanged = array_values(array_filter($previewMatches, static fn($row): bool => !empty($row['diff'])));
    $previewUnchanged = array_values(array_filter($previewMatches, static fn($row): bool => empty($row['diff'])));
  ?>
  <div class="card" id="student-list-preview" style="border:2px solid var(--primary, #2563eb);">
    <style>
      .student-field-choice{display:block;position:relative;padding:10px 12px;border:2px solid transparent;border-radius:8px;cursor:pointer;min-width:150px}
      .student-field-choice input{position:absolute;opacity:0;pointer-events:none}
      .student-field-choice:has(input:checked){border-color:var(--primary,#2563eb);background:rgba(37,99,235,.10);box-shadow:0 0 0 1px rgba(37,99,235,.14)}
      .student-field-choice:has(input:focus-visible){outline:3px solid rgba(37,99,235,.35);outline-offset:2px}
      .student-field-choice .choice-mark{display:none;margin-left:6px;font-weight:700}
      .student-field-choice:has(input:checked) .choice-mark{display:inline}
    </style>
    <h2 style="margin-top:0;"><?=h(t('teacher.students.reconcile_heading', 'Schülerliste abgleichen'))?></h2>
    <p class="muted">
      <?=h(strtr(t('teacher.students.reconcile_source', 'Vorschau für „{file}“. Es wurde noch nichts gespeichert.'), [
        '{file}' => (string)($studentListPreview['source_name'] ?? 'CSV'),
      ]))?>
    </p>
    <div class="row" style="gap:8px; flex-wrap:wrap; margin:12px 0 18px;">
      <span class="badge success"><?=h(strtr(t('teacher.students.reconcile_count_new', 'Neu: {count}'), ['{count}'=>(string)($previewStats['new'] ?? 0)]))?></span>
      <span class="badge warn"><?=h(strtr(t('teacher.students.reconcile_count_changed', 'Geändert: {count}'), ['{count}'=>(string)($previewStats['changed'] ?? 0)]))?></span>
      <span class="badge blue"><?=h(strtr(t('teacher.students.reconcile_count_unchanged', 'Unverändert: {count}'), ['{count}'=>(string)($previewStats['unchanged'] ?? 0)]))?></span>
      <span class="badge danger"><?=h(strtr(t('teacher.students.reconcile_count_missing', 'Nicht mehr in der Liste: {count}'), ['{count}'=>(string)($previewStats['missing'] ?? 0)]))?></span>
      <?php if ($previewSkipped): ?>
        <span class="badge"><?=h(strtr(t('teacher.students.reconcile_count_skipped', 'Nicht auswertbar: {count}'), ['{count}'=>(string)count($previewSkipped)]))?></span>
      <?php endif; ?>
    </div>

    <form method="post">
      <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
      <input type="hidden" name="action" value="apply_student_list_import">
      <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">
      <input type="hidden" name="preview_token" value="<?=h((string)($studentListPreview['token'] ?? ''))?>">

      <?php if ($previewNew): ?>
        <h3><?=h(t('teacher.students.reconcile_new_heading', 'Neue Schüler'))?></h3>
        <p class="muted"><?=h(t('teacher.students.reconcile_new_hint', 'Diese Schüler werden neu angelegt oder – falls bereits ein zentrales Profil vorhanden ist – dieser Klasse zugeordnet.'))?></p>
        <div style="overflow:auto;">
          <table>
            <thead><tr>
              <th><?=h(t('teacher.students.reconcile_apply', 'Übernehmen'))?></th>
              <th><?=h(t('teacher.students.col_name', 'Name'))?></th>
              <th><?=h(t('teacher.students.label_dob', 'Geburtsdatum'))?></th>
              <th><?=h(t('teacher.students.reconcile_result', 'Einordnung'))?></th>
            </tr></thead>
            <tbody>
              <?php foreach ($previewNew as $newStudent): ?>
                <?php $rowKey = (string)($newStudent['row_key'] ?? ''); ?>
                <tr>
                  <td><input type="checkbox" name="add_new[<?=h($rowKey)?>]" value="1" checked aria-label="<?=h(t('teacher.students.reconcile_apply', 'Übernehmen'))?>"></td>
                  <td><strong><?=h(trim((string)($newStudent['first_name'] ?? '') . ' ' . (string)($newStudent['last_name'] ?? '')))?></strong></td>
                  <td><?=h(student_birth_date_display((string)($newStudent['date_of_birth'] ?? '')))?></td>
                  <td>
                    <?php if (!empty($newStudent['existing_profile_id'])): ?>
                      <span class="badge blue"><?=h(t('teacher.students.reconcile_existing_profile', 'Neu in der Klasse · Profil vorhanden'))?></span>
                      <?php if (!empty($newStudent['profile_diff'])): ?>
                        <div style="overflow:auto; margin-top:10px;">
                          <table style="min-width:520px; margin:0;">
                            <thead><tr>
                              <th><?=h(t('teacher.students.reconcile_field', 'Feld'))?></th>
                              <th><span class="badge blue"><?=h(t('teacher.students.reconcile_existing', 'Bestehend'))?></span></th>
                              <th><span class="badge success"><?=h(t('teacher.students.reconcile_uploaded', 'Neue Liste'))?></span></th>
                            </tr></thead>
                            <tbody>
                              <?php foreach ((array)$newStudent['profile_diff'] as $difference): ?>
                                <?php $differenceField = (string)($difference['field'] ?? ''); ?>
                                <tr>
                                  <td><strong><?=h((string)($difference['label'] ?? ''))?></strong></td>
                                  <td>
                                    <label class="student-field-choice">
                                      <input type="radio" name="new_profile_field[<?=h($rowKey)?>][<?=h($differenceField)?>]" value="existing" aria-label="<?=h(t('teacher.students.reconcile_keep_this_value', 'Diesen bestehenden Wert beibehalten'))?>">
                                      <?=h(student_list_difference_display((array)$difference, 'current'))?><span class="choice-mark" aria-hidden="true">✓</span>
                                    </label>
                                  </td>
                                  <td>
                                    <label class="student-field-choice">
                                      <input type="radio" name="new_profile_field[<?=h($rowKey)?>][<?=h($differenceField)?>]" value="uploaded" checked aria-label="<?=h(t('teacher.students.reconcile_use_this_value', 'Diesen Wert aus der neuen Liste übernehmen'))?>">
                                      <strong><?=h(student_list_difference_display((array)$difference, 'uploaded'))?></strong><span class="choice-mark" aria-hidden="true">✓</span>
                                    </label>
                                  </td>
                                </tr>
                              <?php endforeach; ?>
                            </tbody>
                          </table>
                        </div>
                      <?php endif; ?>
                    <?php else: ?>
                      <span class="badge success"><?=h(t('teacher.students.reconcile_completely_new', 'Komplett neu'))?></span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>

      <?php if ($previewChanged): ?>
        <h3 style="margin-top:22px;"><?=h(t('teacher.students.reconcile_changed_heading', 'Veränderte Daten'))?></h3>
        <p class="muted"><?=h(t('teacher.students.reconcile_changed_hint', 'Klicke bei jeder Änderung direkt auf den Wert, der gelten soll. Die neue Liste ist standardmäßig ausgewählt.'))?></p>
        <div style="overflow:auto;">
          <table>
            <thead><tr>
              <th><?=h(t('teacher.students.col_name', 'Name'))?></th>
              <th><?=h(t('teacher.students.reconcile_differences', 'Unterschiede (vorhanden → neue Liste)'))?></th>
            </tr></thead>
            <tbody>
              <?php foreach ($previewChanged as $match): ?>
                <?php $studentId = (int)($match['student_id'] ?? 0); ?>
                <tr>
                  <td><strong><?=h((string)($match['name'] ?? ''))?></strong></td>
                  <td>
                    <div style="overflow:auto;">
                      <table style="min-width:520px; margin:0;">
                        <thead><tr>
                          <th><?=h(t('teacher.students.reconcile_field', 'Feld'))?></th>
                          <th><span class="badge blue"><?=h(t('teacher.students.reconcile_existing', 'Bestehend'))?></span></th>
                          <th><span class="badge success"><?=h(t('teacher.students.reconcile_uploaded', 'Neue Liste'))?></span></th>
                        </tr></thead>
                        <tbody>
                          <?php foreach ((array)($match['diff'] ?? []) as $difference): ?>
                            <?php $differenceField = (string)($difference['field'] ?? ''); ?>
                            <tr>
                              <td><strong><?=h((string)($difference['label'] ?? ''))?></strong></td>
                              <td>
                                <label class="student-field-choice">
                                  <input type="radio" name="field_choice[<?=h((string)$studentId)?>][<?=h($differenceField)?>]" value="existing" aria-label="<?=h(t('teacher.students.reconcile_keep_this_value', 'Diesen bestehenden Wert beibehalten'))?>">
                                  <?=h(student_list_difference_display((array)$difference, 'current'))?><span class="choice-mark" aria-hidden="true">✓</span>
                                </label>
                              </td>
                              <td>
                                <label class="student-field-choice">
                                  <input type="radio" name="field_choice[<?=h((string)$studentId)?>][<?=h($differenceField)?>]" value="uploaded" checked aria-label="<?=h(t('teacher.students.reconcile_use_this_value', 'Diesen Wert aus der neuen Liste übernehmen'))?>">
                                  <strong><?=h(student_list_difference_display((array)$difference, 'uploaded'))?></strong><span class="choice-mark" aria-hidden="true">✓</span>
                                </label>
                              </td>
                            </tr>
                          <?php endforeach; ?>
                        </tbody>
                      </table>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>

      <?php if ($previewMissing): ?>
        <h3 style="margin-top:22px;"><?=h(t('teacher.students.reconcile_missing_heading', 'Nicht mehr in der neuen Liste'))?></h3>
        <p class="muted"><?=h(t('teacher.students.reconcile_missing_hint', 'Wähle ausdrücklich aus, welche Schüler ab diesem Schulhalbjahr aus ihren Klassenzuordnungen entfernt werden sollen. Frühere Zuordnungen, das zentrale Profil und vorhandene Berichte bleiben erhalten.'))?></p>
        <div class="panel" style="display:grid; gap:8px;">
          <?php foreach ($previewMissing as $missingStudent): ?>
            <?php $missingId = (int)($missingStudent['id'] ?? 0); ?>
            <label style="display:flex; gap:10px; align-items:center;">
              <input type="checkbox" name="remove_student[<?=h((string)$missingId)?>]" value="1">
              <span><strong><?=h(trim((string)($missingStudent['first_name'] ?? '') . ' ' . (string)($missingStudent['last_name'] ?? '')))?></strong> · <?=h(student_birth_date_display((string)($missingStudent['date_of_birth'] ?? '')))?></span>
              <span class="badge danger"><?=h(t('teacher.students.reconcile_remove_from_class', 'Aus Klasse entfernen'))?></span>
            </label>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <?php if ($previewUnchanged): ?>
        <details style="margin-top:22px;">
          <summary class="btn secondary" style="display:inline-block; cursor:pointer;"><?=h(strtr(t('teacher.students.reconcile_unchanged_heading', 'Unveränderte Schüler anzeigen ({count})'), ['{count}'=>(string)count($previewUnchanged)]))?></summary>
          <ul>
            <?php foreach ($previewUnchanged as $match): ?><li><?=h((string)($match['name'] ?? ''))?></li><?php endforeach; ?>
          </ul>
        </details>
      <?php endif; ?>

      <?php if ($previewSkipped): ?>
        <details style="margin-top:14px;">
          <summary class="btn secondary" style="display:inline-block; cursor:pointer;"><?=h(strtr(t('teacher.students.reconcile_skipped_heading', 'Nicht auswertbare Zeilen anzeigen ({count})'), ['{count}'=>(string)count($previewSkipped)]))?></summary>
          <ul>
            <?php foreach ($previewSkipped as $skippedRow): ?>
              <li><strong><?=h((string)($skippedRow['name'] ?? ''))?>:</strong> <?=h((string)($skippedRow['reason'] ?? ''))?></li>
            <?php endforeach; ?>
          </ul>
        </details>
      <?php endif; ?>

      <div class="panel" style="margin-top:22px;">
        <label style="display:flex; gap:10px; align-items:flex-start;">
          <input type="checkbox" name="confirm_reconciliation" value="1" required>
          <span><?=h(t('teacher.students.reconcile_confirm', 'Ich habe die markierten neuen, geänderten und zu entfernenden Schüler geprüft.'))?></span>
        </label>
      </div>
      <div class="actions" style="justify-content:flex-start; margin-top:12px;">
        <button class="btn primary" type="submit"><?=h(t('teacher.students.reconcile_submit', 'Abgleich übernehmen'))?></button>
      </div>
    </form>
  </div>
  <?php if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['action'] ?? '') === 'import_csv'): ?>
    <script>
      window.addEventListener('load', () => {
        window.requestAnimationFrame(() => {
          document.getElementById('student-list-preview')?.scrollIntoView({behavior: 'smooth', block: 'start'});
        });
      });
    </script>
  <?php endif; ?>
<?php endif; ?>

<div class="card">
  <h2><?=h(t('teacher.students.copy_title', 'Schüler aus Vorjahr übernehmen'))?></h2>
  <p class="muted"><?=h(t('teacher.students.copy_hint', 'Kopiert aktive Schüler aus einer anderen Klasse in diese Klasse. Du kannst einzelne Schüler ausschließen.'))?></p>

  <?php if (!$sourceClasses): ?>
    <div class="alert"><?=h(t('teacher.students.copy_none', 'Keine Quellklassen verfügbar (dir sind keine weiteren Klassen zugeordnet).'))?></div>
  <?php else: ?>
    <form method="post" id="copyForm">
      <input type="hidden" name="csrf_token" value="<?=h(csrf_token())?>">
      <input type="hidden" name="action" value="copy_from">
      <input type="hidden" name="class_id" value="<?=h((string)$classId)?>">

      <div class="grid" style="grid-template-columns: 320px auto; gap:12px; align-items:start;">
        <div>
          <label><?=h(t('teacher.students.copy_source', 'Quelle'))?></label>
          <select name="source_class_id" id="sourceClass" required>
            <option value=""><?=h(t('teacher.students.copy_choose', '— wählen —'))?></option>
            <?php foreach ($sourceClasses as $c): ?>
              <option value="<?=h((string)$c['id'])?>"><?=h((string)$c['school_year'])?> · <?=h(period_label_display($c['period_label'] ?? 'Standard'))?> · <?=h(class_display($c))?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div>
          <label><?=h(t('teacher.students.copy_exclude', 'Schüler ausschließen'))?></label>
          <div class="panel" style="max-height: 260px; overflow:auto;" id="excludeBox">
            <div class="muted"><?=h(t('teacher.students.copy_choose_first', 'Wähle zuerst eine Quelle.'))?></div>
          </div>
        </div>
      </div>

      <div class="actions" style="justify-content:flex-start; margin-top:12px;">
        <a class="btn secondary" type="button" id="btnSelectNone"><?=h(t('teacher.students.copy_select_none', 'Keinen ausschließen'))?></a>
        <a class="btn secondary" type="button" id="btnSelectAll"><?=h(t('teacher.students.copy_select_all', 'Alle ausschließen'))?></a>
        <a class="btn primary" type="submit" onclick="this.closest('form').submit(); return false;">
          <?=h(t('teacher.students.copy_submit', 'Übernehmen'))?>
        </a>
      </div>
    </form>

    <script>
      const csrfToken = <?=json_encode(csrf_token())?>;
      const sourceSel = document.getElementById('sourceClass');
      const excludeBox = document.getElementById('excludeBox');
      const btnNone = document.getElementById('btnSelectNone');
      const btnAll = document.getElementById('btnSelectAll');
      const studentDateLocale = <?=json_encode(ui_lang() === 'en' ? 'en-US' : 'de-DE')?>;

      function formatStudentBirthDate(iso){
        const match = String(iso || '').match(/^(\d{4})-(\d{2})-(\d{2})$/);
        if (!match) return String(iso || '');
        const parts = studentDateLocale === 'en-US'
          ? [match[2], match[3], match[1]]
          : [match[3], match[2], match[1]];
        return parts.join(studentDateLocale === 'en-US' ? '/' : '.');
      }

      function setAllChecked(checked){
        excludeBox.querySelectorAll('input[type="checkbox"]').forEach(cb=>{ cb.checked = checked; });
      }
      btnNone.addEventListener('click', ()=>setAllChecked(false));
      btnAll.addEventListener('click', ()=>setAllChecked(true));

      async function loadSourceStudents(classId){
        excludeBox.innerHTML = '<div class="muted"><?=h(t('teacher.students.copy_loading', 'Lade…'))?></div>';
        const url = <?=json_encode(url('teacher/students_source_api.php'))?> + '?source_class_id=' + encodeURIComponent(classId);
        const res = await fetch(url, { headers: { 'X-CSRF-Token': csrfToken } });
        const data = await res.json();
        if (!data.ok) {
          excludeBox.innerHTML = '<div class="alert danger"><strong>' + (data.error || <?=json_encode(t('teacher.students.copy_error_fallback', 'Fehler'))?>) + '</strong></div>';
          return;
        }
        const items = data.students || [];
        if (!items.length) {
          excludeBox.innerHTML = '<div class="muted"><?=h(t('teacher.students.copy_no_students', 'Keine aktiven Schüler in der Quelle.'))?></div>';
          return;
        }
        excludeBox.innerHTML = '';
        items.forEach(s=>{
          const id = Number(s.id);
          const line = document.createElement('label');
          line.style.display = 'flex';
          line.style.gap = '10px';
          line.style.alignItems = 'center';
          line.style.padding = '6px 4px';
          line.style.borderBottom = '1px solid var(--border)';
          const cb = document.createElement('input');
          cb.type = 'checkbox';
          cb.name = 'exclude_ids[]';
          cb.value = String(id);
          const txt = document.createElement('div');
          txt.textContent = (s.last_name || '') + ', ' + (s.first_name || '') + (s.date_of_birth ? (' (' + formatStudentBirthDate(s.date_of_birth) + ')') : '');
          line.appendChild(cb);
          line.appendChild(txt);
          excludeBox.appendChild(line);
        });
      }

      sourceSel.addEventListener('change', ()=>{
        const v = sourceSel.value;
        if (!v) {
          excludeBox.innerHTML = '<div class="muted">Wähle zuerst eine Quelle.</div>';
          return;
        }
        loadSourceStudents(v);
      });
    </script>
  <?php endif; ?>
</div>

<div id="rowActionMenu" class="nav-dropdown action-dropdown-menu hidden" role="menu" aria-hidden="true"></div>

<script>
document.addEventListener('DOMContentLoaded', function () {
  const menu = document.getElementById('rowActionMenu');
  if (!menu) return;

  let currentButton = null;

  const closeMenu = () => {
    if (!currentButton) return;
    currentButton.setAttribute('aria-expanded', 'false');
    currentButton = null;
    menu.classList.add('hidden');
    menu.classList.remove('open');
    menu.setAttribute('aria-hidden', 'true');
    menu.innerHTML = '';
  };

  const positionMenu = () => {
    if (!currentButton) return;
    // The menu is portalled to the document body and uses fixed positioning.
    // Therefore all coordinates must stay viewport-relative; adding scrollY
    // would move the menu outside the visible window on longer class pages.
    menu.style.position = 'fixed';
    const rect = currentButton.getBoundingClientRect();
    const viewportWidth = document.documentElement.clientWidth;
    const viewportHeight = document.documentElement.clientHeight;
    const margin = 8;
    const gap = 6;

    menu.style.maxHeight = '';
    menu.style.overflowY = 'auto';
    const fullHeight = menu.scrollHeight;
    const spaceBelow = Math.max(0, viewportHeight - rect.bottom - gap - margin);
    const spaceAbove = Math.max(0, rect.top - gap - margin);
    const openUpward = spaceBelow < fullHeight && spaceAbove > spaceBelow;
    const availableHeight = Math.max(80, openUpward ? spaceAbove : spaceBelow);
    const renderedHeight = Math.min(fullHeight, availableHeight);

    menu.style.maxHeight = `${availableHeight}px`;
    menu.dataset.placement = openUpward ? 'top' : 'bottom';

    const maxLeft = viewportWidth - menu.offsetWidth - margin;
    const left = Math.max(margin, Math.min(rect.right - menu.offsetWidth, maxLeft));
    const top = openUpward
      ? Math.max(margin, rect.top - gap - renderedHeight)
      : Math.min(rect.bottom + gap, viewportHeight - margin - renderedHeight);
    menu.style.left = `${left}px`;
    menu.style.top = `${top}px`;
  };

  const openMenu = (button, template) => {
    if (currentButton === button) {
      closeMenu();
      return;
    }
    if (currentButton) {
      currentButton.setAttribute('aria-expanded', 'false');
    }
    menu.innerHTML = '';
    if (template && template.content) {
      menu.appendChild(template.content.cloneNode(true));
    }
    menu.classList.remove('hidden');
    menu.classList.add('open');
    menu.setAttribute('aria-hidden', 'false');
    button.setAttribute('aria-expanded', 'true');
    currentButton = button;
    positionMenu();
  };

  document.addEventListener('click', function (event) {
    const button = event.target.closest('.action-menu-toggle');
    if (button) {
      event.preventDefault();
      const wrapper = button.closest('.action-menu');
      const template = wrapper ? wrapper.querySelector('.action-menu-template') : null;
      openMenu(button, template);
      return;
    }
    if (menu.contains(event.target)) return;
    closeMenu();
  });

  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
      closeMenu();
    }
  });

  window.addEventListener('resize', closeMenu);
  window.addEventListener('scroll', closeMenu, true);
});
</script>

<?php render_teacher_footer(); ?>
