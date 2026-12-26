<?php
// Saving from a simple Options page or a search: which options may be posted,
// where it goes next, and what is said about a restart.
// Run as: php tests/php/test_options_save_page.php
namespace ZM {
  function Warning($s) {}
  function Error($s) {}
  function Debug($s) {}
  function AuditAction(...$args) { $GLOBALS['audit'][] = implode(' ', $args); }
}
namespace {
$root = __DIR__.'/../..';
$stub = sys_get_temp_dir().'/zmsavepage'.getmypid();
mkdir($stub.'/includes', 0700, true);
file_put_contents($stub.'/includes/option_rules.php', '<?php function saveOptionRules($rules, $options, $values) { $GLOBALS["rules"] = [$rules, $options, $values]; return $rules["error"] ?? ""; }');
set_include_path($stub.PATH_SEPARATOR.$root.'/web');

$failures = $passed = 0;
function check($name, $got, $want) {
  global $failures, $passed;
  if ($got === $want) { $passed++; echo "ok - $name\n"; return; }
  $failures++;
  echo "FAIL - $name (got ".var_export($got, true).', want '.var_export($want, true).")\n";
}
function row($name, $category, $value, $type='string') {
  return ['Name' => $name, 'Category' => $category, 'Value' => $value, 'Type' => $type, 'DefaultValue' => '', 'Requires' => '', 'System' => 0, 'Readonly' => 0];
}
$rows = [
  row('ZM_WEB_TITLE', 'web/general', 'ZoneMinder'),
  row('ZM_WEB_OTHER', 'web', 'x'),
  row('ZM_OPT_EMAIL', 'mail/alerts', '0', 'boolean'),
  row('ZM_EMAIL_HOST', 'mail/alerts', 'localhost'),
  row('ZM_DYN_THING', 'dynamic', '1'),
];
function canEdit($what) { return true; }
function dbLastError() { return ''; }
function dbFetchAll($sql) { return $GLOBALS['rows']; }
function dbFetchNext($result) { return array_shift($GLOBALS['found']); }
function loadConfigFiles() { return []; }
function configFileValue($value, $type) { return $value; }
function loadConfig($define=true) {}
function zm_session_start() {}
function packageControl($command) { $GLOBALS['package'][] = $command; }
function dbQuery($sql, $params=[]) {
  if (strpos($sql, 'UPDATE') === 0) { $GLOBALS['updates'][$params[1]] = $params[0]; return true; }
  // As MySQL would for the three questions that are asked
  $GLOBALS['found'] = array_values(array_filter($GLOBALS['rows'], function($row) use ($sql, $params) {
    $category = $row['Category'];
    if (strpos($sql, 'NOT IN')) return !in_array($category, ['hidden', 'dynamic']);
    if (strpos($sql, 'Category=?') and $category === array_shift($params)) return true;
    foreach ($params as $like) {
      if (preg_match('~^'.preg_replace('/(?<!\\\\)%/', '.*', str_replace(['\\\\%', '\\\\_'], ['\\%', '_'], preg_quote($like, '~'))).'$~', $category)) return true;
    }
    return false;
  }));
  return true;
}
function post($request) {
  global $error_message, $action, $redirect;
  $GLOBALS['updates'] = $GLOBALS['audit'] = $GLOBALS['package'] = [];
  $GLOBALS['rules'] = null;
  $error_message = $redirect = '';
  $_REQUEST = $request + ['action' => 'options'];
  $action = $_REQUEST['action'];
  include $GLOBALS['root'].'/web/includes/actions/options.php';
  return $GLOBALS['updates'];
}
$_SESSION = [];
$new = ['ZM_WEB_TITLE' => 'Home', 'ZM_WEB_OTHER' => 'y', 'ZM_OPT_EMAIL' => '1', 'ZM_DYN_THING' => '2'];

check('a page saves its own options', post(['page' => 'general', 'newConfig' => $new]), ['ZM_WEB_TITLE' => 'Home']);
check('and opens again', $redirect, '?view=options&page=general&saved=1');
check('the log says which page', $audit, ['update config 0 Page: general']);
check('a title needs no restart', $_SESSION, []);
check('a tab saves its options, those on a simple page too', post(['tab' => 'web', 'newConfig' => $new]), ['ZM_WEB_TITLE' => 'Home', 'ZM_WEB_OTHER' => 'y']);
check('and opens again as before', $redirect, '?view=options&tab=web&saved=1');
check('a search saves any option that it can find', array_keys(post(['search' => 'e mail&x', 'newConfig' => $new])), ['ZM_WEB_TITLE', 'ZM_WEB_OTHER', 'ZM_OPT_EMAIL']);
check('and is repeated', $redirect, '?view=options&search=e+mail%26x&saved=1');
check('emails need a restart, and that is remembered', abs($_SESSION['optionsChanged'] - time()) < 5, true);
check('a page that does not exist saves nothing', post(['page' => 'web', 'newConfig' => $new]), []);
check('nor does one with a pattern for a name', post(['page' => '%', 'newConfig' => $new]), []);
check('or a tab with one', post(['tab' => '%', 'newConfig' => $new]), []);
check('or a list for a name', post(['page' => ['general'], 'newConfig' => $new]), []);

post(['page' => 'alerts', 'newConfig' => ['ZM_OPT_EMAIL' => '1'], 'rule' => ['email' => 'motion']]);
check('the rows that are filters are saved with the options they need', [$rules[0], $rules[1], $rules[2]['ZM_OPT_EMAIL']], [['email' => 'motion'], ['ZM_OPT_EMAIL' => '1'], '0']);
check('a filter that cannot be saved stops the rest', post(['page' => 'alerts', 'newConfig' => ['ZM_OPT_EMAIL' => '1'], 'rule' => ['error' => 'No address']]), []);
check('and the page says so', [$error_message, $redirect], ['No address', '']);

$_SESSION = ['optionsChanged' => 5];
post(['action' => 'restart', 'page' => 'alerts']);
check('a restart', [$package, $_SESSION, $redirect], [['restart'], [], '?view=options&page=alerts']);

unlink($stub.'/includes/option_rules.php'); rmdir($stub.'/includes'); rmdir($stub);
echo "$passed passed, $failures failed\n";
exit($failures ? 1 : 0);
}
