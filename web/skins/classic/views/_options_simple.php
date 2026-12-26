<?php
//
// ZoneMinder web simple options pages
// Copyright (C) 2026 ZoneMinder Inc
//
// This program is free software; you can redistribute it and/or
// modify it under the terms of the GNU General Public License
// as published by the Free Software Foundation; either version 2
// of the License, or (at your option) any later version.
//
// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with this program; if not, write to the Free Software
//

// Draws a simple Options page ($page), or the settings that match $search. Both
// come from options.php, as does $canEdit. A page has the options whose category
// names it, each drawn from its type, and the rows of includes/option_rules.php.
// js/simple-options.js does what happens as they are changed.

require_once('includes/option_rules.php');

// A row is an array with
//   name      what it is posted as
//   label, help (HTML), more (the option with the rest of its help)
//   option    the name of the option, '' for a filter
//   page, tab where it is
//   kind      switch, select, text, textarea, number, password, or '' with html
//   value, saved, choices, disabled, note, requires, html

function simpleOptionRow(array $option, array $values, array $files, bool $canEdit, array $posted): array {
  list($tab, $page) = optionCategory($option['Category']);
  $name = $option['Name'];
  $state = optionState($option, $values, $files, $canEdit);
  $choices = $option['Type'] == 'boolean' ? [] : simpleOptionChoices($option, $values);
  $help = optionText($option, 'Help');
  $kinds = ['boolean' => 'switch', 'text' => 'textarea', 'integer' => 'number'];
  $value = $state['value'];
  if ($state['changeable'] and isset($posted[$name]) and is_scalar($posted[$name])) $value = (string)$posted[$name];
  $row = [
    'name'     => "newConfig[$name]",
    'label'    => optionText($option, 'Prompt'),
    'help'     => optionHelp($help, true),
    'more'     => (!$page and optionHelp($help, true) != optionHelp($help)) ? $name : '',
    'option'   => $name,
    'page'     => $page,
    'tab'      => $tab,
    'kind'     => $choices ? 'select' : ($state['secret'] ? 'password' : ($kinds[$option['Type']] ?? 'text')),
    'value'    => (string)$value,
    'saved'    => (string)$state['value'],
    'choices'  => $choices,
    'disabled' => !$state['changeable'],
    'note'     => '',
    'requires' => (string)$option['Requires'],
  ];
  if ($state['file'] or !empty($option['System'])) $row['note'] = translate('OptionsSetInFile');
  else if ($state['hidden']) $row['note'] = translate('PrivateValueHidden');

  if ($name == 'ZM_TIMEZONE' and $computer = computerTimezone()) {
    $now = new DateTime('now', new DateTimeZone($computer));
    $here = new DateTime('now', new DateTimeZone(($state['value'] and in_array($state['value'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC))) ? $state['value'] : date_default_timezone_get()));
    if ($now->getOffset() == $here->getOffset()) $row['help'] .= ' '.validHtmlStr(sprintf(translate('OptionsTimezone'), $computer));
    else $row['note'] = sprintf(translate('OptionsTimezoneDiffers'), $computer);
  } else if ($name == 'ZM_CHECK_FOR_UPDATES') {
    $row['help'] .= ' '.validHtmlStr(sprintf(translate('OptionsVersion'), ZM_VERSION));
  }
  return $row;
}

// A row that is a filter. $rule is what option_rules.php says about it.
function simpleRuleRow(string $name, string $page, string $label, string $help, array $rule, array $more, bool $canEdit, $posted): array {
  $value = (string)($more['value'] ?? $rule['value']);
  $row = $more + ['name' => $name, 'label' => $label, 'help' => $help, 'more' => '', 'option' => '', 'page' => $page, 'tab' => '',
    'kind' => 'select', 'choices' => [], 'disabled' => !$canEdit, 'note' => '', 'requires' => ''];
  $row['value'] = (is_string($posted) and $canEdit) ? $posted : $value;
  $row['saved'] = $value;
  if ($rule['changed']) {
    $row['kind'] = '';
    $row['html'] = '<p>'.translate('OptionsRuleChanged').' <a href="?view=filter&amp;Id='.$rule['filter']->Id().'">'.translate('OptionsRuleOpen').'</a></p>';
  }
  return $row;
}

