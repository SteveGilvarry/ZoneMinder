<?php
//
// ZoneMinder web options pages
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

// What the Options pages know about an option, besides its row in Config.

require_once('includes/config_values.php');

// The simple Options pages and their titles. An option is on one when its
// category in ConfigData.pm.in names it after a slash, as in mail/alerts.
const SIMPLE_OPTION_PAGES = [
  'general'    => 'General',
  'login'      => 'OptionsLogin',
  'recordings' => 'OptionsRecordings',
  'alerts'     => 'OptionsAlerts',
  'system'     => 'System',
];

// ZoneMinder reads the options on these tabs when it starts
const OPTION_RESTART_TABS = ['system', 'config', 'logging', 'network', 'mail', 'upload', 'images', 'MQTT', 'telemetry', 'x10'];
// except these, which only the web pages read
const OPTIONS_WITHOUT_RESTART = ['ZM_OPT_USE_API', 'ZM_TIMEZONE'];

// The tab and the simple page of a category. The page is '' for an advanced option.
function optionCategory($category): array {
  return array_pad(explode('/', (string)$category, 2), 2, '');
}

function optionsOnTab(array $options, string $tab): array {
  return array_filter($options, function($option) use ($tab): bool { return optionCategory($option['Category'])[0] === $tab; });
}

function optionsOnPage(array $options, string $page): array {
  return array_filter($options, function($option) use ($page): bool { return optionCategory($option['Category'])[1] === $page; });
}

function searchWords(string $search): array {
  return preg_split('/\s+/', mb_strtolower(trim($search)), -1, PREG_SPLIT_NO_EMPTY);
}

// The options that have every word of $search in their name or texts. A value
// is not searched, because some are private.
function findOptions(array $options, string $search): array {
  $words = searchWords($search);
  if (!$words) return [];
  return array_filter($options, function($option) use ($words): bool {
    if (in_array(optionCategory($option['Category'])[0], ['dynamic', 'hidden'])) return false;
    $text = mb_strtolower($option['Name'].' '.optionText($option, 'Prompt').' '.optionText($option, 'Help'));
    foreach ($words as $word) {
      if (mb_strpos($text, $word) === false) return false;
    }
    return true;
  });
}

// The Prompt or Help of an option, in the user's language if that has one
function optionText(array $option, string $field): string {
  global $OLANG;
  $name = preg_replace('/^ZM_/', '', $option['Name']);
  return (string)(!empty($OLANG[$name][$field]) ? $OLANG[$name][$field] : ($option[$field] ?? ''));
}

// Help as HTML. It has paragraphs with an empty line or ~~ between them, and
// links as [text](address). The first paragraph makes sense by itself.
function optionHelp(string $help, bool $firstOnly=false): string {
  $paragraphs = array_map('trim', preg_split('/\n\s*\n|~~/', trim($help)));
  if ($firstOnly) $paragraphs = array_slice($paragraphs, 0, 1);
  $html = validHtmlStr(preg_replace('/\s+/', ' ', implode("\0", $paragraphs)));
  $html = preg_replace('/\[([^\]]+)\]\(((?:https?:|\?)(?:[^\s()]|\([^\s()]*\))+)\)/', '<a href="$2" target="_blank">$1</a>', $html);
  return str_replace("\0", '<br/>', $html);
}

// The Config rows by name, in the order of ConfigData.pm.in
function allOptions(): array {
  return array_column(dbFetchAll('SELECT * FROM `Config` ORDER BY `Id` ASC'), null, 'Name');
}

// The options set in zm.conf or conf.d. They win over the database everywhere.
function optionFiles(): array {
  $files = applyForceSkinConfig(loadConfigFiles());
  foreach (['ZM_SKIN_DEFAULT' => 'ZM_FORCE_SKIN_DEFAULT', 'ZM_CSS_DEFAULT' => 'ZM_FORCE_CSS_DEFAULT'] as $name => $force) {
    if (!isset($files[$name]) and (isset($files[$force]) or defined($force))) {
      $files[$name] = $files[$force] ?? ['Value' => constant($force), 'File' => 'PHP define('.$force.')'];
    }
  }
  return $files;
}

