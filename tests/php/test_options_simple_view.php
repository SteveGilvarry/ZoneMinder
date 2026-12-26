<?php
// The simple Options pages and the search, drawn by the real view from rows as
// the database has them.
// Run as: php tests/php/test_options_simple_view.php

namespace ZM {
  class Storage {
    static $all = [];
    private $row;
    function __construct($row=[]) { $this->row = $row; }
    static function find($where=[], $options=[]) { return self::$all; }
    function Id() { return $this->row['Id']; }
    function Name() { return $this->row['Name']; }
    function Path() { return $this->row['Path']; }
    function disk_total_space() { return 2048; }
    function disk_used_space() { return 1024; }
  }
  class Filter {
    static $all = [];
    private $row;
    function __construct($row=[]) { $this->row = $row; }
    static function find_one($where) { return self::$all[$where['Name']] ?? null; }
    function __call($name, $values) { return $this->row[$name] ?? 0; }
    function Query() { return $this->row['Query']; }
  }
  class User {
    static $all = [];
    public $can;
    function __construct($can) { $this->can = $can; }
    static function find($where=[], $options=[]) { return self::$all; }
    function Id() { return 7; }
    function Username() { return $this->can['name']; }
    function Email() { return 'me@example.com'; }
    function Enabled() { return $this->can['enabled'] ?? 1; }
    function canView($area) { return isset($this->can[$area]); }
    function canEdit($area) { return in_array($this->can[$area] ?? '', ['Edit', 'Create']); }
    function canCreate($area) { return ($this->can[$area] ?? '') == 'Create'; }
  }
}

namespace {
  $root = dirname(__DIR__, 2);
  $dir = sys_get_temp_dir().'/zmoptview'.getmypid();
  mkdir($dir.'/includes', 0700, true);
  mkdir($dir.'/sounds');
  touch($dir.'/sounds/snap.ogg');
  touch($dir.'/includes/Filter.php');
  touch($dir.'/includes/Storage.php');
  define('ZM_DIR_EVENTS', $dir);
  define('ZM_DIR_SOUNDS', $dir.'/sounds');
  define('ZM_COOKIE_LIFETIME', 3600);
  define('ZM_SKIN_DEFAULT', 'classic');
  define('ZM_VERSION', '1.2.3');
  $SLANG = ['OptionsDiskAt' => 'Start deleting at %d%% full', 'OptionsStayFor' => 'Yes, for %s', 'OptionsFound' => '"%s" matches %d.', 'OptionsNotFound' => 'No "%s".',
    'OptionsDiskUse' => '%s of %s', 'OptionsDiskNamed' => 'Disk %s', 'OptionsAgeAfter' => 'After %s', 'OptionsTestEmail' => 'Test %s', 'OptionsDays' => '%d days',
    'OptionsEmailWhenHelp' => 'Or use %s', 'OptionsVersion' => 'You have %s'];
  function translate($name) { global $SLANG; return $SLANG[$name] ?? $name; }
  function validHtmlStr($text) { return htmlspecialchars((string)$text, ENT_QUOTES); }
  function getLanguages() { return ['en_gb' => 'English']; }
  function loadConfigFiles() { global $fileRows; return $fileRows; }
  function configFileValue($value, $type) { return $value; }
  function applyForceSkinConfig($files) { return $files; }
  function dbFetchAll($sql) { global $table; return $table; }
  function dbFetchOne($sql, $column=null, $params=[]) { return null; }
  function human_filesize($size, $precision=2) { return $size.'B'; }
  function cache_bust($file) { return $file; }
  if (!function_exists('mb_ucfirst')) { function mb_ucfirst($text) { return ucfirst($text); } }

  chdir($root.'/web');
  set_include_path($dir.PATH_SEPARATOR.$root.'/web');
  require 'includes/option_pages.php';

