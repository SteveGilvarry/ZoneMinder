<?php
// Tests for web/ajax/add_camera.php, which searches the network for cameras
// and saves the one that was tested. Each request runs in a process of its
// own. A small script stands in for zmonvif-probe.pl, and another for
// includes/actions/monitor.php, which has tests of its own.
//
// Run: php tests/php/test_add_camera_ajax.php

$failures = 0;
$passes = 0;
function check($name, $got, $expected) {
  global $failures, $passes;
  if ($got === $expected) {
    $passes++;
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "not ok - $name\n     got:      ".var_export($got, true)."\n     expected: ".var_export($expected, true)."\n";
  }
}

$web = realpath(__DIR__.'/../../web');
$dir = sys_get_temp_dir().'/zm_add_camera_'.getmypid();
mkdir("$dir/bin", 0700, true);
mkdir("$dir/includes/actions", 0700, true);
mkdir("$dir/map");
foreach (['camera_test.php', 'add_camera.php', 'camera_request.php', 'csrf'] as $name) symlink("$web/includes/$name", "$dir/includes/$name");
register_shutdown_function(function() use ($dir) { shell_exec('rm -r '.escapeshellarg($dir)); });

file_put_contents("$dir/bin/zmonvif-probe.pl", '#!'.PHP_BINARY."\n".'<?php
file_put_contents('.var_export("$dir/called", true).', implode(" ", array_slice($argv, 1)));
if (file_exists('.var_export("$dir/broken", true).')) exit(2);
echo "http://10.0.0.5/onvif/device_service, 1.1, (name=\'Reolink\')\n";
');
chmod("$dir/bin/zmonvif-probe.pl", 0700);
file_put_contents("$dir/includes/actions/monitor.php", '<?php
file_put_contents('.var_export("$dir/saved", true).', json_encode([$action, $_REQUEST]));
if ($_REQUEST["newMonitor"]["Name"] == "Refused") {
  $error_message .= "Error saving new Monitor: disk full<br/>";
  return;
}
$monitor = new class { function Id() { return 7; } function Name() { return "Front door"; } };
');

file_put_contents("$dir/request.php", '<?php
namespace ZM {
  function Debug($m) {} function Warning($m) {} function Error($m) {}
}
namespace {
list(, $post, $method, $who, $check) = $argv;
$_POST = json_decode($post, true);
$_REQUEST = $_POST + ["request"=>"add_camera", "mid"=>"3", "dupId"=>"4"];
$_SERVER["REQUEST_METHOD"] = $method;
define("ZM_ENABLE_CSRF_MAGIC", (int)$check);
define("ZM_AUTH_HASH_SECRET", "for the test");
define("ZM_PATH_BIN", '.var_export("$dir/bin", true).');
define("ZM_PATH_MAP", $_POST["map"] ?? '.var_export("$dir/map", true).');
define("HTTP_STATUS_FORBIDDEN", 403); define("HTTP_STATUS_BAD_REQUEST", 400);
function csrf_startup() { csrf_conf("rewrite-js", "x.js"); }
function ajaxError($message, $code=200) { exit(json_encode(["status"=>$code])); }
function ajaxResponse($result) { exit(json_encode($result)); }
function random_colour() { return "#123456"; }
function validHtmlStr($s) { return $s; }
function zm_session_start() { @session_start(); }
function canCreate($area) { global $who; return $who != "viewer"; }
$user = new class { function unviewableMonitorIds() { global $who; return $who == "restricted" ? [3] : []; } };
$error_message = null; // as index.php leaves it
$Servers = [];
error_reporting(E_ALL); ini_set("display_errors", "1");
chdir('.var_export($dir, true).');
set_include_path('.var_export($dir, true).');
require '.var_export("$web/ajax/add_camera.php", true).';
}
');
function ask($post, $method='POST', $who='admin', $csrf=0) {
  global $dir;
  @unlink("$dir/saved");
  $process = proc_open([PHP_BINARY, "$dir/request.php", json_encode($post), $method, $who, $csrf], [1=>['pipe', 'w']], $pipes);
  $out = stream_get_contents($pipes[1]);
  proc_close($process);
  return json_decode($out, true) ?? $out;
}
function saved() { global $dir; return json_decode((string)@file_get_contents("$dir/saved"), true); }

// Searching
check('cameras found', ask(['step'=>'search']), ['reason'=>'', 'cameras'=>[['address'=>'10.0.0.5', 'name'=>'Reolink']]]);
check('it only asks who is there', file_get_contents("$dir/called"), 'probe 1.1,1.2');
touch("$dir/broken");
check('the search did not work', ask(['step'=>'search']), ['reason'=>'failed', 'cameras'=>[]]);

// Saving
$camera = ['step'=>'save', 'name'=>'Front door', 'recording'=>'Always', 'record'=>'rtsp://10.0.0.5/main', 'motion'=>'rtsp://10.0.0.5/sub',
  'username'=>'admin', 'password'=>'secret', 'width'=>'640', 'height'=>'360', 'gap'=>'40'];
check('saved', ask($camera), ['reason'=>'', 'id'=>7, 'name'=>'Front door', 'message'=>'']);
$saved = saved();
check('by the action of the full form', $saved[0], 'save');
check('as a new monitor and nothing else', array_keys($saved[1]), ['newMonitor']);
check('with what was tested', array_intersect_key($saved[1]['newMonitor'], ['Path'=>1, 'Pass'=>1, 'WebColour'=>1]),
  ['Path'=>'rtsp://10.0.0.5/main', 'Pass'=>'secret', 'WebColour'=>'#123456']);
check('it could not be saved', ask(['name'=>'Refused'] + $camera), ['reason'=>'save', 'message'=>'Error saving new Monitor: disk full']);

$reply = ask(['width'=>'16000000', 'height'=>'9000000'] + $camera);
check('too little shared memory', $reply['reason'] ?? $reply, 'memory');
check('how much it needs', $reply['need'] ?? 0, 3 * 2 * 16000000 * 4 * 9000000 + 1048576);
check('how much there is', ($reply['free'] ?? 0) > 0, true);
check('and it was not saved', saved(), null);
check('no folder for shared memory to look at', ask(['map'=>'/nowhere', 'width'=>'16000000', 'height'=>'9000000'] + $camera)['reason'] ?? '', '');

// Refused
check('a link with a login in it', ask(['record'=>'rtsp://a:b@10.0.0.5/main'] + $camera), ['status'=>400]);
check('a list', ask(['name'=>['a']] + $camera), ['status'=>400]);
check('an unknown step', ask(['step'=>'delete']), ['status'=>400]);
check('GET', ask($camera, 'GET'), ['status'=>400]);
check('may not add monitors', ask($camera, 'POST', 'viewer'), ['status'=>403]);
check('may not see every monitor', ask($camera, 'POST', 'restricted'), ['status'=>403]);
check('from another site', ask($camera, 'POST', 'admin', 1), ['status'=>403]);
check('none of them saved anything', saved(), null);

echo "$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
