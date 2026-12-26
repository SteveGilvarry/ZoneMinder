<?php
// Saving the Images, MQTT or Telemetry options never showed "restart required", although
// zmc reads the image and MQTT settings and zmtelemetry its settings only when they start.
//
// Run as: php tests/php/test_options_restart_warning_tabs.php [root]   (root defaults to the repo)

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
set_include_path($root.'/web');
require $root.'/web/includes/option_pages.php';

$failures = 0;
function check($n, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $n\n";
  else { $failures++; echo "FAIL - $n (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}
function restart_for($tab) {
  return optionsNeedRestart(array(array('Name' => 'ZM_X', 'Category' => $tab)));
}

foreach (array('images', 'MQTT', 'telemetry', 'x10', 'system', 'config', 'logging', 'network', 'mail', 'upload') as $tab) {
  check("saving the $tab tab asks for a restart", restart_for($tab), true);
}
foreach (array('web', 'API', 'highband', 'medband', 'lowband') as $tab) {
  check("saving the $tab tab does not ask for a restart", restart_for($tab), false);
}

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
