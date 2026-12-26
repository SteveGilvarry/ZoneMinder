<?php
//
// Tests a camera before it is added. Each step is a request of its own, so
// that the page can show progress and stop the step that is running. They are
// POST requests with username, password and step:
//
//   find  host, with port, url (a link that was pasted) and source (one camera
//         of a recorder) if given.
//         Lists the links to try: [{url, source, name, width, height, from,
//         brand}]. Links with the same source show the same view. It is null
//         when that is not known. sources is how many cameras there are, which
//         can be more than there was time to list.
//   open  url. Opens one stream and says what it sends, with a picture.
//   hold  urls, one or two. Keeps them open together for 10 seconds.
//
// Every reply has a reason, '' when the step worked: address, no_answer,
// login, not_found, no_picture, unsupported, camera_error or failed.
//
// The login must not reach a log. ajaxError() logs a backtrace with the
// arguments of every function in it, so it is only called from this level.

require_once('includes/camera_test.php');

if (($_SERVER['REQUEST_METHOD'] ?? '') != 'POST') ajaxError('Testing a camera needs a POST request', HTTP_STATUS_BAD_REQUEST);

// index.php leaves requests out of its CSRF check. This one makes the server
// connect to an address, so another site must not be able to send it.
if (ZM_ENABLE_CSRF_MAGIC) {
  require_once('includes/csrf/csrf-magic.php');
  if (!csrf_check(false)) ajaxError('The page has expired. Reload it and try again', HTTP_STATUS_FORBIDDEN);
}

// The same as for saving a new monitor
if (!canCreate('Monitors') or $user->unviewableMonitorIds()) {
  ajaxError('Testing a camera requires permission to add monitors', HTTP_STATUS_FORBIDDEN);
}

foreach (['step', 'username', 'password', 'host', 'port', 'url', 'source'] as $name) {
  if (isset($_POST[$name]) and !is_string($_POST[$name])) ajaxError("Invalid $name", HTTP_STATUS_BAD_REQUEST);
}

// Requests for one session wait for each other while it is open
if (session_status() == PHP_SESSION_ACTIVE) session_write_close();

// A step can take 32 seconds. A space sent now and then finds out whether the
// browser is still there, and JSON may start with spaces. That needs every
// buffer out of the way.
ignore_user_abort(true);
set_time_limit(60);
@ini_set('zlib.output_compression', '0');
while (ob_get_level()) ob_end_clean();
header('Content-Type: application/json');
header('X-Accel-Buffering: no');
// Keeps Apache from compressing it, which would hold the spaces back
header('Content-Encoding: none');

// Behind a web server with a buffer of its own, such as Apache with php-fpm,
// PHP finds out only once that is full. It is 8 kB there.
function cameraTestWaiting(): bool {
  echo str_repeat(' ', 8192);
  flush();
  return !connection_aborted();
}

// Runs zmc --test on the links, and returns the line of JSON it answers with
// and what follows it.
function cameraTestZmc(string $step, array $urls): array {
  $checked = [];
  foreach ($urls as $url) {
    $ip = is_string($url) ? cameraTestResolve((string)parse_url($url, PHP_URL_HOST)) : null;
    if ($ip === '') return [['reason'=>'no_answer'], ''];
    $checked[] = $ip === null ? null : cameraTestUrl($url, $ip);
  }
  if (in_array(null, $checked, true)) return [['reason'=>'address'], ''];

  $input = json_encode(['step'=>$step, 'urls'=>$checked, 'username'=>$_POST['username'] ?? '', 'password'=>$_POST['password'] ?? '']);
  if ($input === false) return [['reason'=>'login'], ''];  // not text, so not a login either
  // open takes 20 seconds at most. hold does too until every stream has
  // started, and keeps them for 10 more.
  $ran = cameraTestRun([ZM_PATH_BIN.'/zmc', '--test'], $input, $step == 'hold' ? 32 : 25, 'cameraTestWaiting');
  $parts = explode("\n", $ran['output'], 2);
  $reply = $ran['ok'] ? json_decode($parts[0], true) : null;
  if (!is_array($reply) or !isset($reply['reason'])) return [['reason'=>'failed'], ''];
  return [$reply, $parts[1] ?? ''];
}

function cameraTestOpen(string $url): array {
  list($reply, $picture) = cameraTestZmc('open', [$url]);
  if (isset($reply['jpeg_bytes'])) {
    unset($reply['jpeg_bytes']);
    $reply['picture'] = $picture === '' ? '' : 'data:image/jpeg;base64,'.base64_encode($picture);
  }
  return $reply;
}

// Asks for the ONVIF streams on each port until one answers as a camera
function cameraTestOnvif(string $ip, array $ports, float $end, int $source): array {
  $input = ['username'=>$_POST['username'] ?? '', 'password'=>$_POST['password'] ?? ''];
  if ($source) $input['source'] = $source;
  $address = strpos($ip, ':') !== false ? '['.$ip.']' : $ip;
  foreach ($ports as $port) {
    $left = $end - microtime(true);
    if ($left <= 1) break;
    // It lists what it has when its time is up, a little before it is ended
    $json = json_encode($input + ['seconds'=>round($left - 1, 1)]);
    if ($json === false) break;
    $ran = cameraTestRun([ZM_PATH_BIN.'/zmonvif-probe.pl', 'streams', "http://$address:$port/onvif/device_service"],
      $json, $left, 'cameraTestWaiting');
    $reply = $ran['ok'] ? json_decode($ran['output'], true) : null;
    if (is_array($reply) and in_array($reply['reason'] ?? null, ['', 'login'], true)) return $reply;
  }
  return ['reason'=>'none', 'manufacturer'=>'', 'sources'=>0, 'streams'=>[]];
}