function simpleDiskRows(bool $canEdit, array $posted): array {
  global $dateFormatter;
  $rows = [];
  $disks = ruleDisks();
  $oldest = dbFetchOne('SELECT MIN(`StartDateTime`) AS `Oldest` FROM `Events`', 'Oldest');
  if (severalServers()) {
    $rows[] = ['name' => '', 'label' => translate('OptionsDisk'), 'help' => '', 'more' => '', 'option' => '', 'page' => 'recordings', 'tab' => '', 'kind' => '',
      'note' => '', 'requires' => '', 'disabled' => true, 'html' => '<p>'.translate('OptionsDiskServers').' <a href="?view=filter">'.translate('OptionsRuleOpenAll').'</a></p>'];
  } else foreach ($disks as $i => $disk) {
    $rule = diskRule($disk);
    $choices = ['0' => translate('OptionsDiskNever')];
    $percents = array_unique(array_merge([70, 80, 85, 90, 95, 98], $rule['value'] ? [$rule['value']] : []));
    sort($percents);
    foreach ($percents as $percent) $choices[$percent] = sprintf(translate('OptionsDiskAt'), $percent);
    $help = $i ? '' : translate('OptionsDiskHelp').($oldest ? ' '.sprintf(translate('OptionsDiskOldest'), validHtmlStr($dateFormatter->format(strtotime($oldest)))) : '')
      .' '.translate('OptionsDiskMore');
    if ($rule['all']) $help .= ' '.translate('OptionsDiskAll');
    $label = count($disks) > 1 ? sprintf(translate('OptionsDiskNamed'), $disk->Name()) : translate('OptionsDisk');
    $rows[] = simpleRuleRow('rule[disk]['.$disk->Id().']', 'recordings', $label, $help, $rule, ['choices' => $choices], $canEdit, $posted['disk'][$disk->Id()] ?? null);
  }

  $rule = ageRule();
  $choices = ['0' => translate('OptionsAgeNever')];
  $ages = array_unique(array_merge([7, 14, 30, 60, 90, 180, 365], $rule['value'] ? [$rule['value']] : []));
  sort($ages);
  foreach ($ages as $days) $choices[$days] = sprintf(translate('OptionsAgeAfter'), optionDuration($days * 86400));
  $rows[] = simpleRuleRow('rule[age]', 'recordings', translate('OptionsAge'), translate('OptionsAgeHelp'), $rule, ['choices' => $choices], $canEdit, $posted['age'] ?? null);

  $html = '';
  foreach ($disks as $disk) {
    $html .= '<p>'.validHtmlStr($disk->Name()).'<span class="help">'.validHtmlStr($disk->Path()).'</span></p>';
    $total = file_exists($disk->Path()) ? $disk->disk_total_space() : 0;
    if (!$total) continue;
    $used = $disk->disk_used_space();
    $html .= '<div class="use"><i style="width:'.min(100, round(100 * $used / $total)).'%"></i></div><p class="help">'
      .sprintf(translate('OptionsDiskUse'), human_filesize($used, 1), human_filesize($total, 1)).'</p>';
  }
  $rows[] = ['name' => '', 'label' => translate('OptionsStorage'), 'help' => '', 'more' => '', 'option' => '', 'page' => 'recordings', 'tab' => '', 'kind' => '',
    'note' => '', 'requires' => '', 'disabled' => true, 'html' => $html.'<p><a href="?view=options&amp;tab=storage">'.translate('OptionsStorageManage').'</a></p>'];
  return $rows;
}

function simpleEmailRows(array $values, bool $canEdit, array $posted): array {
  $rule = emailRule(!empty($values['ZM_OPT_EMAIL']));
  $filters = '<a href="?view=filter">'.translate('OptionsEmailFilters').'</a>';
  $rows = [simpleRuleRow('rule[email]', 'alerts', translate('OptionsEmailWhen'), sprintf(translate('OptionsEmailWhenHelp'), $filters), $rule,
    ['requires' => 'ZM_OPT_EMAIL=1', 'choices' => ['motion' => translate('OptionsEmailMotion'), 'own' => translate('OptionsEmailOwn')]], $canEdit, $posted['email'] ?? null)];
  if (!$rule['changed']) {
    $rows[] = simpleRuleRow('rule[email_to]', 'alerts', translate('OptionsEmailTo'), translate('OptionsEmailToHelp'), $rule,
      ['requires' => 'ZM_OPT_EMAIL=1;rule[email]=motion', 'kind' => 'text', 'value' => $rule['to']], $canEdit, $posted['email_to'] ?? null);
  }
  return $rows;
}

