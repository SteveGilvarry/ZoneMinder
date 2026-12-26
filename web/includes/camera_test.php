<?php
//
// ZoneMinder camera test functions
//
// This program is free software; you can redistribute it and/or
// modify it under the terms of the GNU General Public License
// as published by the Free Software Foundation; either version 2
// of the License, or (at your option) any later version.
//
// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with this program; if not, write to the Free Software
// Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
//
// For web/ajax/camera_test.php, which tests a camera before it is added.
//
// The person testing gives any address they like, and the server connects to
// it. So a name is looked up once, the address it gives is checked, and every
// connection is made to that address.

// The usual links of each brand, main stream then small. {c} is the channel,
// {cc} the channel with two digits. A brand with two forms has two entries.
// Port 0 is the default. Names are what the camera gives as its manufacturer.
// Hikvision stays first: when the brand is not known they are tried in this
// order, and its cameras answer any path at all with their main stream.
const CAMERA_TEST_BRANDS = [
  'hikvision' => ['names'=>['hikvision'], 'port'=>0,
    'paths'=>['/Streaming/Channels/{c}01', '/Streaming/Channels/{c}02']],
  'dahua' => ['names'=>['dahua', 'amcrest'], 'port'=>0,
    'paths'=>['/cam/realmonitor?channel={c}&subtype=0', '/cam/realmonitor?channel={c}&subtype=1']],
  'reolink' => ['names'=>['reolink'], 'port'=>0,
    'paths'=>['/Preview_{cc}_main', '/Preview_{cc}_sub']],
  'reolink-old' => ['names'=>['reolink'], 'port'=>0,
    'paths'=>['/h264Preview_{cc}_main', '/h264Preview_{cc}_sub']],
  'tp-link' => ['names'=>['tp-link', 'tapo'], 'port'=>0,
    'paths'=>['/stream1', '/stream2']],
  'axis' => ['names'=>['axis'], 'port'=>0,
    'paths'=>['/axis-media/media.amp', '/axis-media/media.amp?resolution=640x360']],
  'uniview' => ['names'=>['uniview', 'unv'], 'port'=>0,
    'paths'=>['/media/video1', '/media/video2']],
  'foscam' => ['names'=>['foscam'], 'port'=>88,
    'paths'=>['/videoMain', '/videoSub']],
  'foscam-554' => ['names'=>['foscam'], 'port'=>0,
    'paths'=>['/videoMain', '/videoSub']],
];

// Where cameras have their web page and ONVIF
const CAMERA_TEST_WEB_PORTS = [80, 8000, 8080, 8899, 2020];

// The one address to use for a host name or address. '' when the name is not
// known, and null when it is not somewhere a camera can be: this machine, a
// multicast group, or where a cloud provider keeps a machine's credentials.
function cameraTestResolve(string $host): ?string {
  if (preg_match('/^\[(.*)\]$/D', $host, $matches)) $host = $matches[1];
  if (!filter_var($host, FILTER_VALIDATE_IP)) {
    if (!preg_match('/^[a-z0-9_]([a-z0-9._-]*[a-z0-9_.])?$/Di', $host)) return null;
    $addresses = @gethostbynamel($host);
    if ($addresses) {
      $host = $addresses[0];
    } else {
      $records = @dns_get_record($host, DNS_AAAA);
      if (!$records) return '';
      $host = $records[0]['ipv6'];
    }
  }

  // Compared as bytes, because one address can be written in many ways
  $bytes = inet_pton($host);
  if ($bytes === false) return null;
  if (strlen($bytes) == 16) {
    $start = substr($bytes, 0, 12);
    // An IPv4 address written as IPv6. This includes :: and ::1.
    if ($start === str_repeat("\0", 10)."\xFF\xFF" or $start === str_repeat("\0", 12)) $bytes = substr($bytes, 12);
  }
  $first = ord($bytes[0]);
  if (strlen($bytes) == 4 ? ($first == 0 or $first == 127 or $first >= 224) : $first == 0xFF) return null;
  foreach (['169.254.169.254', '100.100.100.200', 'fd00:ec2::254'] as $metadata) {
    if ($bytes === inet_pton($metadata)) return null;
  }
  return inet_ntop($bytes);
}