function cameraTestFind(string $host, int $port, string $pasted, int $wanted): array {
  $end = microtime(true) + 10;
  $result = ['reason'=>'', 'onvif'=>'none', 'there'=>false, 'sources'=>0, 'links'=>[]];
  $ip = cameraTestResolve($host);
  if ($ip === '') return ['reason'=>'no_answer'] + $result;
  if ($ip === null or ($pasted !== '' and cameraTestUrl($pasted, $ip) === null)) return ['reason'=>'address'] + $result;

  // Where cameras have their web page and ONVIF. Any other port that was typed
  // may be for either, so it is used for video as well.
  $webPorts = [80, 8000, 8080, 8899, 2020];
  $videoPort = in_array($port, [443, ...$webPorts]) ? 0 : $port;
  $videoHost = (strpos($host, ':') !== false ? '['.trim($host, '[]').']' : $host).($videoPort ? ':'.$videoPort : '');
  if ($port) $webPorts = array_values(array_unique([$port, ...$webPorts]));
  $pastedPort = (int)parse_url($pasted, PHP_URL_PORT);

  $open = cameraTestOpenPorts($ip, array_values(array_unique([...$webPorts, $videoPort ?: 554, $pastedPort ?: 554])));
  $result['there'] = $open !== null;
  if ($open === null) return ['reason'=>'no_answer'] + $result;

  $add = function($link) use (&$result) {
    if ($link['url'] !== '' and !in_array($link['url'], array_column($result['links'], 'url'), true)) $result['links'][] = $link;
  };
  $source = null;
  if ($pasted !== '') {
    $form = cameraTestPastedBrand($pasted);
    $result['links'][] = ['url'=>$pasted, 'source'=>$form[1] ?? null, 'name'=>'', 'width'=>0, 'height'=>0, 'from'=>'pasted', 'brand'=>$form[0] ?? ''];
    if ($form) {
      // Its twin has the same form, so there is nothing to ask the camera
      $pastedHost = parse_url($pasted, PHP_URL_HOST).($pastedPort ? ':'.$pastedPort : '');
      foreach (cameraTestBrandLinks($pastedHost, '', $form[1]) as $link) {
        if ($link['brand'] == $form[0]) $add($link);
      }
      return $result;
    }
  }

  $onvif = cameraTestOnvif($ip, array_values(array_intersect($webPorts, $open)), $end, $wanted);
  $result['onvif'] = $onvif['reason'] === '' ? 'ok' : $onvif['reason'];
  $result['sources'] = (int)($onvif['sources'] ?? 0);
  $links = [];
  foreach ($onvif['streams'] as $stream) {
    $links[] = [
      'url' => cameraTestTypedHost((string)$stream['url'], $host),
      'source' => isset($stream['source']) ? (int)$stream['source'] : null,
      'name' => (string)$stream['name'],
      'width' => (int)$stream['width'],
      'height' => (int)$stream['height'],
      'from' => 'onvif',
      'brand' => '',
    ];
  }

  if ($pasted !== '') {
    // Only links that are known to show what the pasted one shows
    $path = function($url) { return preg_replace('#^[a-z]+://[^/?\#]*#i', '', $url); };
    foreach ($links as $link) {
      if ($path($link['url']) === $path($pasted)) $source = $link['source'];
    }
    if ($source === null and $result['sources'] == 1) $source = 1;
    $result['links'][0]['source'] = $source;
    foreach ($links as $link) {
      if ($link['source'] === $source and $path($link['url']) !== $path($pasted)) $add($link);
    }
    return $result;
  }

  array_map($add, $links);
  // With several sources the usual links are left out: their channel numbers
  // may not be in the order of the sources, and the wrong camera would be added.
  if ($result['sources'] <= 1) {
    // On the port the camera says, if it did
    if ($links and preg_match('#^[a-z]+://([^/?\#]+)#i', $links[0]['url'], $matches)) $videoHost = $matches[1];
    $usual = $onvif['manufacturer'] !== '' ? cameraTestBrandLinks($videoHost, $onvif['manufacturer'], 1) : [];
    if (!$usual and !$links) $usual = cameraTestBrandLinks($videoHost, '', 1);
    array_map($add, $usual);
  }
  return $result;
}

switch ($_POST['step'] ?? '') {
case 'find':
  $response = cameraTestFind($_POST['host'] ?? '', (int)($_POST['port'] ?? 0), $_POST['url'] ?? '',
    (int)($_POST['source'] ?? 0));
  break;
case 'open':
  $response = cameraTestOpen($_POST['url'] ?? '');
  break;
case 'hold':
  $urls = $_POST['urls'] ?? null;
  if (!is_array($urls) or !$urls or count($urls) > 2) ajaxError('Invalid urls', HTTP_STATUS_BAD_REQUEST);
  $response = cameraTestZmc('hold', array_values($urls))[0];
  break;
default:
  ajaxError('Unknown step', HTTP_STATUS_BAD_REQUEST);
}
$response = ['result'=>'Ok'] + $response;
echo jsonEncode($response);
