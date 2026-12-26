<?php
// Tests for web/ajax/camera_test.php, the requests that test a camera before
// it is added. It runs in PHP's own web server, with the real CSRF check and
// real sessions. Small scripts stand in for zmc and zmonvif-probe.pl. They
// note how they were called and answer from a file.
//
// Run: php tests/php/test_camera_test_ajax.php

if (!function_exists('curl_init')) {
  echo "skip - needs curl\n";
  exit(0);
}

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
$dir = sys_get_temp_dir().'/zm_camera_test_'.getmypid();
mkdir($dir.'/bin', 0700, true);
mkdir($dir.'/sessions');

// The programs. Each writes a line to calls: when it started, its process id,
// arguments and input.
$program = '#!'.PHP_BINARY."\n".'<?php
$dir = '.var_export($dir, true).';
$me = basename($argv[0]);
$input = stream_get_contents(STDIN);
file_put_contents("$dir/calls", json_encode([$me, getmypid(), array_slice($argv, 1), json_decode($input, true), microtime(true)])."\n", FILE_APPEND | LOCK_EX);
$plan = json_decode(file_get_contents("$dir/plan"), true);
if (isset($plan["sleep"])) usleep((int)($plan["sleep"] * 1000000));
if ($me == "zmc") {
  echo json_encode($plan["zmc"]), "\n";
  if (!empty($plan["zmc"]["jpeg_bytes"])) echo "\xFF\xD8picture";
} else {
  $port = parse_url($argv[2], PHP_URL_PORT);
  echo json_encode($plan["onvif"][$port] ?? ["reason"=>"not_found", "manufacturer"=>"", "streams"=>[]]), "\n";
}
exit($plan["exit"] ?? 0);
';
foreach (array('zmc', 'zmonvif-probe.pl') as $name) {
  file_put_contents("$dir/bin/$name", $program);
  chmod("$dir/bin/$name", 0700);
}

