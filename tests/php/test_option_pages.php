<?php
// The functions behind the Options pages: which tab and simple page an option
// is on, its value in effect, its text and its choices.
// Run as: php tests/php/test_option_pages.php

$root = __DIR__.'/../..';
$dir = sys_get_temp_dir().'/zmoptionpages'.getmypid();
mkdir($dir.'/sounds/sub', 0700, true);
touch($dir.'/sounds/snap.ogg');
touch($dir.'/sounds/bell.mp3');
define('ZM_DIR_SOUNDS', $dir.'/sounds');
define('ZM_PATH_SOCKS', $dir);
define('ZM_COOKIE_LIFETIME', 3600);
define('ZM_SKIN_DEFAULT', 'classic');
$OLANG = ['URL' => ['Prompt' => 'Adresse', 'Help' => "Erster Teil.\n\nZweiter Teil."]];
$SLANG = [];
$bandwidth_options = ['high' => 'High'];
function translate($name) { global $SLANG; return $SLANG[$name] ?? $name; }
function validHtmlStr($text) { return htmlspecialchars((string)$text, ENT_QUOTES); }
function getLanguages() { return ['en_gb' => 'English']; }
function configFileValue($value, $type) { return $type == 'boolean' ? (in_array(strtolower($value), ['yes', '1']) ? '1' : '0') : $value; }
chdir($root.'/web');
require $root.'/web/includes/config_values.php';
require $root.'/web/includes/option_pages.php';

$failures = $passed = 0;
function check($name, $got, $want) {
  global $failures, $passed;
  if ($got === $want) { $passed++; echo "ok - $name\n"; return; }
  $failures++;
  echo "FAIL - $name (got ".var_export($got, true).', want '.var_export($want, true).")\n";
}
function row($name, $category, $value='', $more=[]) {
  return $more + ['Name' => $name, 'Category' => $category, 'Value' => $value, 'Type' => 'string', 'Hint' => 'string',
    'DefaultValue' => '', 'Prompt' => $name, 'Help' => '', 'Requires' => '', 'Readonly' => 0, 'Private' => 0, 'System' => 0];
}

check('a category is a tab', optionCategory('mail'), ['mail', '']);
check('or a tab and a simple page', optionCategory('mail/alerts'), ['mail', 'alerts']);
check('there are five simple pages', array_keys(SIMPLE_OPTION_PAGES), ['general', 'login', 'recordings', 'alerts', 'system']);

$rows = [];
foreach ([
  row('ZM_OPT_EMAIL', 'mail/alerts', '1', ['Type' => 'boolean']),
  row('ZM_NEW_MAIL_MODULES', 'mail', '0', ['Type' => 'boolean']),
  row('ZM_SECRET', 'auth', 'hidden words', ['Private' => 1]),
  row('ZM_DYN', 'dynamic', '1'),
  row('ZM_OLD', 'hidden', '1'),
  row('ZM_LOST', 'web/nowhere', '1'),
] as $row) $rows[$row['Name']] = $row;
$names = function($options) { return array_keys($options); };
check('a tab has its options, simple or not', $names(optionsOnTab($rows, 'mail')), ['ZM_OPT_EMAIL', 'ZM_NEW_MAIL_MODULES']);
check('a simple page has the options that name it', $names(optionsOnPage($rows, 'alerts')), ['ZM_OPT_EMAIL']);