// $url with its host replaced, or null if it is not an address zmc --test
// opens. A login in it is refused, because it would end up in a log.
function cameraTestUrl(string $url, string $ip): ?string {
  if (preg_match('/[\x00-\x20\x7F\\\\]/', $url)) return null;
  $parts = parse_url($url);
  if (!$parts or empty($parts['host']) or isset($parts['user']) or isset($parts['pass'])) return null;
  $scheme = strtolower($parts['scheme'] ?? '');
  if (!in_array($scheme, ['rtsp', 'rtsps', 'http', 'https'], true)) return null;
  return $scheme.'://'.(strpos($ip, ':') !== false ? '['.$ip.']' : $ip)
    .(isset($parts['port']) ? ':'.$parts['port'] : '')
    .($parts['path'] ?? '')
    .(isset($parts['query']) ? '?'.$parts['query'] : '')
    .(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');
}

// A link the camera gave, at the host that was typed. Behind a router a camera
// gives the address it has there, and the login must go nowhere else.
// '' if it is not a video address.
function cameraTestTypedHost(string $url, string $host): string {
  $url = preg_replace('#^([a-z]+://)[^/?\#]*@#i', '$1', $url);
  return cameraTestUrl($url, trim($host, '[]')) ?? '';
}

// The usual links for a brand, or for every brand when $manufacturer is ''.
// $host may have a port. Links of one brand are together, main stream first.
function cameraTestBrandLinks(string $host, string $manufacturer, int $channel): array {
  $hasPort = (bool)preg_match('/^(\[.*\]|[^:]*):\d+$/D', $host);
  $links = [];
  foreach (CAMERA_TEST_BRANDS as $brand => $usual) {
    if ($manufacturer !== '') {
      $match = array_filter($usual['names'], function($name) use ($manufacturer) { return stripos($manufacturer, $name) !== false; });
      if (!$match) continue;
    }
    // The two entries differ only in the port
    if ($hasPort and $brand == 'foscam-554') continue;
    foreach ($usual['paths'] as $path) {
      $links[] = [
        'url' => 'rtsp://'.$host.($usual['port'] && !$hasPort ? ':'.$usual['port'] : '')
          .strtr($path, ['{cc}'=>sprintf('%02d', $channel), '{c}'=>$channel]),
        'source' => $channel,
        'name' => '',
        'width' => 0,
        'height' => 0,
        'from' => 'brand',
        'brand' => $brand,
      ];
    }
  }
  return $links;
}

// Which entry of CAMERA_TEST_BRANDS a link has the form of, and its channel.
// Null if none.
function cameraTestPastedBrand(string $url): ?array {
  $parts = parse_url($url);
  $path = ($parts['path'] ?? '').(isset($parts['query']) ? '?'.$parts['query'] : '');
  foreach (CAMERA_TEST_BRANDS as $brand => $usual) {
    foreach ($usual['paths'] as $form) {
      $pattern = strtr(preg_quote($form, '#'), ['\{cc\}'=>'(\d\d)', '\{c\}'=>'(\d+)']);
      // A path may have a query added. A form with a query of its own is whole.
      if (preg_match('#^'.$pattern.'(?:[?&].*)?$#Di', $path, $matches)) return [$brand, (int)($matches[1] ?? 1)];
    }
  }
  return null;
}

// Which of the ports are open, or null when nothing at the address answers at
// all. A refused connection is an answer: something is there.
function cameraTestOpenPorts(string $ip, array $ports, float $seconds = 2): ?array {
  $address = strpos($ip, ':') !== false ? '['.$ip.']' : $ip;
  $waiting = [];
  foreach ($ports as $port) {
    $socket = @stream_socket_client('tcp://'.$address.':'.$port, $errno, $errstr, $seconds,
      STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
    if ($socket) $waiting[$port] = $socket;
  }
  $open = [];
  $refused = count($waiting) < count($ports);
  $end = microtime(true) + $seconds;
  while ($waiting and ($left = $end - microtime(true)) > 0) {
    $read = null;
    $write = $except = $waiting;
    if (!@stream_select($read, $write, $except, 0, (int)min($left * 1000000, 200000))) continue;
    foreach ($write + $except as $port => $socket) {
      if (stream_socket_get_name($socket, true) !== false) {
        $open[] = $port;
      } else {
        $refused = true;
      }
      fclose($socket);
      unset($waiting[$port]);
    }
  }
  array_map('fclose', $waiting);
  if (!$open and !$refused) return null;
  return array_values(array_intersect($ports, $open));
}

// Runs a program, gives it $input and returns what it printed. $tick is called
// several times a second while it runs, and ends it by returning false.
// $input holds a login, so it is never logged, and neither is the output.
function cameraTestRun(array $command, string $input, float $seconds, ?callable $tick = null): array {
  $failed = ['ok'=>false, 'output'=>''];
  $process = @proc_open($command, [0=>['pipe', 'r'], 1=>['pipe', 'w'], 2=>['file', '/dev/null', 'w']], $pipes);
  if (!$process) {
    ZM\Warning('Camera test: unable to run '.$command[0]);
    return $failed;
  }
  @fwrite($pipes[0], $input);
  fclose($pipes[0]);
  stream_set_blocking($pipes[1], false);

  $output = '';
  $stopped = '';
  $end = microtime(true) + $seconds;
  while (!feof($pipes[1])) {
    $read = [$pipes[1]];
    $write = $except = null;
    if (@stream_select($read, $write, $except, 0, 200000)) $output .= stream_get_contents($pipes[1]);
    if (microtime(true) >= $end) $stopped = 'it took longer than '.$seconds.' seconds';
    if (!$stopped and $tick and !$tick()) $stopped = 'the request was stopped';
    if ($stopped) break;
  }
  if ($stopped) proc_terminate($process, 9);
  fclose($pipes[1]);
  $status = proc_close($process);
  if ($stopped) {
    ZM\Debug('Camera test: ended '.$command[0].', '.$stopped);
    return $failed;
  }
  if ($status != 0) {
    ZM\Warning('Camera test: '.$command[0].' exited with '.$status);
    return $failed;
  }
  return ['ok'=>true, 'output'=>$output];
}