// Every row there is, in the order they are shown
function simpleOptionRows(array $options, array $values, array $files, bool $canEdit, array $posted, array $postedRules): array {
  $rows = simpleDiskRows($canEdit, $postedRules);
  foreach ($options as $option) {
    if (in_array(optionCategory($option['Category'])[0], ['dynamic', 'hidden'])) continue;
    $rows[] = simpleOptionRow($option, $values, $files, $canEdit, $posted);
    if ($option['Name'] == 'ZM_OPT_EMAIL') array_push($rows, ...simpleEmailRows($values, $canEdit, $postedRules));
  }
  return $rows;
}

// The rows that match the search. Turning emails on makes a filter from the rows below it, so those come with it.
function searchOptionRows(array $rows, array $options, string $search): array {
  $found = findOptions($options, $search);
  $words = searchWords($search);
  $has = function(string $text) use ($words): bool {
    foreach ($words as $word) {
      if (mb_stripos($text, $word) === false) return false;
    }
    return (bool)$words;
  };
  // What has the words in its name is more likely to be meant, and so is a simple option
  $places = [[], [], []];
  foreach ($rows as $row) {
    $email = ($row['option'] == 'ZM_OPT_EMAIL' or strpos($row['name'], 'rule[email') === 0);
    if (!($row['option'] ? isset($found[$row['option']]) : $has($row['label'].' '.strip_tags($row['help']))) and !($email and isset($found['ZM_OPT_EMAIL']))) continue;
    $named = ($email or $has($row['label'].' '.$row['option']));
    $places[$named ? ($row['page'] ? 0 : 1) : 2][] = $row;
  }
  return array_merge(...$places);
}

// Marks the words in HTML, but not in its tags
function markWords(string $html, array $words): string {
  if (!$words) return $html;
  $words = implode('|', array_map(function($word) { return preg_quote(validHtmlStr($word), '/'); }, $words));
  return preg_replace_callback('/<[^>]*>|('.$words.')|&\w+;/iu', function($match) {
    return isset($match[1]) ? '<mark>'.$match[1].'</mark>' : $match[0];
  }, $html) ?? $html;
}

function simpleControl(array $row, string $id): string {
  if (!$row['kind']) return $row['html'];
  $attributes = ' id="'.$id.'" name="'.$row['name'].'" aria-describedby="'.$id.'_help"'
    .($row['value'] === $row['saved'] ? '' : ' data-saved="'.validHtmlStr($row['saved']).'"').($row['disabled'] ? ' disabled="disabled"' : '');
  $value = ' value="'.validHtmlStr($row['value']).'"';
  switch ($row['kind']) {
  case 'switch':
    // A browser does not send an unticked checkbox. The 0 has to come first: PHP keeps the last value of a name.
    return '<span class="switch"><input type="hidden" name="'.$row['name'].'" value="0"'.($row['disabled'] ? ' disabled="disabled"' : '').'/>'
      .'<input type="checkbox" role="switch" value="1"'.$attributes.($row['value'] ? ' checked="checked"' : '').'/>'
      .'<span class="on" aria-hidden="true">'.translate('On').'</span><span class="off" aria-hidden="true">'.translate('Off').'</span></span>';
  case 'select':
    $html = '<select'.$attributes.'>';
    foreach (configSelectChoices($row['choices'], $row['value']) as $choice => $label) {
      $html .= '<option value="'.validHtmlStr($choice).'"'.((string)$choice === $row['value'] ? ' selected="selected"' : '').'>'.validHtmlStr($label).'</option>';
    }
    return $html.'</select>';
  case 'textarea':
    return '<textarea rows="4"'.$attributes.'>'.validHtmlStr($row['value']).'</textarea>';
  case 'password':
    // new-password stops the browser filling in a saved login
    return '<input type="password" autocomplete="new-password"'.$attributes.$value.'/>'.($row['disabled'] ? ''
      : '<button type="button" class="link" data-show="'.$id.'" data-hide-text="'.translate('OptionsHide').'">'.translate('OptionsShow').'</button>');
  }
  return '<input type="'.($row['kind'] == 'number' ? 'number" step="1' : 'text').'"'.$attributes.$value.'/>';
}

