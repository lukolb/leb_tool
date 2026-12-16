<?php
declare(strict_types=1);

/**
 * Calculate how many students have completed every applicable field in each
 * child category. Fields locked for one report (for example through a paired
 * teacher value such as "n/a") do not block that student's category.
 *
 * @param array<string,array<string,mixed>> $groups
 * @param array<int,int> $reportMap student id => report id
 * @param array<int,array<int,bool>> $completedByReportField report id => field ids
 * @param array<string|int,array<int,bool>> $lockedByReportField report id => field ids
 * @return array<string,array<string,int|float|null>>
 */
function calculate_child_group_progress(
  array $groups,
  array $studentIds,
  array $reportMap,
  array $completedByReportField,
  array $lockedByReportField
): array {
  $studentIds = array_values(array_unique(array_filter(array_map('intval', $studentIds), static fn($id) => $id > 0)));
  if (!$groups || !$studentIds) return [];

  $out = [];
  $studentsTotal = count($studentIds);
  foreach ($groups as $groupKey => $groupData) {
    $groupFieldIds = array_values(array_unique(array_filter(
      array_map('intval', (array)($groupData['field_ids'] ?? [])),
      static fn($id) => $id > 0
    )));
    $effectiveGroupFieldIds = [];
    foreach ($groupFieldIds as $fieldId) {
      $lockedForWholeClass = true;
      foreach ($studentIds as $studentId) {
        $reportId = (int)($reportMap[$studentId] ?? 0);
        if ($reportId <= 0 || empty($lockedByReportField[(string)$reportId][$fieldId])) {
          $lockedForWholeClass = false;
          break;
        }
      }
      if (!$lockedForWholeClass) $effectiveGroupFieldIds[] = $fieldId;
    }
    $done = 0;
    if ($groupFieldIds) {
      foreach ($studentIds as $studentId) {
        $reportId = (int)($reportMap[$studentId] ?? 0);
        $applicable = 0;
        $complete = true;
        foreach ($effectiveGroupFieldIds as $fieldId) {
          if ($reportId > 0 && !empty($lockedByReportField[(string)$reportId][$fieldId])) continue;
          $applicable++;
          if ($reportId <= 0 || empty($completedByReportField[$reportId][$fieldId])) $complete = false;
        }
        if ($applicable === 0 || $complete) $done++;
      }
    }
    $out[(string)$groupKey] = [
      'students_done' => $done,
      'students_total' => $studentsTotal,
      'fields_total' => count($effectiveGroupFieldIds),
      'students_percent' => $studentsTotal > 0 ? round(($done / $studentsTotal) * 100) : null,
    ];
  }
  return $out;
}
