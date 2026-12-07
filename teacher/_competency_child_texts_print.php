<?php
declare(strict_types=1);

if (!isset($templates, $templateId)) {
  http_response_code(404);
  exit;
}

$printLanguage = $_GET['print_lang'];
if (!in_array($printLanguage, ['de', 'en', 'both'], true) || !isset($templates[$requestedTemplateId])) {
  http_response_code(400);
  echo h(ui_lang() === 'en' ? 'Select an available template and print language.' : 'Wähle eine verfügbare Vorlage und Drucksprache.');
  return;
}

$languages = $printLanguage === 'both' ? ['de', 'en'] : [$printLanguage];
$pageLanguage = $printLanguage === 'both' ? ui_lang() : $printLanguage;
$isEnglish = $pageLanguage === 'en';
$title = $isEnglish ? 'Competency wording for children' : 'Kindertexte für Kompetenzen';
$template = $templates[$templateId];
$catalog = competency_child_text_catalog($pdo, $templateId);
$overrides = competency_child_text_overrides($pdo, $templateId);
?>
<!doctype html>
<html lang="<?=h($pageLanguage)?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?=h($title . ' · ' . $template['name'])?></title>
  <style>
    body { margin: 1rem auto; padding: 0 1rem; max-width: 55rem; color: #171717; font: 1rem/1.4 system-ui, sans-serif; }
    nav { display: flex; gap: 1rem; align-items: center; }
    h1 { margin-bottom: .3rem; font-size: 1.5rem; }
    h2 { margin: 0 0 .35rem; font-size: 1rem; }
    article { padding: .65rem 0; border-top: 1px solid #999; break-inside: avoid; }
    .texts { display: flex; gap: 1rem; }
    .wording { flex: 1; min-width: 0; }
    .wording p { white-space: pre-wrap; overflow-wrap: anywhere; margin: .15rem 0; }
    .wording dl { margin: .3rem 0 0; }
    .wording dt { font-size: .9em; font-weight: 600; }
    .wording dd { margin: 0 0 .45rem; }
    .writing-line { height: 1.2rem; border-bottom: 1px solid #aaa; }
    @page { margin: 13mm; }
    @media print {
      body { margin: 0; padding: 0; max-width: none; font-size: 10pt; }
      nav { display: none; }
    }
  </style>
</head>
<body>
  <nav>
    <a href="<?=h(url('teacher/competency_child_texts.php?template_id=' . $templateId))?>"><?=h($isEnglish ? 'Back to the template' : 'Zurück zur Vorlage')?></a>
    <button type="button" onclick="window.print()"><?=h($isEnglish ? 'Print' : 'Drucken')?></button>
  </nav>
  <h1><?=h($title)?></h1>
  <p><?=h((string)$template['name'])?> · v<?=h((string)$template['template_version'])?></p>

  <?php foreach ($catalog as $item):
    $override = $overrides[$item['competency_key']] ?? [];
    $reference = $item['code'] !== '' ? $item['code'] : $item['field_name'];
    $heading = [$reference];
    foreach ($languages as $lang) {
      $area = implode(' / ', array_filter([$item['category_' . $lang], $item['subcategory_' . $lang]]));
      if ($area !== '' && !in_array($area, $heading, true)) $heading[] = $area;
    }
  ?>
    <article>
      <h2><?=h(implode(' · ', $heading))?></h2>
      <div class="texts">
        <?php foreach ($languages as $lang):
          $original = $item['teacher_text_' . $lang];
          $value = trim((string)($override['child_text_' . $lang] ?? ''));
          if ($value === '') $value = $item['original_child_text_' . $lang];
        ?>
          <section class="wording" lang="<?=h($lang)?>">
            <?php if (count($languages) > 1): ?><strong><?= $lang === 'en' ? 'English' : 'Deutsch' ?></strong><?php endif; ?>
            <dl>
              <dt><?= $lang === 'en' ? 'Original competency wording' : 'Originalwortlaut der Kompetenz' ?></dt>
              <dd><p><?=h($original !== '' ? $original : ($lang === 'en' ? 'No English original available' : 'Kein deutscher Originalwortlaut vorhanden'))?></p></dd>
              <dt><?= $lang === 'en' ? 'Child-friendly wording' : 'Kindertext' ?></dt>
              <dd><p><?=h($value !== '' ? $value : ($lang === 'en' ? 'No English text yet' : 'Noch kein deutscher Text'))?></p></dd>
            </dl>
            <div class="writing-line" aria-hidden="true"></div>
            <div class="writing-line" aria-hidden="true"></div>
          </section>
        <?php endforeach; ?>
      </div>
    </article>
  <?php endforeach; ?>
</body>
</html>
