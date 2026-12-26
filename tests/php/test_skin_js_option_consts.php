<?php
// js/skin.js.php declares every option as a JavaScript constant, and some more by hand. A
// name declared twice is a syntax error, and then no script on any page runs.
//
// Run as: php tests/php/test_skin_js_option_consts.php [repo root]

$root = $argv[1] ?? dirname(__DIR__, 2);
$source = file_get_contents($root.'/web/skins/classic/js/skin.js.php');
$start = strrpos($source, "global \$user;\nif (\$user) {");
if ($start === false) {
  echo "FAIL: could not find the loop over the options\n";
  exit(1);
}
$loop = preg_replace('/\?>\s*$/', '', substr($source, $start));
preg_match_all('/^\s*(?:const|let|var) (ZM_\w+)/m', substr($source, 0, $start), $m);
$byHand = $m[1];

$options = file_get_contents($root.'/scripts/ZoneMinder/lib/ZoneMinder/ConfigData.pm.in');
preg_match_all("/^    name\s*=>\s*'(\w+)'/m", $options, $m);
$user = true;
$zm_config = array();
foreach ($m[1] as $name) $zm_config[$name] = array('Value' => '', 'Type' => 'string');

ob_start();
eval($loop);
preg_match_all('/^const (\w+)/m', ob_get_clean(), $m);

$failures = 0;
if (count($m[1]) < 100) {
  $failures++;
  echo 'FAIL: only '.count($m[1])." options became constants\n";
}
$twice = array_values(array_intersect($m[1], $byHand));
if ($twice) {
  $failures++;
  echo 'FAIL: declared twice: '.implode(', ', $twice)."\n";
}
if (!in_array('ZM_WEB_VIEWING_TIMEOUT', $byHand)) {
  $failures++;
  echo "FAIL: the viewing timeout needs a constant even when its row is missing\n";
}
if ($failures) exit(1);
echo "All tests passed\n";