// The value of every option, by name
function optionValues(array $options, array $files): array {
  $values = [];
  foreach ($options as $name => $option) {
    $values[$name] = isset($files[$name]) ? configFileValue($files[$name]['Value'], $option['Type']) : $option['Value'];
  }
  return $values;
}

// What to show for an option, and whether it can be changed here
function optionState(array $option, array $values, array $files, bool $canEdit): array {
  $file = $files[$option['Name']] ?? null;
  $secret = (!empty($option['Private']) or $option['Type'] == 'password');
  // A Private value (ZM_AUTH_HASH_SECRET and other credentials) is only for
  // those who may change it: System=View can read this page, and the auth
  // secret alone is enough to sign an admin token. refs GHSA-7g3f-93q8-fhwj
  $hidden = (!empty($option['Private']) and !$canEdit);
  $value = $hidden ? '' : $option['Value'];
  // A secret set in a file never reaches the browser: a placeholder stands in
  // for it, so the masked input still shows as set.
  if ($file) $value = $secret ? '<set in config file>' : configFileValue($file['Value'], $option['Type']);
  // Readonly rows (ZM_DYN_DB_VERSION and the other DYNAMIC/version entries) are
  // written by the daemons; editing them here corrupts version detection.
  $changeable = ($canEdit and !$file and empty($option['System']) and empty($option['Readonly']));
  return [
    'value'      => $value,
    'file'       => $file ? $file['File'] : '',
    'secret'     => $secret,
    'hidden'     => $hidden,
    'changeable' => $changeable, // once its requirements are met
    'editable'   => ($changeable and (empty($option['Requires']) or configRequirementsMet($option['Requires'], $values))),
  ];
}

// The skins, each with its CSS sets
function skinCssMap(): array {
  $map = [];
  foreach (glob('skins/*', GLOB_ONLYDIR) ?: [] as $dir) {
    $map[basename($dir)] = array_map('basename', glob($dir.'/css/*', GLOB_ONLYDIR) ?: []);
  }
  return $map;
}

// The values to choose from, as value => label, or [] if any value can be typed.
// $values has the values of the other options.
function optionChoices(array $option, array $values): array {
  $same = function(array $list): array { return $list ? array_combine($list, $list) : []; };
  switch ($option['Name']) {
  case 'ZM_SKIN_DEFAULT':
    return $same(array_keys(skinCssMap()));
  case 'ZM_CSS_DEFAULT':
    $skins = skinCssMap();
    return $same($skins[$values['ZM_SKIN_DEFAULT'] ?? ''] ?? $skins[ZM_SKIN_DEFAULT] ?? []);
  case 'ZM_BANDWIDTH_DEFAULT':
    global $bandwidth_options;
    return $bandwidth_options;
  case 'ZM_LANG_DEFAULT':
    return getLanguages();
  case 'ZM_LOCALE_DEFAULT':
    return ['' => translate('System Default')] + $same(class_exists('ResourceBundle') ? (ResourceBundle::getLocales('') ?: []) : []);
  case 'ZM_WEB_ALARM_SOUND':
    $files = $same(array_map('basename', array_filter(glob(ZM_DIR_SOUNDS.'/*') ?: [], 'is_file')));
    // Keep a configured file that is no longer in the directory selectable
    if ($files and $option['Value'] != '') $files += [$option['Value'] => $option['Value']];
    return $files;
  case 'ZM_WEB_HOMEVIEW':
    return [
      'console'       => translate('Console'),
      'events'        => translate('Events'),
      'map'           => translate('Map'),
      'montage'       => translate('Montage'),
      'montagereview' => translate('Montage Review'),
      'watch'         => translate('Watch'),
    ];
  case 'ZM_TIMEZONE':
    return ['' => translate('TZUnset')] + timezoneList();
  }
  $choices = [];
  if ($option['Type'] != 'boolean' and strpos((string)$option['Hint'], '|') !== false) {
    foreach (explode('|', $option['Hint']) as $choice) {
      $parts = explode('=', $choice, 2);
      $choices[$parts[1] ?? $choice] = $parts[0];
    }
  }
  return $choices;
}