// Search
check('a search reads names', $names(findOptions($rows, 'new_mail')), ['ZM_NEW_MAIL_MODULES']);
check('in any case', $names(findOptions($rows, 'zm_opt')), ['ZM_OPT_EMAIL']);
$rows['ZM_OPT_EMAIL']['Prompt'] = 'Send emails';
$rows['ZM_NEW_MAIL_MODULES']['Help'] = 'Another way to send emails';
check('and texts', $names(findOptions($rows, 'send email')), ['ZM_OPT_EMAIL', 'ZM_NEW_MAIL_MODULES']);
check('every word has to be there', $names(findOptions($rows, 'send way')), ['ZM_NEW_MAIL_MODULES']);
check('it leaves out what no page shows', $names(findOptions($rows, 'ZM_')), ['ZM_OPT_EMAIL', 'ZM_NEW_MAIL_MODULES', 'ZM_SECRET', 'ZM_LOST']);
check('it does not say what a private value has in it', findOptions($rows, 'hidden words'), []);
check('an empty search finds nothing', findOptions($rows, '  '), []);

// Texts
check('the label is the prompt', optionText($rows['ZM_OPT_EMAIL'], 'Prompt'), 'Send emails');
check('or its translation', optionText(row('ZM_URL', 'mail/alerts'), 'Prompt'), 'Adresse');
$help = "\n      First line\n      goes on.\n\n      More <b>text</b> about [privacy](?view=privacy) and [a site](https://example.com/x_(y)).\n      ";
check('a simple page shows the first paragraph of the help', optionHelp($help, true), 'First line goes on.');
check('the rest follows on a new line, without markup but with its links', optionHelp($help),
  'First line goes on.<br/>More &lt;b&gt;text&lt;/b&gt; about <a href="?view=privacy" target="_blank">privacy</a> and <a href="https://example.com/x_(y)" target="_blank">a site</a>.');
check('only web links become links', optionHelp('[x](javascript:alert(1))'), '[x](javascript:alert(1))');
check('no help is no text', optionHelp(''), '');

// The value in effect
$state = optionState($rows['ZM_OPT_EMAIL'], ['ZM_OPT_EMAIL' => '1'], [], true);
check('an option can be changed', [$state['editable'], $state['value'], $state['file'], $state['hidden']], [true, '1', '', false]);
check('not without permission', optionState($rows['ZM_OPT_EMAIL'], [], [], false)['editable'], false);
$file = ['ZM_OPT_EMAIL' => ['Value' => 'no', 'File' => '/etc/zm/conf.d/x.conf']];
$state = optionState($rows['ZM_OPT_EMAIL'], [], $file, true);
check('a config file wins and cannot be changed here', [$state['editable'], $state['value'], $state['file']], [false, '0', '/etc/zm/conf.d/x.conf']);
$state = optionState($rows['ZM_SECRET'], [], [], false);
check('a private value is only for those who may change it', [$state['value'], $state['hidden'], $state['secret']], ['', true, true]);
$state = optionState($rows['ZM_SECRET'], [], ['ZM_SECRET' => ['Value' => 's3', 'File' => 'f']], true);
check('a private value in a file never reaches the page', $state['value'], '<set in config file>');
$needs = row('ZM_EMAIL_HOST', 'mail/alerts', 'x', ['Requires' => 'ZM_OPT_EMAIL=1']);
check('an option whose requirement is met', optionState($needs, ['ZM_OPT_EMAIL' => '1'], [], true)['editable'], true);
check('or not', optionState($needs, ['ZM_OPT_EMAIL' => '0'], [], true)['editable'], false);
foreach (['Readonly', 'System'] as $flag) {
  check("a $flag option cannot be changed", optionState(row('ZM_X', 'system', '1', [$flag => 1]), [], [], true)['editable'], false);
}

