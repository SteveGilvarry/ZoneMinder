<?php
// The rows of the simple Options pages that are filters: delete when the disk
// fills up, delete by age, and email on motion.
// Run as: php tests/php/test_option_rules.php
namespace ZM {
  class Filter {
    static $all = [];
    static $calls = [];
    static $fail = false;
    public $row;
    function __construct($row=[]) {
      $this->row = $row + ['Id' => null, 'Name' => '', 'UserId' => 0, 'Background' => 0, 'AutoDelete' => 0, 'AutoEmail' => 0,
        'EmailTo' => '', 'EmailSubject' => '', 'EmailBody' => '', 'Query_json' => '{}'];
    }
    static function find_one($where) {
      foreach (self::$all as $filter) if ($filter->row['Name'] === $where['Name']) return $filter;
      return null;
    }
    function __call($name, $args) { return $this->row[$name] ?? 0; }
    function Query() { return json_decode($this->row['Query_json'], true); }
    function save($values) {
      if (self::$fail) return false;
      if (isset($values['Query'])) { $values['Query_json'] = json_encode($values['Query']); unset($values['Query']); }
      $this->row = $values + $this->row;
      if (!$this->row['Id']) { $this->row['Id'] = count(self::$all) + 1; self::$all[] = $this; }
      return true;
    }
    function get_last_error() { return 'no room'; }
    function control($command) { self::$calls[] = $this->row['Name'].' '.$command; }
  }
  class Storage {
    static $all = [];
    public $id;
    public $path;
    function __construct($id, $path) { $this->id = $id; $this->path = $path; }
    function Id() { return $this->id; }
    function Path() { return $this->path; }
    static function find($where=[], $options=[]) { return self::$all; }
  }
  function AuditAction(...$args) {}
}
namespace {
$root = __DIR__.'/../..';
define('ZM_DIR_EVENTS', '/events');
$Servers = [];
$databaseNow = '2026-12-27 21:00:00';
function dbFetchOne($sql, $column=null) { global $databaseNow; return strpos($sql, 'NOW()') ? $databaseNow : null; }
function translate($name) { return $name == 'OptionsEmailBody' ? 'See %EP%' : $name; }
$user = new class { function Id() { return 7; } function Email() { return 'me@example.com'; } };
$stub = sys_get_temp_dir().'/zmoptionrules'.getmypid();
mkdir($stub.'/includes', 0700, true);
touch($stub.'/includes/Filter.php');
touch($stub.'/includes/Storage.php');
set_include_path($stub);
require $root.'/web/includes/option_rules.php';
array_map('unlink', glob($stub.'/includes/*'));
rmdir($stub.'/includes'); rmdir($stub);

use ZM\Filter;
use ZM\Storage;
$failures = $passed = 0;
function check($name, $got, $want) {
  global $failures, $passed;
  if ($got === $want) { $passed++; echo "ok - $name\n"; return; }
  $failures++;
  echo "FAIL - $name (got ".var_export($got, true).', want '.var_export($want, true).")\n";
}
function filters(...$rows) {
  Filter::$all = [];
  Filter::$calls = [];
  foreach ($rows as $i => $row) Filter::$all[] = new Filter($row + ['Id' => $i + 1]);
}
function terms($filter) {
  return implode(' ', array_map(function($term) { return ($term['cnj'] ?? '').' '.$term['attr'].' '.$term['op'].' '.$term['val']; }, $filter->Query()['terms']));
}
// As zm_create.sql.in has it
$shipped = '{"sort_field":"Id","terms":[{"val":0,"attr":"Archived","op":"="},{"cnj":"and","val":95,"attr":"DiskPercent","op":">="},{"cnj":"and","obr":"0","attr":"EndDateTime","op":"IS NOT","val":"NULL","cbr":"0"}],"limit":100,"sort_asc":1}';
$purge = ['Name' => 'PurgeWhenFull', 'AutoDelete' => 1, 'Background' => 1, 'Query_json' => $shipped, 'UserId' => 1];
$one = new Storage(1, '/events/');
$two = new Storage(2, '/big');

// The disk
Storage::$all = [$one];
filters($purge);
$rule = diskRule($one);
check('the filter that ZoneMinder comes with is read', [$rule['value'], $rule['changed']], [95, false]);
filters(['Query_json' => str_replace(',{"cnj":"and","obr":"0","attr":"EndDateTime","op":"IS NOT","val":"NULL","cbr":"0"}', '', $shipped)] + $purge);
check('so is the one from older versions', diskRule($one)['value'], 95);
filters();
check('without a filter nothing is deleted', [diskRule($one)['value'], diskRule($one)['changed']], [0, false]);
filters(['Background' => 0] + $purge);
check('nor by one that does not run', diskRule($one)['value'], 0);
$edits = [
  'with another condition' => ['Query_json' => str_replace('"limit"', '"x":1,"limit"', str_replace('{"val":0,"attr":"Archived","op":"="}', '{"val":0,"attr":"Archived","op":"="},{"cnj":"and","attr":"MonitorId","op":"=","val":"3"}', $shipped))],
  'with archived recordings too' => ['Query_json' => str_replace('{"val":0,"attr":"Archived","op":"="},{"cnj":"and",', '{', $shipped)],
  'with "or"' => ['Query_json' => str_replace('"cnj":"and","val":95', '"cnj":"or","val":95', $shipped)],
  'that also moves recordings' => ['AutoMove' => 1],
  'that runs a command' => ['AutoExecute' => 1],
  'for less than some percent' => ['Query_json' => str_replace('>=', '<=', $shipped)],
  'without conditions' => ['Query_json' => '{}'],
];
foreach ($edits as $name => $edit) {
  filters($edit + $purge);
  $rule = diskRule($one);
  check("a filter $name was changed by hand", [$rule['changed'], $rule['filter']->Id()], [true, 1]);
  check("and stays as it is", [saveDiskRule($one, 80), Filter::$calls], ['OptionsRuleChanged', []]);
}

filters($purge);
check('a new limit is saved', saveDiskRule($one, 85), '');
check('in the same filter', [count(Filter::$all), terms(Filter::$all[0]), Filter::$all[0]->Query()['limit']],
  [1, ' Archived = 0 and DiskPercent >= 85 and EndDateTime IS NOT NULL', 100]);
check('which is started again', Filter::$calls, ['PurgeWhenFull stop', 'PurgeWhenFull start']);
check('and keeps its owner', Filter::$all[0]->UserId(), 1);
Filter::$calls = [];
check('the same limit is no change', [saveDiskRule($one, 85), Filter::$calls], ['', []]);
saveDiskRule($one, 0);
check('never stops the filter but keeps it', [Filter::$all[0]->Background(), diskRule($one)['value'], Filter::$calls], [0, 0, ['PurgeWhenFull stop']]);
foreach ([5, 101, -1] as $wrong) check("$wrong percent is refused", saveDiskRule($one, $wrong), 'OptionsRuleWrong');
filters();
saveDiskRule($one, 90);
check('a missing filter is made', [Filter::$all[0]->Name(), Filter::$all[0]->AutoDelete(), Filter::$all[0]->UserId(), diskRule($one)['value'], Filter::$calls],
  ['PurgeWhenFull', 1, 7, 90, ['PurgeWhenFull start']]);
filters();
saveDiskRule($one, 0);
check('but not to do nothing', Filter::$all, []);

// Several disks. A filter measures one and must delete only from that one.
Storage::$all = [$one, $two];
filters($purge);
check('without a disk the filter measures the first', [diskRule($one)['value'], diskRule($two)['value']], [95, 0]);
check('but deletes from all of them, which the page has to say', [diskRule($one)['all'], diskRule($two)['all']], [true, false]);
saveDiskRule($two, 80);
check('each disk has a filter of its own', [Filter::$all[1]->Name(), terms(Filter::$all[1])],
  ['PurgeWhenFull 2', ' Archived = 0 and DiskPercent >= 80 and StorageId = 2 and EndDateTime IS NOT NULL']);
check('and the first one then deletes only from its own disk', terms(Filter::$all[0]),
  ' Archived = 0 and DiskPercent >= 95 and StorageId =[] 0,1 and EndDateTime IS NOT NULL');
check('which has the recordings that name no disk. zmfilter.pl measures the last one listed', Filter::$all[0]->Query()['terms'][2]['val'], '0,1');
check('each is read', [diskRule($one)['value'], diskRule($two)['value'], diskRule($one)['all']], [95, 80, false]);
filters();
Storage::$all = [new Storage(1, '/old'), new Storage(2, '/events')];
saveDiskRule(Storage::$all[0], 90);
saveDiskRule(Storage::$all[1], 80);
check('those are on the disk of ZM_DIR_EVENTS, also when that is not the first', [Filter::$all[0]->Query()['terms'][2]['val'], Filter::$all[1]->Query()['terms'][2]['val']], [1, '0,2']);
Storage::$all = [new Storage(1, '/a'), new Storage(2, '/b')];
filters();
saveDiskRule(Storage::$all[0], 90);
check('or else on the first', Filter::$all[0]->Query()['terms'][2]['val'], '0,1');
Storage::$all = [$one, $two];
filters($purge);
$Servers = [1, 2];
$before = Filter::$all[0]->row;
check('with several servers each would delete from the disks of the others', [saveDiskRule($two, 80), count(Filter::$all), Filter::$all[0]->row === $before], ['OptionsDiskServers', 1, true]);
$Servers = [];
filters(['Query_json' => str_replace('"or"', '"and"', str_replace('"cnj":"and","val":95', '"cnj":"or","val":95', $shipped)), 'AutoMove' => 1] + $purge);
$before = Filter::$all[0]->row;
saveDiskRule($two, 80);
check('one that was changed by hand is left alone', Filter::$all[0]->row, $before);

// Age
Storage::$all = [$one];
filters();
check('no age limit at first', ageRule()['value'], 0);
check('an age limit is saved', saveAgeRule(30), '');
check('as a filter', [Filter::$all[0]->AutoDelete(), Filter::$all[0]->Background(), terms(Filter::$all[0])],
  [1, 1, ' Archived = 0 and StartDateTime < -30 day and EndDateTime IS NOT NULL']);
check('and read again', ageRule()['value'], 30);
saveAgeRule(7);
check('a shorter one goes in the same filter', [count(Filter::$all), ageRule()['value']], [1, 7]);
foreach ([-5, 5000] as $wrong) check("$wrong days is refused", saveAgeRule($wrong), 'OptionsRuleWrong');
check('and changes nothing', ageRule()['value'], 7);
Filter::$fail = true;
check('a filter that cannot be saved is an error', saveAgeRule(14), 'no room');
Filter::$fail = false;

// Email
filters();
check('email starts with motion when it is off', [emailRule(false)['value'], emailRule(false)['to']], ['motion', 'me@example.com']);
check('and with your own filters when it is on', emailRule(true)['value'], 'own');
$now = strtotime('2026-12-27 10:00:00');
$at = function($seconds) use ($now) { return date('Y-m-d H:i:s', $now + $seconds); };
check('email on motion is saved', saveEmailRule('motion', ' a@example.com,b@example.com ', true, $at(0)), '');
$filter = Filter::$all[0];
check('it is a filter for recordings that have ended', terms($filter), ' AlarmFrames > 0 and EndDateTime IS NOT NULL and StartDateTime > '.date('Y-m-d H:i:s', $now));
check('with everything an email needs', [$filter->AutoEmail(), $filter->AutoDelete(), $filter->EmailTo(), $filter->EmailSubject() != '', strpos($filter->EmailBody(), '%EP%') !== false],
  [1, 0, 'a@example.com, b@example.com', true, true]);
check('and read again', [emailRule(true)['value'], emailRule(true)['to']], ['motion', 'a@example.com, b@example.com']);
$filter->save(['EmailSubject' => 'Mine']);
saveEmailRule('motion', 'c@example.com', false, $at(60));
check('another address keeps the start and the text', [terms($filter), $filter->EmailTo(), $filter->EmailSubject()],
  [' AlarmFrames > 0 and EndDateTime IS NOT NULL and StartDateTime > '.date('Y-m-d H:i:s', $now), 'c@example.com', 'Mine']);
Filter::$calls = [];
check('no change is no change', [saveEmailRule('motion', 'c@example.com', false, $at(60)), Filter::$calls], ['', []]);
saveEmailRule('motion', 'c@example.com', true, $at(90));
check('turning email on again starts from then', strpos(terms($filter), date('Y-m-d H:i:s', $now + 90)) !== false, true);
saveEmailRule('own', '', false, $at(100));
check('your own filters stop this one', [$filter->Background(), emailRule(true)['value'], $filter->EmailTo()], [0, 'own', 'c@example.com']);
saveEmailRule('motion', 'c@example.com', false, $at(120));
check('and motion again starts from then', strpos(terms($filter), date('Y-m-d H:i:s', $now + 120)) !== false, true);
saveEmailRule('own', '', false);
saveEmailRule('motion', 'c@example.com', false);
check('by the clock of the database, as recordings do, and not the one of ZM_TIMEZONE', strpos(terms($filter), 'StartDateTime > 2026-12-27 21:00:00') !== false, true);
check('an address is needed', saveEmailRule('motion', '', false), 'OptionsEmailMissing');
check('a real one', saveEmailRule('motion', 'a@example.com, nobody', false), 'OptionsEmailWrong');
check('without anything else in it', saveEmailRule('motion', "a@example.com\nBcc: b@example.com", false), 'OptionsEmailWrong');
check('another choice is refused', saveEmailRule('all', 'a@example.com', false), 'OptionsRuleWrong');
$filter->save(['AutoExecute' => 1]);
check('a filter changed by hand is left alone', [emailRule(true)['changed'], saveEmailRule('own', '', false)], [true, 'OptionsRuleChanged']);

// A posted form
Storage::$all = [$one, $two];
$off = ['ZM_OPT_EMAIL' => '0', 'ZM_FROM_EMAIL' => ''];
filters();
check('a form without these rows changes nothing', [saveOptionRules([], [], $off), Filter::$all], ['', []]);
check('all of them are saved', saveOptionRules(['disk' => ['2' => '80'], 'age' => '30', 'email' => 'motion', 'email_to' => 'a@example.com'],
  ['ZM_OPT_EMAIL' => '1', 'ZM_FROM_EMAIL' => 'zm@example.com'], $off), '');
check('each as its filter', array_map(function($filter) { return $filter->Name(); }, Filter::$all), ['Email on motion', 'PurgeWhenFull 2', 'Delete old recordings']);
filters();
check('email needs a sender', saveOptionRules(['age' => '30', 'email' => 'motion', 'email_to' => 'a@example.com'], ['ZM_OPT_EMAIL' => '1'], $off), 'OptionsFromMissing<br/>');
check('and what is wrong stops the rest', Filter::$all, []);
check('with emails off the email rows do not matter', [saveOptionRules(['email' => 'motion', 'email_to' => ''], [], $off), Filter::$all], ['', []]);
foreach ([['age' => ['30']], ['age' => 'x'], ['disk' => ['1' => ['80']]], ['disk' => ['1' => 'x']]] as $wrong) {
  check('a value that is not a number is refused', [saveOptionRules($wrong, [], $off), Filter::$all], ['OptionsRuleWrong<br/>', []]);
}
check('a disk that does not exist is left out', [saveOptionRules(['disk' => ['9' => '80']], [], $off), Filter::$all], ['', []]);

echo "$passed passed, $failures failed\n";
exit($failures ? 1 : 0);
}
