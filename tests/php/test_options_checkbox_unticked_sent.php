<?php
// The Options save leaves a checkbox alone when it is missing from the request, and
// a browser does not send an unticked one. So the form has to send a 0 for it, or
// unticking an option would never be saved.
//
// Runs the boolean branch of the real web/skins/classic/views/options.php, from a repo
// root given as argv[1] (default __DIR__.'/../..'), then submits it as a browser would.
//
// Run as: php tests/php/test_options_checkbox_unticked_sent.php [root]

$root = $argv[1] ?? __DIR__.'/../..';
$src = file_get_contents($root.'/web/skins/classic/views/options.php');
if (!preg_match("/if \(\\\$value\['Type'\] == 'boolean'\) \{(.*?)\} else if/s", $src, $m)) {
  echo "FAIL the boolean branch was not found in options.php\n";
  exit(1);
}
$branch = $m[1];

function render($saved, $optionCanEdit) {
  $name = 'ZM_FLAG';
  $value = array('Value' => $saved);
  ob_start();
  eval($GLOBALS['branch']);
  return ob_get_clean();
}

// What PHP receives for ZM_FLAG, or null when nothing is sent.
function submit($html, $ticked) {
  $doc = new DOMDocument();
  $doc->loadHTML('<form>'.$html.'</form>');
  $pairs = array();
  foreach ($doc->getElementsByTagName('input') as $input) {
    if ($input->hasAttribute('disabled')) continue;
    if ($input->getAttribute('type') == 'checkbox' and !$ticked) continue;
    $pairs[] = urlencode($input->getAttribute('name')).'='.urlencode($input->getAttribute('value'));
  }
  parse_str(implode('&', $pairs), $request);
  return $request['newConfig']['ZM_FLAG'] ?? null;
}

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) { echo "  ok $name\n"; return; }
  $failures++;
  echo "  FAIL $name: got ".var_export($got, true).', want '.var_export($want, true)."\n";
}

check('an unticked checkbox sends 0', submit(render('1', true), false), '0');
check('a ticked checkbox sends 1', submit(render('0', true), true), '1');
check('a disabled checkbox that is on sends nothing', submit(render('1', false), true), null);
check('a disabled checkbox that is off sends nothing', submit(render('0', false), false), null);

exit($failures ? 1 : 0);