// Choices
$choices = function($name, $value='', $hint='string') { return optionChoices(row($name, 'web', $value, ['Hint' => $hint]), []); };
check('a hint with bars is a list of choices', $choices('ZM_X', '', 'low|high'), ['low' => 'low', 'high' => 'high']);
check('which can have labels', $choices('ZM_X', '', 'Hashed=hashed|None=none'), ['hashed' => 'Hashed', 'none' => 'None']);
check('other hints are not', $choices('ZM_X'), []);
check('alarm sounds are the files there are', $choices('ZM_WEB_ALARM_SOUND', 'snap.ogg'), ['bell.mp3' => 'bell.mp3', 'snap.ogg' => 'snap.ogg']);
check('with one that has gone, if it was chosen', array_keys($choices('ZM_WEB_ALARM_SOUND', 'gone.ogg')), ['bell.mp3', 'snap.ogg', 'gone.ogg']);
check('the themes are those of the skin', array_keys($choices('ZM_CSS_DEFAULT', 'base')), ['base', 'classic', 'dark']);
check('a time zone can be left to the computer', array_key_first($choices('ZM_TIMEZONE')), '');
check('and shows its offset', $choices('ZM_TIMEZONE')['Australia/Brisbane'], '(GMT+10:00) Australia, Brisbane');

$simple = function($name, $value='', $hint='string') { return simpleOptionChoices(row($name, 'web', $value, ['Hint' => $hint]), []); };
check('the order of a list has words', $simple('ZM_WEB_EVENT_SORT_ORDER', 'asc', 'asc|desc'), ['asc' => 'OptionsOldestFirst', 'desc' => 'OptionsNewestFirst']);
check('a number of recordings is picked', array_keys($simple('ZM_WEB_EVENTS_PER_PAGE', '25')), [10, 25, 50, 100, 200]);
check('a number of your own stays', array_keys($simple('ZM_WEB_EVENTS_PER_PAGE', '33')), [10, 25, 50, 100, 200, 33]);
check('so does a log limit', array_key_last($simple('ZM_LOG_DATABASE_LIMIT', '5000')), 5000);
check('staying logged in names the time', $simple('ZM_OPT_USE_REMEMBER_ME', 'None', 'None|Yes|No')['None'], 'OptionsStayFor');
check('themes have names', $simple('ZM_CSS_DEFAULT', 'base')['dark'], 'OptionsThemeDark');
check('other options keep their choices', $simple('ZM_X', '', 'low|high'), ['low' => 'low', 'high' => 'high']);

$SLANG = ['OptionsHours' => '%d hours', 'OptionsHour' => '1 hour', 'OptionsDays' => '%d days', 'OptionsDay' => '1 day', 'OptionsMinutes' => '%d minutes'];
check('one hour', optionDuration(3600), '1 hour');
check('several hours', optionDuration(7200), '2 hours');
check('a day', optionDuration(86400), '1 day');
check('days', optionDuration(604800), '7 days');
check('minutes', optionDuration(5400), '90 minutes');

// Restart
$changed = function(...$names) use ($rows) { return array_map(function($name) use ($rows) { return $rows[$name] ?? row($name, 'system/login'); }, $names); };
check('mail options are read when ZoneMinder starts', optionsNeedRestart($changed('ZM_OPT_EMAIL')), true);
check('the time zone is not', optionsNeedRestart([row('ZM_TIMEZONE', 'system/general')]), false);
check('nor is the API', optionsNeedRestart([row('ZM_OPT_USE_API', 'system/login')]), false);
check('web options never need it', optionsNeedRestart([row('ZM_WEB_TITLE', 'web/general')]), false);
check('one that does is enough', optionsNeedRestart([row('ZM_WEB_TITLE', 'web/general'), row('ZM_OPT_CONTROL', 'system/system')]), true);

touch($dir.'/zmdc.sock', 1000);
check('a change after the start waits for a restart', optionsRestartWaits(2000), true);
check('a change before it does not', optionsRestartWaits(500), false);
check('nor when nothing was changed', optionsRestartWaits(null), false);
unlink($dir.'/zmdc.sock');
clearstatcache();
check('nor when ZoneMinder is stopped', optionsRestartWaits(2000), false);

array_map('unlink', glob($dir.'/sounds/*.*'));
rmdir($dir.'/sounds/sub'); rmdir($dir.'/sounds'); rmdir($dir);
echo "$passed passed, $failures failed\n";
exit($failures ? 1 : 0);
