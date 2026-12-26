<?php
//
// ZoneMinder web option rules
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


// The rows of the simple Options pages that are not options but filters: when
// to delete recordings, and when to send an email. Each is a filter with a
// fixed name. One that someone has edited so that the page can no longer show
// what it does is "changed": the page links to it and leaves it alone.

require_once('includes/Filter.php');
require_once('includes/Storage.php');

const OPTION_AGE_FILTER = 'Delete old recordings';
const OPTION_EMAIL_FILTER = 'Email on motion';

// The conditions of a filter as attribute => [operator, value], or null if they
// are more than a list of conditions that all have to be met
function ruleTerms($filter) {
  $terms = [];
  foreach (array_values($filter->Query()['terms'] ?? []) as $i => $term) {
    $attr = $term['attr'] ?? '';
    if (isset($terms[$attr]) or !empty($term['obr']) or !empty($term['cbr'])) return null;
    if ($i and strtolower($term['cnj'] ?? 'and') != 'and') return null;
    $terms[$attr] = [$term['op'] ?? '=', (string)($term['val'] ?? '')];
  }
  return $terms;
}

// Whether the filter does $action and nothing else
function ruleDoesOnly($filter, string $action): bool {
  foreach (['AutoDelete', 'AutoEmail', 'AutoArchive', 'AutoUnarchive', 'AutoVideo', 'AutoUpload', 'AutoMessage',
    'AutoExecute', 'AutoMove', 'AutoCopy', 'AutoTag'] as $auto) {
    if ((bool)$filter->$auto() != ($auto == $action)) return false;
  }
  return true;
}

// [attribute, operator, value] of each condition as the terms of a filter
function ruleQuery(array $conditions, array $query=[]): array {
  $terms = [];
  foreach ($conditions as list($attr, $op, $value)) {
    $terms[] = ($terms ? ['cnj' => 'and'] : []) + ['attr' => $attr, 'op' => $op, 'val' => $value];
  }
  return ['terms' => $terms] + $query + ['sort_field' => 'Id', 'sort_asc' => 1, 'limit' => 100];
}

// Saves the filter and restarts it. Returns '' or what went wrong.
function saveRule($filter, array $values): string {
  global $user;
  if (!$filter->Id()) $values['UserId'] = $user->Id();
  $ran = ($filter->Id() and $filter->Background());
  if (!$filter->save($values)) return $filter->get_last_error() ?: translate('OptionsRuleFailed');
  if ($ran) $filter->control('stop');
  if ($filter->Background()) $filter->control('start');
  ZM\AuditAction('save', 'filter', $filter->Id(), 'Name: '.$filter->Name().' From: options');
  return '';
}

// Delete when the disk is nearly full

function ruleDisks(): array {
  return ZM\Storage::find([], ['order' => 'Id']);
}

function diskFilterName($storage): string {
  $disks = ruleDisks();
  return 'PurgeWhenFull'.((!$disks or $disks[0]->Id() == $storage->Id()) ? '' : ' '.$storage->Id());
}

// Every server runs every filter and measures its own disk, so with several
// servers a full disk on one deletes the recordings of another.
function severalServers(): bool {
  global $Servers;
  return count($Servers ?? []) > 1;
}

// The recordings of a disk. Those of a camera without a storage area name disk
// 0, and are in ZM_DIR_EVENTS. zmfilter.pl measures the last disk of a list.
function diskCondition($storage): array {
  $disks = ruleDisks();
  $home = $disks ? $disks[0] : $storage;
  foreach ($disks as $disk) {
    if (rtrim($disk->Path(), '/') == rtrim(ZM_DIR_EVENTS, '/')) { $home = $disk; break; }
  }
  return $home->Id() == $storage->Id() ? ['StorageId', '=[]', '0,'.$storage->Id()] : ['StorageId', '=', $storage->Id()];
}