function simpleOptionHTML(array $row, array $words, bool $child, bool $met): string {
  $searching = (bool)$words;
  $id = 'option_'.trim(preg_replace('/\W+/', '_', $row['option'] ?: $row['name'] ?: 'storage'), '_');
  $label = markWords(validHtmlStr($row['label']), $words);
  if ($searching) {
    $label .= ' <a class="tag" href="?view=options&amp;'.($row['page'] ? 'page='.$row['page'].'">'.translate(SIMPLE_OPTION_PAGES[$row['page']])
      : 'tab='.$row['tab'].'">'.translate('OptionsAll')).'</a>';
  }
  $locked = $row['disabled'];
  if ($searching and !$met) $row['disabled'] = true;
  return '<div class="option'.(($child and !$searching) ? ' child' : '').'"'.($locked ? ' data-locked=""' : '').($row['requires'] ? ' data-requires="'.validHtmlStr($row['requires']).'"' : '').((!$searching and !$met) ? ' hidden' : '').'>
  <div>
    '.($row['kind'] ? '<label id="'.$id.'_label" for="'.$id.'">'.$label.'</label>' : '<div class="label">'.$label.'</div>').'
    <div id="'.$id.'_help">'
    .($row['help'] !== '' ? '<p class="help">'.markWords($row['help'], $words)
      .($row['more'] ? ' <button type="button" class="link optionhelp" id="'.$row['more'].'" aria-label="'.validHtmlStr(translate('OptionsMore').': '.$row['label']).'">'.translate('OptionsMore').'</button>' : '').'</p>' : '')
    .(($searching and $row['option']) ? '<p class="name">'.markWords($row['option'], $words).'</p>' : '')
    .($row['note'] ? '<p class="note">'.validHtmlStr($row['note']).'</p>' : '').'</div>
  </div>
  <div class="control">'.simpleControl($row, $id).'</div>
</div>
';
}

// "Watch live, view recordings"
function userCanDo($someone): string {
  if (!$someone->Enabled()) return translate('OptionsUserOff');
  if ($someone->canView('Stream') and $someone->canEdit('Events') and $someone->canCreate('Monitors') and $someone->canEdit('System')) return translate('OptionsUserAll');
  $can = [];
  if ($someone->canView('Stream')) $can[] = translate('OptionsUserWatch');
  if ($someone->canView('Events')) $can[] = translate($someone->canEdit('Events') ? 'OptionsUserEvents' : 'OptionsUserView');
  if ($someone->canEdit('Monitors')) $can[] = translate('OptionsUserMonitors');
  if ($someone->canEdit('System')) $can[] = translate('OptionsUserSystem');
  return $can ? mb_ucfirst(implode(', ', $can)) : translate('OptionsUserNothing');
}

$options = allOptions();
$files = optionFiles();
$values = optionValues($options, $files);
// After an error the form is shown again with what was typed
$again = ($action ?? '') == 'options';
$posted = ($again and is_array($_REQUEST['newConfig'] ?? null)) ? $_REQUEST['newConfig'] : [];
$postedRules = ($again and is_array($_REQUEST['rule'] ?? null)) ? $_REQUEST['rule'] : [];
$rows = simpleOptionRows($options, $values, $files, $canEdit, $posted, $postedRules);
if ($page) $rows = array_values(array_filter($rows, function($row) use ($page): bool { return $row['page'] == $page; }));
else $rows = searchOptionRows($rows, $options, $search);

// For the script: the values that rows here depend on, if they are not here themselves
$now = [];
foreach ($values as $name => $value) $now[$name] = (string)$value;
$here = [];
foreach ($rows as $row) {
  if (!$row['kind']) continue;
  $here[$row['option'] ?: $row['name']] = $row['value'];
}
$now = $here + $now;
$elsewhere = [];
foreach ($rows as $row) {
  foreach (array_filter(explode(';', $row['requires'])) as $condition) {
    $parent = trim(explode('=', $condition)[0]);
    if (!isset($here[$parent]) and isset($now[$parent]) and empty($options[$parent]['Private'])) $elsewhere[$parent] = $now[$parent];
  }
}
$met = function(array $row) use ($now): bool {
  foreach (array_filter(explode(';', $row['requires'])) as $condition) {
    list($parent, $value) = array_map('trim', explode('=', $condition, 2)) + ['', ''];
    if (($now[$parent] ?? '') !== $value) return false;
  }
  return true;
};
$words = $page ? [] : searchWords($search);
$texts = [];
foreach (['Changes', 'Change', 'AskLogin', 'AskDisk', 'AskAge', 'AskAgeUnknown', 'TestSending', 'TestSent', 'TestFailed'] as $key) $texts[$key] = translate('Options'.$key);
?>
        <div class="top">
          <h1><?php echo translate($page ? SIMPLE_OPTION_PAGES[$page] : 'OptionsSearch') ?></h1>
          <form method="get" action="?" role="search">
            <input type="hidden" name="view" value="options"/>
            <input type="text" name="search" value="<?php echo validHtmlStr($search) ?>" placeholder="<?php echo translate('OptionsSearchAll') ?>" aria-label="<?php echo translate('OptionsSearchAll') ?>" autocomplete="off"/>
          </form>
        </div>