// What index.php does before it includes an ajax file
file_put_contents($dir.'/index.php', '<?php
namespace ZM {
  function log_it($m) { file_put_contents('.var_export($dir.'/log', true).', $m."\n", FILE_APPEND); }
  function Debug($m) { log_it($m); } function Info($m) { log_it($m); } function Warning($m) { log_it($m); } function Error($m) { log_it($m); }
}
namespace {
define("ZM_PATH_BIN", '.var_export($dir.'/bin', true).');
define("ZM_ENABLE_CSRF_MAGIC", 1);
define("ZM_AUTH_HASH_SECRET", "for the test");
define("HTTP_STATUS_OK", 200); define("HTTP_STATUS_FORBIDDEN", 403); define("HTTP_STATUS_BAD_REQUEST", 400);
session_save_path('.var_export($dir.'/sessions', true).');
function zm_session_start() { session_start(); }
function csrf_startup() { csrf_conf("rewrite-js", "x.js"); }
function jsonEncode(&$value) { return json_encode($value); }
function validHtmlStr($value) { return $value; }
function ajaxError($message, $code=200, $reason=null) {
  ZM\Debug($message." from ".print_r(debug_backtrace(), true));
  if ($code != 200) { header("HTTP/1.0 $code $message"); exit; }
  exit(json_encode(["result"=>"Error", "message"=>$message]));
}
class TestUser { public $hidden = []; function unviewableMonitorIds() { return $this->hidden; } }
$user = new TestUser();
$who = $_GET["who"] ?? "admin";
if ($who == "restricted") $user->hidden = [3];
function canCreate($area) { global $who; return $area == "Monitors" and $who != "viewer"; }
chdir('.var_export($web, true).');
set_include_path('.var_export($web, true).');
zm_session_start();
session_write_close();
if (isset($_GET["token"])) {
  require_once("includes/csrf/csrf-magic.php");
  while (ob_get_level()) ob_end_clean();
  exit(csrf_get_tokens());
}
require "ajax/camera_test.php";
}
');

function free_port() {
  $socket = stream_socket_server('tcp://127.0.0.1:0');
  $port = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
  fclose($socket);
  return $port;
}
$port = free_port();
$server = proc_open([PHP_BINARY, '-d', 'output_buffering=4096', '-S', '127.0.0.1:'.$port, $dir.'/index.php'],
  [['file', '/dev/null', 'r'], ['file', $dir.'/server', 'w'], ['file', $dir.'/server', 'a']], $pipes, $dir, array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS'=>'4']));
register_shutdown_function(function() use ($server, $dir) {
  $status = proc_get_status($server);
  shell_exec('pkill -P '.$status['pid'].' 2>/dev/null');
  proc_terminate($server);
  foreach (array('bin/', 'sessions/', '') as $sub) array_map('unlink', array_filter(glob("$dir/$sub*"), 'is_file'));
  @rmdir("$dir/bin"); @rmdir("$dir/sessions"); @rmdir($dir);
});
for ($i = 0; $i < 50 and !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

const PASSWORD = 'p@ss"w0rd \'é';
$cookie = 'PHPSESSID=abcdefabcdefabcdefabcdef12';
function request($fields, $query = '', $seconds = 60, $post = true) {
  global $port, $cookie;
  $curl = curl_init("http://127.0.0.1:$port/?$query");
  curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_COOKIE=>$cookie, CURLOPT_TIMEOUT_MS=>(int)($seconds * 1000)]);
  if ($post) curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($fields));
  return $curl;
}
$token = curl_exec(request([], 'token=1', 10, false));
function ask($fields, $query = '') {
  global $token, $dir;
  @unlink("$dir/calls");
  $curl = request($fields + ['username'=>'admin', 'password'=>PASSWORD, '__csrf_magic'=>$token], $query);
  $body = (string)curl_exec($curl);
  @file_put_contents("$dir/replies", $body, FILE_APPEND);
  return json_decode($body, true) ?? ['status'=>curl_getinfo($curl, CURLINFO_RESPONSE_CODE)];
}
function plan($plan) { global $dir; file_put_contents("$dir/plan", json_encode($plan)); }
function calls() { global $dir; return array_map(function($line) { return json_decode($line, true); }, @file("$dir/calls") ?: []); }
// The loopback is refused, so the tests that need a camera to be there use an
// address of this machine on its network. It has to be one that can be
// connected to from here: on a VPN's address that may not work.
function own_address() {
  foreach (net_get_interfaces() ?: [] as $interface) {
    foreach ($interface['unicast'] ?? [] as $unicast) {
      $address = $unicast['address'] ?? '';
      if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) or preg_match('/^(127|0)\./', $address)) continue;
      $listener = @stream_socket_server("tcp://$address:0");
      if ($listener and @stream_socket_client('tcp://'.stream_socket_get_name($listener, false), $errno, $errstr, 0.5)) return $address;
    }
  }
  return '';
}

$opened = ['reason'=>'', 'width'=>640, 'height'=>360, 'bits'=>8, 'fps'=>15.5, 'codec'=>'h264', 'audio'=>'', 'jpeg_bytes'=>9];
plan(['zmc'=>$opened]);

// Who may ask
$url = 'rtsp://192.0.2.7:554/live?a=1&b=2';
check('a request without a token', ask(['step'=>'open', 'url'=>$url, '__csrf_magic'=>'']), ['status'=>403]);
check('with a wrong token', ask(['step'=>'open', 'url'=>$url, '__csrf_magic'=>'key:abc,'.time()]), ['status'=>403]);
$curl = request([], 'step=open&url='.urlencode($url), 10, false);
curl_exec($curl);
check('a GET', curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 400);
check('someone who cannot add monitors', ask(['step'=>'open', 'url'=>$url], 'who=viewer'), ['status'=>403]);
check('someone who may only see some monitors', ask(['step'=>'open', 'url'=>$url], 'who=restricted'), ['status'=>403]);
check('no program ran for any of them', calls(), []);
check('a step that does not exist', ask(['step'=>'other']), ['status'=>400]);
check('a password that is a list', ask(['step'=>'open', 'url'=>$url, 'password'=>['a']]), ['status'=>400]);