// The same for a simple page, which has words where a tab has the values
function simpleOptionChoices(array $option, array $values): array {
  $choices = optionChoices($option, $values);
  $words = function(array $keys) use (&$choices): array {
    foreach ($keys as $value => $key) {
      if (isset($choices[$value])) $choices[$value] = translate($key);
    }
    return $choices;
  };
  switch ($option['Name']) {
  case 'ZM_CSS_DEFAULT':
    return $words(['base' => 'OptionsThemeBase', 'classic' => 'OptionsThemeClassic', 'dark' => 'OptionsThemeDark']);
  case 'ZM_WEB_EVENT_SORT_ORDER':
    return $words(['asc' => 'OptionsOldestFirst', 'desc' => 'OptionsNewestFirst']);
  case 'ZM_OPT_USE_REMEMBER_ME':
    $words(['Yes' => 'OptionsStayTicked', 'No' => 'OptionsStayNotTicked']);
    $choices['None'] = sprintf(translate('OptionsStayFor'), optionDuration((int)ZM_COOKIE_LIFETIME));
    return $choices;
  case 'ZM_WEB_EVENTS_PER_PAGE':
    $choices = [10 => 10, 25 => 25, 50 => 50, 100 => 100, 200 => 200];
    break;
  case 'ZM_LOG_DATABASE_LIMIT':
    foreach ([1, 7, 14, 30, 90] as $days) $choices[$days.' day'] = optionDuration($days * 86400);
    break;
  default:
    return $choices;
  }
  if ($option['Value'] != '') $choices += [$option['Value'] => $option['Value']];
  return $choices;
}

// "7 days", "1 hour" or "90 minutes"
function optionDuration(int $seconds): string {
  foreach (['Day' => 86400, 'Hour' => 3600] as $unit => $size) {
    if ($seconds < $size or $seconds % $size) continue;
    $count = intdiv($seconds, $size);
    return $count == 1 ? translate('Options'.$unit) : sprintf(translate('Options'.$unit.'s'), $count);
  }
  return sprintf(translate('OptionsMinutes'), intdiv($seconds, 60));
}

function timezoneList(): array {
  $timezones = $offsets = [];
  $now = new DateTime('now', new DateTimeZone('UTC'));
  foreach (DateTimeZone::listIdentifiers() as $timezone) {
    $offsets[] = $offset = $now->setTimezone(new DateTimeZone($timezone))->getOffset();
    $hours = 'GMT'.($offset ? sprintf('%+03d:%02d', intval($offset / 3600), abs(intval($offset % 3600 / 60))) : '');
    $timezones[$timezone] = "($hours) ".str_replace(['/', '_', 'St '], [', ', ' ', 'St. '], $timezone);
  }
  array_multisort($offsets, $timezones);
  return $timezones;
}

// The time zone that the computer itself is set to, or '' if that is not clear
function computerTimezone(): string {
  $link = @readlink('/etc/localtime');
  if ($link and preg_match('~zoneinfo(?:\.default)?/(?:posix/|right/)?(.+)$~', $link, $found)) $name = $found[1];
  else $name = trim((string)@file_get_contents('/etc/timezone'));
  return in_array($name, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true) ? $name : '';
}

// Whether a change of these options only takes effect after a restart
function optionsNeedRestart(array $changed): bool {
  foreach ($changed as $option) {
    if (in_array($option['Name'], OPTIONS_WITHOUT_RESTART)) continue;
    if (in_array(optionCategory($option['Category'])[0], OPTION_RESTART_TABS)) return true;
  }
  return false;
}

// Whether ZoneMinder is still running with the options from before $changed, a
// time or null. zmdc.pl makes its socket when it starts and removes it when it stops.
function optionsRestartWaits($changed): bool {
  if (!$changed) return false;
  $started = @filemtime(ZM_PATH_SOCKS.'/zmdc'.(defined('ZM_SERVER_ID') ? ZM_SERVER_ID : '').'.sock');
  return $started and $started <= $changed;
}