<?php
if ($search !== '') {
  echo '<p class="help">'.sprintf(translate($rows ? 'OptionsFound' : 'OptionsNotFound'), validHtmlStr($search), count(array_filter($rows, function($row) { return $row['kind']; })))
    .' <a href="?view=options">'.translate('OptionsSearchClear').'</a></p>'.PHP_EOL;
  $links = [];
  foreach (array_map('translate', SIMPLE_OPTION_PAGES) as $name => $title) $links['page='.$name] = $title;
  foreach ($zmMenu::$submenuOptionsItems as $name => $title) $links['tab='.$name] = $title;
  $links = array_filter($links, function($title) use ($search): bool { return mb_stripos($title, trim($search)) !== false; });
  foreach ($links as $where => $title) $links[$where] = '<a href="?view=options&amp;'.$where.'">'.validHtmlStr($title).'</a>';
  if ($links) echo '<p class="help">'.translate('OptionsFoundPages').' '.implode(', ', $links).'</p>'.PHP_EOL;
}
if ($page == 'alerts') echo '<p class="help">'.translate('OptionsAlertsHelp').'</p>'.PHP_EOL;
// Written as HTML by includes/actions/options.php
if (!empty($error_message)) echo '<div class="error" role="alert">'.$error_message.'</div>'.PHP_EOL;
if (!$canEdit) echo '<p class="note">'.translate('OptionsViewOnly').'</p>'.PHP_EOL;
?>
        <form id="simpleOptions" method="post" action="?" autocomplete="off" novalidate data-texts="<?php echo validHtmlStr(json_encode($texts, JSON_INVALID_UTF8_SUBSTITUTE)) ?>" data-values="<?php echo validHtmlStr(json_encode((object)$elsewhere, JSON_INVALID_UTF8_SUBSTITUTE)) ?>"<?php if ($page) echo ' data-hide="1"' ?>>
          <input type="hidden" name="view" value="options"/>
          <input type="hidden" name="<?php echo $page ? 'page' : 'search' ?>" value="<?php echo validHtmlStr($page ?: $search) ?>"/>
          <input type="hidden" name="action" value="options"/>
<?php
foreach ($rows as $row) {
  $child = false;
  foreach (array_filter(explode(';', $row['requires'])) as $condition) $child = ($child or isset($here[trim(explode('=', $condition)[0])]));
  echo simpleOptionHTML($row, $words, $child, $met($row));
}
if ($page == 'alerts' and $canEdit) {
  $rule = emailRule(!empty($values['ZM_OPT_EMAIL']));
  if (!empty($values['ZM_OPT_EMAIL']) and $rule['to'] and !empty($values['ZM_FROM_EMAIL'])) {
?>
          <div class="testEmail">
            <button type="button" class="button small quiet" id="testEmail"><?php echo sprintf(translate('OptionsTestEmail'), validHtmlStr($rule['to'])) ?></button>
            <span role="status"></span>
          </div>
<?php
  }
}
?>
          <div class="bottomBar" id="optionsSave" hidden>
            <span role="status"></span>
            <div class="row">
              <button type="button" class="link" id="optionsUndo"><?php echo translate('Undo') ?></button>
              <button type="submit" class="button"><?php echo translate('OptionsSave') ?></button>
            </div>
          </div>
        </form>
<?php
if ($page == 'login') {
?>
        <div class="top users">
          <h2><?php echo translate('Users') ?></h2>
<?php if ($canEdit) echo '<a class="button small quiet" href="?view=user&amp;uid=0">'.translate('OptionsUserAdd').'</a>'.PHP_EOL; ?>
        </div>
        <table>
          <thead><tr><th scope="col"><?php echo translate('Name') ?></th><th scope="col"><?php echo translate('OptionsUserCan') ?></th><th></th></tr></thead>
          <tbody>
<?php
  foreach (ZM\User::find([], ['order' => 'Username']) as $someone) {
    $name = validHtmlStr($someone->Username());
    echo '<tr><td><b>'.$name.'</b></td><td>'.validHtmlStr(userCanDo($someone)).'</td><td>'
      .($canEdit ? '<a href="?view=user&amp;uid='.$someone->Id().'" aria-label="'.translate('Edit').' '.$name.'">'.translate('Edit').'</a>' : '').'</td></tr>'.PHP_EOL;
  }
?>
          </tbody>
        </table>
<?php
}
?>
        <script src="<?php echo cache_bust('js/simple-options.js') ?>"></script>
