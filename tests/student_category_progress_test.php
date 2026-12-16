<?php
declare(strict_types=1);

require_once __DIR__ . '/../shared/student_progress.php';

function student_category_progress_assert(bool $condition, string $message): void {
  if ($condition) return;
  fwrite(STDERR, "student_category_progress_test: {$message}\n");
  exit(1);
}

$groups = [
  'Kunst' => ['field_ids' => [10, 20, 20]],
  'Musik' => ['field_ids' => [30]],
];
$studentIds = [1, 2, 3, 4, 4];
$reportMap = [1 => 101, 2 => 102, 3 => 103];
$completedByReportField = [
  101 => [10 => true, 20 => true, 30 => true],
  102 => [10 => true],
];
$lockedByReportField = [
  '102' => [20 => true],
  '103' => [10 => true, 20 => true],
];

$progress = calculate_child_group_progress(
  $groups,
  $studentIds,
  $reportMap,
  $completedByReportField,
  $lockedByReportField
);

student_category_progress_assert(($progress['Kunst']['students_done'] ?? null) === 3, 'filled, partially locked, and fully locked categories must all count as complete');
student_category_progress_assert(($progress['Kunst']['students_total'] ?? null) === 4, 'duplicate student ids must not inflate the class total');
student_category_progress_assert(($progress['Kunst']['fields_total'] ?? null) === 2, 'duplicate field ids must not inflate the category total');
student_category_progress_assert(($progress['Kunst']['students_percent'] ?? null) === 75.0, 'the category percentage must use the corrected student totals');
student_category_progress_assert(($progress['Musik']['students_done'] ?? null) === 1, 'an untouched applicable field must remain incomplete');

$classWideProgress = calculate_child_group_progress(
  ['Sport' => ['field_ids' => [40, 50]]],
  [1, 2],
  [1 => 101, 2 => 102],
  [101 => [50 => true], 102 => [50 => true]],
  ['101' => [40 => true], '102' => [40 => true]]
);
student_category_progress_assert(($classWideProgress['Sport']['fields_total'] ?? null) === 1, 'a class-wide n/a field must be removed from the category field count');
student_category_progress_assert(($classWideProgress['Sport']['students_done'] ?? null) === 2, 'a class-wide n/a field must not block category completion');

$studentsSource = (string)file_get_contents(__DIR__ . '/../teacher/students.php');
student_category_progress_assert(
  str_contains($studentsSource, 'load_student_progress_locked_child_fields($pdo, $templateId, $reportIds, $fieldIds)')
    && str_contains($studentsSource, '$completedByReportField[$rid][$fid] = true')
    && substr_count($studentsSource, 'build_child_group_progress($pdo, $templateId,') >= 1
    && str_contains($studentsSource, 'build_child_group_progress($pdo, $tplIdForUi,'),
  'both regular and delegated category progress must use unique values and per-student n/a locks'
);

fwrite(STDOUT, "student_category_progress_test: OK\n");