// value is the percentage at which it starts to delete, or 0 for never. all is
// whether it then deletes from the other disks too.
function diskRule($storage): array {
  $filter = ZM\Filter::find_one(['Name' => diskFilterName($storage)]);
  if (!$filter) return ['filter' => null, 'value' => 0, 'changed' => false, 'all' => false];
  $terms = ruleTerms($filter) ?? [];
  $value = (int)($terms['DiskPercent'][1] ?? 0);
  $known = (ruleDoesOnly($filter, 'AutoDelete')
    and in_array($terms['Archived'] ?? null, [['=', '0'], ['IS', '0']])
    and ($terms['DiskPercent'][0] ?? '') == '>=' and $value > 0
    and ($terms['EndDateTime'] ?? ['IS NOT', 'NULL']) == ['IS NOT', 'NULL']
    and in_array($terms['StorageId'] ?? null, [null, ['=', (string)$storage->Id()], ['=[]', '0,'.$storage->Id()]], true)
    and !array_diff_key($terms, ['Archived' => 1, 'DiskPercent' => 1, 'EndDateTime' => 1, 'StorageId' => 1]));
  if (!$known or !$filter->Background()) $value = 0;
  return ['filter' => $filter, 'value' => $value, 'changed' => !$known,
    'all' => ($value and !isset($terms['StorageId']) and count(ruleDisks()) > 1)];
}

// A filter that measures one disk has to name it when there are others, or it
// deletes from all of them.
function diskQuery($storage, int $percent, array $query=[]): array {
  $conditions = [['Archived', '=', 0], ['DiskPercent', '>=', $percent]];
  if (count(ruleDisks()) > 1) $conditions[] = diskCondition($storage);
  $conditions[] = ['EndDateTime', 'IS NOT', 'NULL'];
  return ruleQuery($conditions, $query);
}

function saveDiskRule($storage, int $percent): string {
  if ($percent != 0 and ($percent < 10 or $percent > 99)) return translate('OptionsRuleWrong');
  if (severalServers()) return translate('OptionsDiskServers');
  $rule = diskRule($storage);
  if ($rule['changed']) return translate('OptionsRuleChanged');
  if ($rule['value'] == $percent) return '';
  $filter = $rule['filter'] ?: new ZM\Filter();
  $error = saveRule($filter, $percent
    ? ['Name' => diskFilterName($storage), 'AutoDelete' => 1, 'Background' => 1, 'Query' => diskQuery($storage, $percent, $rule['filter'] ? $filter->Query() : [])]
    : ['Background' => 0]);
  if ($error) return $error;

  foreach (ruleDisks() as $disk) {
    $other = diskRule($disk);
    if (!$other['value'] or count(ruleDisks()) < 2 or isset(ruleTerms($other['filter'])['StorageId'])) continue;
    $error = saveRule($other['filter'], ['Query' => diskQuery($disk, $other['value'], $other['filter']->Query())]);
    if ($error) return $error;
  }
  return '';
}

// Delete by age

// value is in days, or 0 for never
function ageRule(): array {
  $filter = ZM\Filter::find_one(['Name' => OPTION_AGE_FILTER]);
  if (!$filter) return ['filter' => null, 'value' => 0, 'changed' => false];
  $terms = ruleTerms($filter) ?? [];
  $value = preg_match('/^-(\d+) days?$/', $terms['StartDateTime'][1] ?? '', $match) ? (int)$match[1] : 0;
  $known = (ruleDoesOnly($filter, 'AutoDelete') and count($terms) == 3
    and ($terms['Archived'] ?? null) == ['=', '0']
    and $terms['StartDateTime'][0] == '<' and $value > 0
    and ($terms['EndDateTime'] ?? null) == ['IS NOT', 'NULL']);
  return ['filter' => $filter, 'value' => ($known and $filter->Background()) ? $value : 0, 'changed' => !$known];
}

function saveAgeRule(int $days): string {
  if ($days < 0 or $days > 3650) return translate('OptionsRuleWrong');
  $rule = ageRule();
  if ($rule['changed']) return translate('OptionsRuleChanged');
  if ($rule['value'] == $days) return '';
  $filter = $rule['filter'] ?: new ZM\Filter();
  return saveRule($filter, $days
    ? ['Name' => OPTION_AGE_FILTER, 'AutoDelete' => 1, 'Background' => 1, 'Query' =>
      ruleQuery([['Archived', '=', 0], ['StartDateTime', '<', "-$days day"], ['EndDateTime', 'IS NOT', 'NULL']], $rule['filter'] ? $filter->Query() : [])]
    : ['Background' => 0]);
}

// The recordings that this limit deletes, by the conditions of its filter
function ageRuleCount(int $days): int {
  return (int)dbFetchOne('SELECT COUNT(*) AS `Count` FROM `Events` WHERE `Archived`=0 AND `EndDateTime` IS NOT NULL AND `StartDateTime` < NOW() - INTERVAL ? DAY',
    'Count', [$days]);
}