  $failures = $passed = 0;
  function check($name, $ok) {
    global $failures, $passed;
    if ($ok) { $passed++; echo "ok - $name\n"; } else { $failures++; echo "FAIL - $name\n"; }
  }
  function row($name, $category, $value='', $more=[]) {
    return $more + ['Name' => $name, 'Category' => $category, 'Value' => $value, 'Type' => 'string', 'Hint' => 'string',
      'DefaultValue' => '', 'Prompt' => "Prompt of $name", 'Help' => "First.\n\nSecond.", 'Requires' => '', 'Readonly' => 0, 'Private' => 0, 'System' => 0];
  }
  $user = new ZM\User(['name' => 'admin']);
  $dateFormatter = new class { function format($time) { return date('Y-m-d', $time); } };
  $zmMenu = new class { static $submenuOptionsItems = ['mail' => 'Email', 'users' => 'Users']; };
  ZM\Storage::$all = [new ZM\Storage(['Id' => 1, 'Name' => 'Default', 'Path' => $dir])];
  $purge = ['Id' => 3, 'AutoDelete' => 1, 'Background' => 1, 'Query' => ['terms' => [['attr' => 'Archived', 'op' => '=', 'val' => 0],
    ['cnj' => 'and', 'attr' => 'DiskPercent', 'op' => '>=', 'val' => 95]]]];
  ZM\Filter::$all = ['PurgeWhenFull' => new ZM\Filter($purge)];
  $rowsNow = [
    row('ZM_WEB_TITLE', 'web/general', 'A "b" <c>'),
    row('ZM_OPT_USE_AUTH', 'auth/login', '1', ['Type' => 'boolean']),
    row('ZM_OPT_USE_REMEMBER_ME', 'auth/login', 'None', ['Hint' => 'None|Yes|No', 'Requires' => 'ZM_OPT_USE_AUTH=1']),
    row('ZM_AUTH_HASH_SECRET', 'auth', 'topsecret', ['Private' => 1]),
    row('ZM_OPT_EMAIL', 'mail/alerts', '0', ['Type' => 'boolean', 'Prompt' => 'Send emails']),
    row('ZM_FROM_EMAIL', 'mail/alerts', '', ['Requires' => 'ZM_OPT_EMAIL=1', 'Prompt' => 'Send from']),
    row('ZM_SSMTP_MAIL', 'mail', '0', ['Type' => 'boolean', 'Requires' => 'ZM_OPT_EMAIL=1', 'Help' => 'For email.']),
    row('ZM_DYN_THING', 'dynamic', '1', ['Prompt' => 'email']),
  ];

  // The page as HTML, and as a document to look things up in
  function draw(string $page, string $search='', array $with=[]) {
    global $table, $fileRows, $rowsNow, $user, $dateFormatter, $zmMenu, $html, $Servers;
    $table = $with['rows'] ?? $rowsNow;
    $fileRows = $with['files'] ?? [];
    $canEdit = $with['canEdit'] ?? true;
    $action = isset($with['posted']) ? 'options' : null;
    $_REQUEST = $with['posted'] ?? [];
    $error_message = $with['error'] ?? '';
    ob_start();
    if (!function_exists('simpleOptionRow')) {
      require 'skins/classic/views/_options_simple.php';
    } else { // its functions are there already
      $code = file_get_contents('skins/classic/views/_options_simple.php');
      eval(substr($code, strpos($code, '$options = allOptions();')));
    }
    $html = ob_get_clean();
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8"?>'.$html);
    return new DOMXPath($document);
  }
  function one($found, $query) { return $found->query($query)->item(0); }
  function field($found, $name) { return one($found, '//*[@name="'.$name.'" and not(@type="hidden")]'); }

  $found = draw('general');
  check('a page has its options', field($found, 'newConfig[ZM_WEB_TITLE]') !== null);
  check('and no others', $found->query('//div[contains(@class, "option")]')->length == 1);
  check('a value is written as text', field($found, 'newConfig[ZM_WEB_TITLE]')->getAttribute('value') === 'A "b" <c>');
  check('with the start of its help', strpos($html, 'First.') and !strpos($html, 'Second.'));
  check('and is posted to the page it came from', one($found, '//form[@id="simpleOptions"]/input[@name="page"]')->getAttribute('value') == 'general');

