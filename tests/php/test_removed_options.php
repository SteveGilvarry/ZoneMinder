<?php
// Options that were removed must not come back in ConfigData, and nothing may still read
// them: an undefined ZM_ constant is a fatal error in PHP and undef in Perl.
//
// Run as: php tests/php/test_removed_options.php [repo root]

$root = $argv[1] ?? dirname(__DIR__, 2);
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

function preg_grep_keys($pattern, $array) {
  return array_intersect_key($array, array_flip(preg_grep($pattern, array_keys($array))));
}

$removed = array(
  'ZM_OPT_X10', 'ZM_X10_DEVICE', 'ZM_X10_HOUSE_CODE', 'ZM_X10_DB_RELOAD_INTERVAL',
  'ZM_BANDWIDTH_DEFAULT', 'ZM_WEB_[HML]_[A-Z_]+',
);

// Where the options are read. The lists of removed names themselves are left out.
$skip = '~/(js/hls[^/]*|video\.js|[^/]*\.min\.js|assets/|vendor/|api/lib/|api/app/tmp/|lang/)~';
$files = array($root.'/zmconfgen.pl.in', $root.'/CMakeLists.txt');
foreach (array('src', 'web', 'scripts') as $dir) {
  $walk = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root.'/'.$dir, FilesystemIterator::SKIP_DOTS));
  foreach ($walk as $file) {
    if ($file->isFile() and !$file->isLink() and preg_match('/\.(php|js|cpp|h|pm|pl|in|ctp|txt)$/', $file->getFilename())
      and !preg_match($skip, substr($file->getPathname(), strlen($root))))
      $files[] = $file->getPathname();
  }
}
check('found the source files', count($files) > 300, true);

$used = array();
$pattern = '/\b('.implode('|', $removed).')\b/';
foreach ($files as $file) {
  foreach (file($file) as $number => $line) {
    if (strpos($line, 'removed option') === false and preg_match($pattern, $line, $m))
      $used[$m[1]][] = substr($file, strlen($root) + 1).':'.($number + 1);
  }
}
foreach ($removed as $name)
  check("$name is not used", array_values(preg_grep_keys('/^'.$name.'$/', $used)), array());

if ($failures) {
  echo "$failures failure(s)\n";
  exit(1);
}
echo "All tests passed\n";
