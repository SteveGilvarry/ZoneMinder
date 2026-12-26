<?php
// "zmc --test" opens a camera's stream before the camera is added. It takes
// the login on standard input, and needs neither zm.conf nor the database.
// tests/zm_camera_test.cpp covers what it reports. This runs the program, to
// check its command line and that the login shows up nowhere.
//
// ZM_TEST_ZMC=build/src/zmc php tests/php/test_zmc_test_option.php   (from the repo root)

$zmc = getenv('ZM_TEST_ZMC');
if (!$zmc) {
  echo "skipped: set ZM_TEST_ZMC to a built zmc\n";
  exit(0);
}

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) {
    echo "ok - $name\n";
  } else {
    $failures++;
    echo 'not ok - '.$name.' (got '.var_export($got, true).' want '.var_export($want, true).")\n";
  }
}

const USERNAME = "ad'min";
const PASSWORD = 'p@ss:w/r %d';
$dir = sys_get_temp_dir().'/zmc_test_option_'.getmypid();
mkdir($dir);

// A camera that wants a login, sends a clip, and notes what the process list
// shows while zmc is connected.
$clip = realpath(__DIR__.'/../data/mp4/hevc-gop.mp4');
file_put_contents($dir.'/camera.php', '<?php
file_put_contents('.var_export($dir.'/ps', true).', shell_exec("ps -ww -eo args"), FILE_APPEND);
if (($_SERVER["PHP_AUTH_USER"] ?? "") !== '.var_export(USERNAME, true).' or ($_SERVER["PHP_AUTH_PW"] ?? "") !== '.var_export(PASSWORD, true).') {
  header("WWW-Authenticate: Basic realm=\"cam\"");
  http_response_code(401);
  exit;
}
header("Content-Type: video/mp4");
header("Content-Length: ".filesize('.var_export($clip, true).'));
readfile('.var_export($clip, true).');
');
$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
$camera = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$port, $dir.'/camera.php'],
  [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 50 and !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

function run($args, $input) {
  global $zmc, $dir;
  // No zm.conf can be found from here, and there is no database
  $process = proc_open(array_merge([realpath($zmc)], $args),
    [['pipe', 'r'], ['pipe', 'w'], ['file', $dir.'/stderr', 'w']], $pipes, $dir, ['ZM_DBG_LEVEL' => '9', 'PATH' => getenv('PATH')]);
  fwrite($pipes[0], $input);
  fclose($pipes[0]);
  $output = stream_get_contents($pipes[1]);
  $status = proc_close($process);
  return [$status, $output, file_get_contents($dir.'/stderr')];
}
function ask($password) {
  global $port;
  return json_encode(['step'=>'open', 'urls'=>['http://127.0.0.1:'.$port.'/a'], 'username'=>USERNAME, 'password'=>$password]);
}

list($status, $output, $errors) = run(['--test'], ask(PASSWORD));
$parts = explode("\n", $output, 2);
$reply = json_decode($parts[0], true);
check('it exits with 0', $status, 0);
check('it logs in and opens the stream', array($reply['reason'] ?? null, $reply['width'] ?? null), array('', 160));
check('the picture follows the first line, and nothing else does',
  array(substr($parts[1] ?? '', 0, 2), strlen($parts[1] ?? '')), array("\xFF\xD8", $reply['jpeg_bytes'] ?? null));
$seen = $output.$errors.file_get_contents($dir.'/ps');
check('the process list was read while it ran', strpos($seen, '--test') !== false, true);
foreach (array('as typed' => PASSWORD, 'encoded' => rawurlencode(PASSWORD), 'in base64' => base64_encode(USERNAME.':'.PASSWORD)) as $form => $text) {
  check('the password shows up nowhere, '.$form, strpos($seen, $text) !== false, false);
}

list($status, $output, $errors) = run(['--test'], ask('wrong-Pa55'));
check('a wrong password is a refused login', json_decode($output, true)['reason'] ?? null, 'login');
check('and it is not in the errors', strpos($errors, 'wrong-Pa55') !== false, false);

list($status, $output, $errors) = run(['--test'], 'not json');
check('input it cannot read exits with 1', array($status, $output), array(1, ''));
list($status, $output, $errors) = run(['--test', '-m', '1'], ask(PASSWORD));
check('--test does not go with a monitor', array($status, $output), array(1, ''));

// Cameras make their own certificate, which nobody has signed
if (function_exists('openssl_pkey_new') and function_exists('pcntl_fork')) {
  $key = openssl_pkey_new(['private_key_bits'=>2048]);
  $certificate = openssl_csr_sign(openssl_csr_new(['commonName'=>'camera'], $key), null, $key, 2);
  openssl_x509_export($certificate, $pem);
  openssl_pkey_export($key, $key_pem);
  file_put_contents($dir.'/pem', $pem.$key_pem);
  $listener = stream_socket_server('ssl://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    stream_context_create(['ssl'=>['local_cert'=>$dir.'/pem']]));
  $child = pcntl_fork();
  if (!$child) {
    while (true) {
      $client = @stream_socket_accept($listener, 20);
      if (!$client) continue;
      while (($line = fgets($client)) !== false and trim($line) !== '');
      @fwrite($client, "HTTP/1.1 200 OK\r\nConnection: close\r\nContent-Type: video/mp4\r\nContent-Length: ".filesize($clip)."\r\n\r\n".file_get_contents($clip));
      fclose($client);
    }
  }
  list($status, $output) = run(['--test'], json_encode(['step'=>'open', 'urls'=>['https://'.stream_socket_get_name($listener, false).'/a'], 'username'=>'', 'password'=>'']));
  check('https with a certificate the camera made itself', json_decode(explode("\n", $output)[0], true)['reason'] ?? null, '');
  posix_kill($child, 9);
  pcntl_waitpid($child, $status);
}

proc_terminate($camera);
array_map('unlink', glob($dir.'/*'));
rmdir($dir);
echo $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