// open
check('open', ask(['step'=>'open', 'url'=>$url]), ['result'=>'Ok', 'reason'=>'', 'width'=>640, 'height'=>360, 'bits'=>8, 'fps'=>15.5,
  'codec'=>'h264', 'audio'=>'', 'picture'=>'data:image/jpeg;base64,'.base64_encode("\xFF\xD8picture")]);
$call = calls()[0];
check('runs zmc, with everything on its input', [$call[0], $call[2], $call[3]],
  ['zmc', ['--test'], ['step'=>'open', 'urls'=>[$url], 'username'=>'admin', 'password'=>PASSWORD]]);
foreach (['rtsp://127.0.0.1/a', 'rtsp://localhost/a', 'http://169.254.169.254/latest', 'file:///etc/passwd', 'rtsp://a:b@192.0.2.7/a', ''] as $bad) {
  check('open refuses '.$bad, [ask(['step'=>'open', 'url'=>$bad]), calls()], [['result'=>'Ok', 'reason'=>'address'], []]);
}
check('open with a name nobody knows', ask(['step'=>'open', 'url'=>'rtsp://no-such-host.invalid/a'])['reason'], 'no_answer');
plan(['zmc'=>['reason'=>'login', 'width'=>0, 'height'=>0, 'bits'=>0, 'fps'=>0, 'codec'=>'', 'audio'=>'', 'jpeg_bytes'=>0]]);
$reply = ask(['step'=>'open', 'url'=>$url]);
check('open, login refused', [$reply['reason'], $reply['picture']], ['login', '']);
plan(['zmc'=>$opened, 'exit'=>1]);
check('open, when zmc fails', ask(['step'=>'open', 'url'=>$url]), ['result'=>'Ok', 'reason'=>'failed']);

// hold
$held = ['reason'=>'', 'failed'=>-1, 'view'=>'same', 'key_frame_gap'=>50];
plan(['zmc'=>$held]);
check('hold', ask(['step'=>'hold', 'urls'=>[$url, 'rtsp://192.0.2.7/b']]), ['result'=>'Ok'] + $held);
check('sends both', calls()[0][3]['urls'], [$url, 'rtsp://192.0.2.7/b']);
check('hold refuses one bad address of two', [ask(['step'=>'hold', 'urls'=>[$url, 'file:///a']])['reason'], calls()], ['address', []]);
check('hold with no list', ask(['step'=>'hold', 'urls'=>'x']), ['status'=>400]);
check('hold with three', ask(['step'=>'hold', 'urls'=>[$url, $url, $url]]), ['status'=>400]);

// Two at once in one session, which PHP does one after the other if the
// session is left open. PHP's web server sometimes gives both to one of its
// workers, so there are a few attempts.
plan(['zmc'=>$opened, 'sleep'=>1]);
$together = false;
for ($attempt = 0; $attempt < 5 and !$together; $attempt++) {
  @unlink("$dir/calls");
  $multi = curl_multi_init();
  $both = [];
  foreach ([1, 2] as $i) {
    $both[$i] = request(['step'=>'open', 'url'=>$url, 'username'=>'admin', 'password'=>PASSWORD, '__csrf_magic'=>$token]);
    curl_multi_add_handle($multi, $both[$i]);
  }
  do { curl_multi_exec($multi, $running); curl_multi_select($multi, 0.1); } while ($running);
  $calls = calls();
  $together = count($calls) == 2 && abs($calls[0][4] - $calls[1][4]) < 0.9;
}
check('two requests run at the same time', $together, true);

// hold takes 20 seconds to start at most, and then 10
plan(['zmc'=>$held, 'sleep'=>27]);
$slow = request(['step'=>'hold', 'urls'=>[$url], 'username'=>'admin', 'password'=>PASSWORD, '__csrf_magic'=>$token]);
$multi = curl_multi_init();
curl_multi_add_handle($multi, $slow);
do { curl_multi_exec($multi, $running); curl_multi_select($multi, 0.1); } while ($running);
$body = curl_multi_getcontent($slow);
check('a hold of 27 seconds', json_decode($body, true)['reason'] ?? $body, '');
// php-fpm behind Apache passes nothing on until it has 8 kB, and until then
// PHP does not notice that the browser has gone
check('what is sent while waiting fills its buffer several times a second', strspn($body, ' ') > 27 * 2 * 8192, true);