  $found = draw('login');
  $switch = field($found, 'newConfig[ZM_OPT_USE_AUTH]');
  check('a switch is on', $switch->hasAttribute('checked') and $switch->getAttribute('role') == 'switch');
  check('and has a 0 before it for when it is off', $switch->previousSibling->getAttribute('value') === '0');
  check('a row that depends on another is below it', strpos(one($found, '//div[@data-requires="ZM_OPT_USE_AUTH=1"]')->getAttribute('class'), 'child') !== false);
  check('and shown while that is on', !one($found, '//div[@data-requires="ZM_OPT_USE_AUTH=1"]')->hasAttribute('hidden'));
  $off = $rowsNow;
  $off[1]['Value'] = '0';
  check('but not while it is off', one(draw('login', '', ['rows' => $off]), '//div[@data-requires="ZM_OPT_USE_AUTH=1"]')->hasAttribute('hidden'));

  ZM\User::$all = [
    new ZM\User(['name' => 'admin', 'Stream' => 'View', 'Events' => 'Edit', 'Monitors' => 'Create', 'System' => 'Edit']),
    new ZM\User(['name' => 'family <x>', 'Stream' => 'View', 'Events' => 'View']),
    new ZM\User(['name' => 'old', 'enabled' => 0, 'System' => 'Edit']),
  ];
  $cells = [];
  foreach (draw('login')->query('//td[2]') as $cell) $cells[] = $cell->textContent;
  check('the users are listed with what they can do', $cells == ['OptionsUserAll', 'OptionsUserWatch, OptionsUserView', 'OptionsUserOff']);
  check('a user name is text', strpos($html, 'family &lt;x&gt;') !== false);

  $found = draw('recordings');
  check('the disk limit is the one of the filter', one($found, '//select[@name="rule[disk][1]"]/option[@selected]')->getAttribute('value') === '95');
  check('nothing is deleted by age yet', one($found, '//select[@name="rule[age]"]/option[@selected]')->getAttribute('value') === '0');
  check('and it says how full the disk is', strpos($html, '1024B of 2048B') !== false);
  ZM\Filter::$all['PurgeWhenFull'] = new ZM\Filter(['AutoEmail' => 1] + $purge);
  $found = draw('recordings');
  check('a filter that does more is not changed here', field($found, 'rule[disk][1]') === null and strpos($html, '?view=filter&amp;Id=3') !== false);
  ZM\Filter::$all['PurgeWhenFull'] = new ZM\Filter($purge);
  check('with one disk there is nothing to say about others', strpos($html, 'OptionsDiskAll') === false);
  ZM\Storage::$all[] = new ZM\Storage(['Id' => 2, 'Name' => 'Big', 'Path' => '/none']);
  draw('recordings');
  check('one rule for two disks says that it deletes from both', substr_count($html, 'OptionsDiskAll') == 1);
  $Servers = [1, 2];
  $found = draw('recordings');
  check('with several servers the disk rows link to the filters', $found->query('//select[starts-with(@name, "rule[disk]")]')->length == 0
    and strpos($html, 'OptionsDiskServers') !== false and strpos($html, 'href="?view=filter"') !== false);
  $Servers = [];
  array_pop(ZM\Storage::$all);

  $found = draw('alerts');
  check('the email rows are there but not shown while emails are off', one($found, '//div[@data-requires="ZM_OPT_EMAIL=1"]')->hasAttribute('hidden'));
  check('the address starts as the one of the user', field($found, 'rule[email_to]')->getAttribute('value') == 'me@example.com');
  check('there is no test email yet', one($found, '//*[@id="testEmail"]') === null);
  $on = $rowsNow;
  $on[4]['Value'] = '1';
  $on[5]['Value'] = 'zm@example.com';
  ZM\Filter::$all['Email on motion'] = new ZM\Filter(['Id' => 4, 'AutoEmail' => 1, 'Background' => 1, 'EmailTo' => 'you@example.com', 'Query' => ['terms' => [
    ['attr' => 'AlarmFrames', 'op' => '>', 'val' => 0], ['cnj' => 'and', 'attr' => 'EndDateTime', 'op' => 'IS NOT', 'val' => 'NULL'],
    ['cnj' => 'and', 'attr' => 'StartDateTime', 'op' => '>', 'val' => '2026-01-01 00:00:00']]]]);
  check('it goes to the saved address', one(draw('alerts', '', ['rows' => $on]), '//*[@id="testEmail"]')->textContent == 'Test you@example.com');
  unset(ZM\Filter::$all['Email on motion']);

