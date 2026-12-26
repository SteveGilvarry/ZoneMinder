<?php
// A category such as mail/alerts puts an option on the tab mail and on a
// simple Options page. The API answers mail, as it always has, so that other
// apps see no change.
// Run as: php tests/php/test_api_config_category.php

$root = __DIR__.'/../..';
class App { static function uses($class, $path) {} }
class AppModel {}
class AppController {}
require $root.'/web/api/app/Model/Config.php';
$source = file_get_contents($root.'/web/api/app/Controller/ConfigsController.php');
if (!preg_match('/^\tpublic function categories\(.*?^\t}\n/ms', $source, $categories)) die("FAIL - no categories()\n");
if (!preg_match('/^  private function filterCategory\(.*?^  }\n/ms', $source, $filter)) $filter = ['private function filterCategory($c) { return $c; }'];

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) { echo "ok - $name\n"; return; }
  $failures++;
  echo "FAIL - $name (got ".var_export($got, true).', want '.var_export($want, true).")\n";
}

$rows = [
  ['Config' => ['Name' => 'ZM_OPT_EMAIL', 'Category' => 'mail/alerts']],
  ['Config' => ['Name' => 'ZM_NEW_MAIL_MODULES', 'Category' => 'mail']],
  ['Config' => ['Name' => 'ZM_WEB_TITLE', 'Value' => 'x']],
];
$found = method_exists('Config', 'afterFind') ? (new Config())->afterFind($rows) : $rows;
check('an option names its tab only', $found[0]['Config']['Category'], 'mail');
check('as it did', $found[1]['Config']['Category'], 'mail');
check('a result without the category stays as it is', $found[2], $rows[2]);

class FakeConfig {
  function find($type, $options) {
    $rows = [];
    foreach (['auth', 'mail', 'mail/alerts', 'web'] as $c) $rows[] = ['Config' => ['Category' => $c]];
    return method_exists('Config', 'afterFind') ? (new Config())->afterFind($rows) : $rows;
  }
}
eval('class Harness { public $Config, $vars; function set($v) { $this->vars = $v; } function requireSystemView() {} '.$categories[0].'
  '.str_replace('private', 'public', $filter[0]).' }');
$harness = new Harness();
$harness->Config = new FakeConfig();
$harness->categories();
check('each tab is listed once', array_map(function($c) { return $c['Config']['Category']; }, $harness->vars['categories']), ['auth', 'mail', 'web']);
check('and as a list', array_keys($harness->vars['categories']), [0, 1, 2]);

check('asking for a tab finds the options that are also on a simple page',
  $harness->filterCategory(['Name LIKE' => 'x', 'Category' => 'mail']),
  ['Name LIKE' => 'x', ['OR' => ['Category' => 'mail', 'Category LIKE' => 'mail/%']]]);
check('with the model named too', $harness->filterCategory(['Config.Category =' => 'mail']),
  [['OR' => ['Config.Category =' => 'mail', 'Config.Category LIKE' => 'mail/%']]]);
check('other questions stay as they are', $harness->filterCategory(['Name' => 'x']), ['Name' => 'x']);

echo $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