// Compressed, it would never fill that buffer
$headers = [];
curl_setopt_array($curl = request(['step'=>'open', 'url'=>'x', '__csrf_magic'=>$token]), [CURLOPT_HEADERFUNCTION=>function($c, $line) use (&$headers) { $headers[] = trim($line); return strlen($line); }]);
curl_exec($curl);
check('the web server is told not to compress it', in_array('Content-Encoding: none', $headers), true);

// Stop
plan(['zmc'=>$opened, 'sleep'=>30]);
@unlink("$dir/calls");
curl_exec(request(['step'=>'open', 'url'=>$url, 'username'=>'admin', 'password'=>PASSWORD, '__csrf_magic'=>$token], '', 1));
$pid = calls()[0][1] ?? 0;
usleep(2000000);
check('stopping the request ends the program within 2 seconds', $pid ? trim((string)shell_exec("ps -p $pid -o pid=")) : 'it did not start', '');

// find
check('find refuses this machine', [ask(['step'=>'find', 'host'=>'127.0.0.1'])['reason'], calls()], ['address', []]);
check('find with a name nobody knows', ask(['step'=>'find', 'host'=>'no-such-host.invalid'])['reason'], 'no_answer');
check('find with no host', ask(['step'=>'find', 'host'=>''])['reason'], 'address');