  $found = draw('general', '', ['posted' => ['newConfig' => ['ZM_WEB_TITLE' => 'typed']], 'error' => 'It went wrong<br/>']);
  check('after an error the page has what was typed', field($found, 'newConfig[ZM_WEB_TITLE]')->getAttribute('value') == 'typed');
  check('and knows what is saved', field($found, 'newConfig[ZM_WEB_TITLE]')->getAttribute('data-saved') == 'A "b" <c>');
  check('and says what went wrong', one($found, '//*[@role="alert"]')->textContent == 'It went wrong');

  $found = draw('general', '', ['files' => ['ZM_WEB_TITLE' => ['Value' => 'filed', 'File' => '/etc/zm/zm.conf']]]);
  check('an option of a file is locked', field($found, 'newConfig[ZM_WEB_TITLE]')->hasAttribute('disabled') and one($found, '//div[@data-locked]') !== null);
  check('and shows the value of the file', field($found, 'newConfig[ZM_WEB_TITLE]')->getAttribute('value') == 'filed' and strpos($html, 'OptionsSetInFile') !== false);
  $found = draw('login', '', ['canEdit' => false]);
  check('without the permission everything is locked', $found->query('//*[starts-with(@name, "newConfig") and not(@disabled)]')->length == 0);
  check('also a row that depends on another', one($found, '//div[@data-requires]')->hasAttribute('data-locked'));

  $found = draw('', 'email');
  $labels = [];
  foreach ($found->query('//div[contains(@class, "option")]//label') as $label) $labels[] = $label->getAttribute('for');
  check('a search finds options by name and text, the simple ones first', $labels == ['option_ZM_OPT_EMAIL', 'option_rule_email', 'option_rule_email_to', 'option_ZM_FROM_EMAIL', 'option_ZM_SSMTP_MAIL']);
  check('but none that the system writes itself', strpos($html, 'ZM_DYN_THING') === false);
  check('it marks the words', strpos($html, 'Send <mark>email</mark>s') !== false and strpos($html, 'ZM_FROM_<mark>EMAIL</mark>') !== false);
  check('and names the page of each', strpos($html, 'page=alerts">OptionsAlerts') !== false and strpos($html, 'tab=mail">OptionsAll') !== false);
  check('a row that does not apply is locked, not left out', field($found, 'newConfig[ZM_FROM_EMAIL]')->hasAttribute('disabled') and !one($found, '//div[@hidden and @data-requires]'));
  check('and links a tab with that name', strpos($html, '?view=options&amp;tab=mail">Email') !== false);
  $found = draw('', 'ssmtp');
  check('what a row needs of options that are not there goes with the form', json_decode(one($found, '//form[@id="simpleOptions"]')->getAttribute('data-values'), true) == ['ZM_OPT_EMAIL' => '0']);
  draw('', '<b>"');
  check('a search is written as text', strpos($html, 'No "&lt;b&gt;&quot;"') !== false and strpos($html, '<b>"') === false);
  draw('', 'hash_secret', ['canEdit' => false]);
  check('a private value is not shown without the permission', strpos($html, 'topsecret') === false and strpos($html, 'ZM_AUTH_<mark>HASH_SECRET</mark>') !== false);
  check('marking leaves tags and entities alone', markWords('<a href="?amp">amp &amp; x</a>', ['amp']) == '<a href="?amp"><mark>amp</mark> &amp; x</a>');

  foreach (['sounds/snap.ogg', 'includes/Filter.php', 'includes/Storage.php'] as $file) unlink("$dir/$file");
  rmdir("$dir/sounds"); rmdir("$dir/includes"); rmdir($dir);
  echo "$passed passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
