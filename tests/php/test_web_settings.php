<?php
// web/skins/classic/includes/config.php gives the pages their refresh, scale and rate
// settings as ZM_WEB_* constants. Every one that the web code reads must be defined,
// either there or by an option: an undefined constant is a fatal error in PHP 8, and the
// page is blank. The skin config runs in a child process, as constants can't be undone.
//
// Run as: php tests/php/test_web_settings.php [repo root]

$root = isset($argv[1]) && $argv[1] != '--child' ? $argv[1] : dirname(__DIR__, 2);
if (isset($argv[1]) and $argv[1] == '--child') {
  function translate($s) { return $s; }
  foreach (json_decode($argv[3], true) as $name => $value) define($name, $value);
  require $argv[2].'/web/skins/classic/includes/config.php';
  $defined = array();
  foreach (get_defined_constants(true)['user'] as $name => $value) {
    if (strpos($name, 'ZM_WEB_') === 0) $defined[$name] = $value;
  }
  echo json_encode($defined);
  exit(0);
}

$failures = 0;
function check($what, $actual, $expected) {
  global $failures;
  if ($actual === $expected) {
    echo "ok: $what\n";
    return;
  }
  $failures++;
  echo "FAIL: $what\n  expected ".var_export($expected, true)."\n  got      ".var_export($actual, true)."\n";
}
function settings($options = array()) {
  global $root;
  $out = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' --child '.escapeshellarg($root).' '.
    escapeshellarg(json_encode((object)$options)).' 2>&1');
  return json_decode($out, true) ?? array('error' => $out);
}

$plain = settings();
check('the skin config loads without any option', $plain['error'] ?? 'ok', 'ok');

$options = file_get_contents($root.'/scripts/ZoneMinder/lib/ZoneMinder/ConfigData.pm.in');
preg_match_all("/name\s*=>\s*'(ZM_WEB_\w+)'/", $options, $m);
$options = $m[1];
check('no option belongs to a bandwidth profile', array_values(preg_grep('/^ZM_WEB_[HML]_/', $options)), array());
$undefined = array();
foreach (array('web/ajax', 'web/includes', 'web/skins/classic') as $dir) {
  $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$dir, FilesystemIterator::SKIP_DOTS));
  foreach ($walk as $file) {
    if ($file->getExtension() != 'php') continue;
    foreach (token_get_all(file_get_contents($file->getPathname())) as $token) {
      if (is_array($token) and $token[0] == T_STRING and strpos($token[1], 'ZM_WEB_') === 0
        and !isset($plain[$token[1]]) and !in_array($token[1], $options))
        $undefined[$token[1]] = $file->getFilename();
    }
  }
}
// Read only after a defined() check
unset($undefined['ZM_WEB_FAVICON']);
check('every ZM_WEB_ setting that the pages read is defined', $undefined, array());

// The two timeouts are options. Until zmupdate.pl -f adds their rows they have no
// constant, so the skin supplies the default, and must leave a set one alone.
check('the viewing timeout is off by default', $plain['ZM_WEB_VIEWING_TIMEOUT'] ?? null, 0);
check('the request timeout is 10 seconds by default', $plain['ZM_WEB_AJAX_TIMEOUT'] ?? null, 10000);
$set = settings(array('ZM_WEB_VIEWING_TIMEOUT' => '300', 'ZM_WEB_AJAX_TIMEOUT' => '30000'));
check('a viewing timeout that is set is kept', $set['ZM_WEB_VIEWING_TIMEOUT'] ?? $set, '300');
check('a request timeout that is set is kept', $set['ZM_WEB_AJAX_TIMEOUT'] ?? $set, '30000');
check('both are options', array_values(array_intersect($options, array('ZM_WEB_VIEWING_TIMEOUT', 'ZM_WEB_AJAX_TIMEOUT'))),
  array('ZM_WEB_VIEWING_TIMEOUT', 'ZM_WEB_AJAX_TIMEOUT'));

if ($failures) {
  echo "$failures failure(s)\n";
  exit(1);
}
echo "All tests passed\n";