$own = own_address();
if ($own === '') {
  echo "skip - the rest of find needs an address on a network\n";
} else {
  $listener = stream_socket_server("tcp://$own:0");
  $web_port = (int)substr(strrchr(stream_socket_get_name($listener, false), ':'), 1);
  $stream = function($path, $source, $w, $h) { return ['url'=>"rtsp://192.168.0.64:554$path", 'source'=>$source, 'name'=>"N$w", 'width'=>$w, 'height'=>$h]; };
  $find = function($onvif, $fields = []) use ($own, $web_port, $opened) {
    if (isset($onvif['streams'])) $onvif += ['sources'=>count(array_unique(array_filter(array_column($onvif['streams'], 'source'))))];
    plan(['zmc'=>$opened, 'onvif'=>[$web_port=>$onvif]]);
    return ask($fields + ['step'=>'find', 'host'=>$own, 'port'=>$web_port]);
  };
  $summary = function($reply) { return array_map(function($l) { return $l['from'].' '.$l['source'].' '.preg_replace('#^rtsp://[^/]*#', '', $l['url']); }, $reply['links']); };

  $reply = $find(['reason'=>'', 'manufacturer'=>'HIKVISION', 'streams'=>[$stream('/Streaming/Channels/101', 1, 3840, 2160), $stream('/other', 1, 640, 360)]]);
  check('find', [$reply['result'], $reply['reason'], $reply['onvif'], $reply['there']], ['Ok', '', 'ok', true]);
  check('ONVIF links at the typed host, first', $reply['links'][0],
    ['url'=>"rtsp://$own:554/Streaming/Channels/101", 'source'=>1, 'name'=>'N3840', 'width'=>3840, 'height'=>2160, 'from'=>'onvif', 'brand'=>'']);
  check('then the usual links of that brand, for the same source, without repeats',
    $summary($reply), ['onvif 1 /Streaming/Channels/101', 'onvif 1 /other', 'brand 1 /Streaming/Channels/102']);
  $call = array_values(array_filter(calls(), function($c) use ($web_port) { return strpos($c[2][1], ":$web_port/"); }))[0];
  $limit = $call[3]['seconds'] ?? null;
  unset($call[3]['seconds']);
  check('the ONVIF login is on its input', [$call[2], $call[3]],
    [['streams', "http://$own:$web_port/onvif/device_service"], ['username'=>'admin', 'password'=>PASSWORD]]);
  check('and how long it has, less than it is given', $limit > 5 && $limit < 10, true);
  check('how many cameras', $reply['sources'], 1);

  $two = [$stream('/a', 1, 1920, 1080), $stream('/b', 2, 1920, 1080), $stream('/c', 1, 640, 360)];
  check('two sources: numbered, and no usual links', $summary($find(['reason'=>'', 'manufacturer'=>'HIKVISION', 'streams'=>$two])),
    ['onvif 1 /a', 'onvif 2 /b', 'onvif 1 /c']);
  check('ONVIF links and an unknown brand: no guessing',
    $summary($find(['reason'=>'', 'manufacturer'=>'Acme', 'streams'=>[$stream('/a', 1, 1920, 1080)]])), ['onvif 1 /a']);
  $reply = $find(['reason'=>'', 'manufacturer'=>'Acme', 'streams'=>[$stream('/a', 1, 1920, 1080), $stream('/b', null, 640, 360)]]);
  check('a stream that names no source is not another camera', [array_column($reply['links'], 'source'), $reply['sources']], [[1, null], 1]);
  $reply = $find(['reason'=>'', 'manufacturer'=>'HIKVISION', 'sources'=>16, 'streams'=>[$stream('/a', '3', 1920, 1080)]], ['source'=>'3']);
  $call = array_values(array_filter(calls(), function($c) use ($web_port) { return strpos($c[2][1], ":$web_port/"); }))[0];
  check('a source is the same type for every link', $reply['links'][0]['source'], 3);
  check('one camera of a recorder: asked for, and no usual links', [$call[3]['source'] ?? null, $summary($reply), $reply['sources']], [3, ['onvif 3 /a'], 16]);
  $reply = $find(['reason'=>'login', 'manufacturer'=>'', 'streams'=>[]]);
  check('ONVIF refuses the login: every brand', [$reply['reason'], $reply['onvif'], count($reply['links']) >= 16], ['', 'login', true]);
  $reply = $find(['reason'=>'not_found', 'manufacturer'=>'', 'streams'=>[]]);
  check('no ONVIF: every brand', [$reply['onvif'], count($reply['links']) >= 16], ['none', true]);

  $pasted = "rtsp://$own:$web_port/Streaming/Channels/201?x=1";
  $reply = $find(['reason'=>'', 'manufacturer'=>'HIKVISION', 'streams'=>$two], ['url'=>$pasted]);
  check('a pasted link, unchanged, and its twin', [$reply['links'][0]['url'], $summary($reply), calls()],
    [$pasted, ['pasted 2 /Streaming/Channels/201?x=1', 'brand 2 /Streaming/Channels/201', 'brand 2 /Streaming/Channels/202'], []]);
  $reply = $find(['reason'=>'', 'manufacturer'=>'Acme', 'streams'=>$two], ['url'=>"rtsp://$own:$web_port/a"]);
  check('a pasted link that ONVIF also lists: only its own source', $summary($reply), ['pasted 1 /a', 'onvif 1 /c']);
  $reply = $find(['reason'=>'', 'manufacturer'=>'Acme', 'streams'=>$two], ['url'=>"rtsp://$own:$web_port/z"]);
  check('a pasted link from no known source, two sources: nothing else', $summary($reply), ['pasted  /z']);
  check('a pasted link with a login in it', $find([], ['url'=>"rtsp://a:b@$own/z"])['reason'], 'address');
}

// Nothing shows the password
$shown = file_get_contents("$dir/replies").@file_get_contents("$dir/log").file_get_contents("$dir/server");
check('something was logged', strlen((string)@file_get_contents("$dir/log")) > 0, true);
foreach (['as typed'=>PASSWORD, 'in part'=>'p@ss', 'in a URL'=>rawurlencode(PASSWORD), 'in a form'=>urlencode(PASSWORD)] as $form => $text) {
  check("the password is in no reply and no log, $form", strpos($shown, $text), false);
}

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