// Email on motion

// value is motion, or own if only the person's own filters send email. $on is
// whether emails are on: until then motion is the choice to start with.
function emailRule(bool $on): array {
  global $user;
  $filter = ZM\Filter::find_one(['Name' => OPTION_EMAIL_FILTER]);
  if (!$filter) return ['filter' => null, 'value' => $on ? 'own' : 'motion', 'to' => (string)$user->Email(), 'changed' => false];
  $terms = ruleTerms($filter) ?? [];
  $known = (ruleDoesOnly($filter, 'AutoEmail') and count($terms) == 3
    and ($terms['AlarmFrames'] ?? null) == ['>', '0']
    and ($terms['EndDateTime'] ?? null) == ['IS NOT', 'NULL']
    and ($terms['StartDateTime'][0] ?? '') == '>');
  return ['filter' => $filter, 'value' => ($known and $filter->Background()) ? 'motion' : 'own', 'to' => $filter->EmailTo(), 'changed' => !$known];
}

// $turnedOn is whether emails were off until now. The filter skips recordings
// from before it was turned on, or it would email every old one. The database
// says when that is, because PHP may be set to another time zone than the one
// recordings are saved in.
function saveEmailRule(string $when, string $to, bool $turnedOn, $now=null): string {
  if (!in_array($when, ['motion', 'own'])) return translate('OptionsRuleWrong');
  $rule = emailRule(true);
  if ($rule['changed']) return translate('OptionsRuleChanged');
  if ($when == 'own') return $rule['value'] == 'own' ? '' : saveRule($rule['filter'], ['Background' => 0]);

  $addresses = array_map('trim', explode(',', trim($to)));
  if ($addresses == ['']) return translate('OptionsEmailMissing');
  foreach ($addresses as $address) {
    if (!filter_var($address, FILTER_VALIDATE_EMAIL)) return translate('OptionsEmailWrong');
  }
  $to = implode(', ', $addresses);
  $starts = ($turnedOn or $rule['value'] != 'motion');
  if (!$starts and $rule['to'] == $to) return '';

  $values = ['EmailTo' => $to];
  $filter = $rule['filter'];
  if (!$filter) {
    $filter = new ZM\Filter();
    $values += ['Name' => OPTION_EMAIL_FILTER, 'AutoEmail' => 1,
      'EmailSubject' => translate('OptionsEmailSubject'), 'EmailBody' => translate('OptionsEmailBody')];
  }
  if ($starts) {
    $values += ['Background' => 1, 'Query' => ruleQuery([['AlarmFrames', '>', 0], ['EndDateTime', 'IS NOT', 'NULL'],
      ['StartDateTime', '>', $now ?? dbFetchOne('SELECT NOW() AS `Now`', 'Now')]])];
  }
  return saveRule($filter, $values);
}

// Saves the rows of a posted form. $rules has disk (by storage id), age, email
// and email_to, each only if it was on the form. $options are the options
// posted with them and $values those in effect. Returns '' or what is wrong,
// as HTML, and then saves nothing after that row.
function saveOptionRules(array $rules, array $options, array $values): string {
  $error = '';
  if (isset($rules['email']) and is_string($rules['email'])) {
    $on = !empty($options['ZM_OPT_EMAIL'] ?? $values['ZM_OPT_EMAIL'] ?? 0);
    if ($on and $rules['email'] == 'motion' and ($options['ZM_FROM_EMAIL'] ?? $values['ZM_FROM_EMAIL'] ?? '') === '') {
      $error = translate('OptionsFromMissing');
    } else if ($on) {
      $error = saveEmailRule($rules['email'], is_string($rules['email_to'] ?? null) ? $rules['email_to'] : '', empty($values['ZM_OPT_EMAIL']));
    }
  }
  if (!$error and is_array($rules['disk'] ?? null)) {
    foreach (ruleDisks() as $disk) {
      if ($error or !isset($rules['disk'][$disk->Id()])) continue;
      $error = is_numeric($rules['disk'][$disk->Id()]) ? saveDiskRule($disk, (int)$rules['disk'][$disk->Id()]) : translate('OptionsRuleWrong');
    }
  }
  if (!$error and isset($rules['age'])) {
    $error = is_numeric($rules['age']) ? saveAgeRule((int)$rules['age']) : translate('OptionsRuleWrong');
  }
  return $error ? htmlspecialchars($error).'<br/>' : '';
}
