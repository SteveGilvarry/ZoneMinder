<?php
//
// ZoneMinder add camera functions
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
// For web/ajax/add_camera.php and the page that uses it.

require_once('includes/camera_test.php');

// The cameras in what zmonvif-probe.pl probe printed, one a line:
//   http://10.0.0.5/onvif/device_service, 1.2, (hardware='X1', name='Brand%20X1')
// Returns [{address, name}] in order of address. A camera answers for each
// version of the protocol, and is listed once.
function addCameraFound(array $lines): array {
  $cameras = [];
  foreach ($lines as $line) {
    if (!preg_match('|^(https?://\S+), [\d.]+, \((.*)\)$|D', rtrim($line), $matches)) continue;
    $host = parse_url($matches[1], PHP_URL_HOST);
    if (!$host) continue;
    $port = parse_url($matches[1], PHP_URL_PORT);
    if ($port and !in_array($port, CAMERA_TEST_WEB_PORTS)) $host .= ':'.$port;

    $scopes = ['name'=>'', 'hardware'=>''];
    preg_match_all("/(name|hardware)='([^']*)'/", $matches[2], $pairs, PREG_SET_ORDER);
    foreach ($pairs as $pair) $scopes[$pair[1]] = trim(mb_convert_encoding(rawurldecode($pair[2]), 'UTF-8', 'UTF-8'));
    $name = $scopes['name'];
    if ($scopes['hardware'] !== '' and stripos($name, $scopes['hardware']) === false) $name = trim($name.' '.$scopes['hardware']);
    if (empty($cameras[$host]['name'])) $cameras[$host] = ['address'=>$host, 'name'=>$name];
  }
  uksort($cameras, 'strnatcasecmp');
  return array_values($cameras);
}

// The bytes of shared memory zmc needs for a monitor with the default number
// of buffers. As Monitor::connect() in src/zm_monitor.cpp: each buffer has room
// for a picture and one for analysis, of 4 bytes a pixel in lines of a multiple
// of 32. The last part is for everything else, which is far less.
function addCameraMemory(int $width, int $height): int {
  return 3 * 2 * (int)ceil($width * 4 / 32) * 32 * $height + 1048576;
}

// What the page sends, as the newMonitor that includes/actions/monitor.php
// saves. Null if something is wrong with it, which the page never sends.
function addCameraMonitor(array $post): ?array {
  $monitor = addCameraValues($post);
  if (!isset($monitor['Name']) or $monitor['Path'] === '' or $monitor['Recording'] !== ($post['recording'] ?? '')) return null;
  if (($post['motion'] ?? '') !== '' and $post['motion'] !== $post['record'] and $monitor['SecondPath'] === '') return null;
  return $monitor;
}

// The same for the full form, which can take over a camera before it has been
// tested. What is missing or wrong is left out.
function addCameraValues(array $post): array {
  $text = function($name) use ($post) { return is_string($post[$name] ?? null) ? $post[$name] : ''; };
  // Any address will do for this: it checks the form, not where it leads
  $link = function($name) use ($text) { return cameraTestUrl($text($name), '192.0.2.1') === null ? '' : $text($name); };
  $record = $link('record');
  $motion = $link('motion') === $record ? '' : $link('motion');

  $monitor = [
    'Name' => trim($text('name')),
    'Type' => 'Ffmpeg',
    // Before the login, or one in the link would win over the one typed
    'Path' => $record,
    'SecondPath' => $motion,
    'User' => $text('username'),
    'Pass' => $text('password'),
    // Cameras sign their own certificates. FFmpeg refuses those since version 9
    'Options' => preg_match('#^(rtsps|https):#im', $record."\n".$motion) ? 'tls_verify=0' : '',
    'Method' => 'rtpRtsp',
    'AutoResolution' => 1,
    'ServerId' => 'auto',
    'ManufacturerId' => '',
    'ModelId' => '',
    'Capturing' => 'Always',
    // Also when nothing is recorded, or only motion, so that motion is marked
    'Analysing' => 'Always',
    'AnalysisSource' => $motion !== '' ? 'Secondary' : 'Primary',
    'AnalysisFPSLimit' => 2,
    'Recording' => in_array($text('recording'), ['Always', 'OnMotion', 'None'], true) ? $text('recording') : 'Always',
    // With key frames only and no second stream, motion detection would miss
    // most of what changes
    'Decoding' => $motion !== '' ? 'KeyFrames+Ondemand' : 'Always',
    'SectionLengthWarn' => 1,
    'Go2RTCDisableBackChannel' => 1,
  ];
  if ($monitor['Name'] === '') unset($monitor['Name']);
  // zmc needs room for the pictures from one key frame to the next. 121 is the
  // default. The limit is for a camera that said something odd.
  $buffers = min(2 * (int)$text('gap'), 2000);
  if ($buffers > 121) $monitor['MaxImageBufferCount'] = $buffers;
  return $monitor;
}

// The links of the monitors there are, so that the page can say which cameras
// have been added: [{id, name, links}]. Without the logins some have in them.
function addCameraLinks(): array {
  $cameras = [];
  foreach (ZM\Monitor::find(['Deleted'=>0]) as $monitor) {
    $links = [(string)$monitor->Path(), (string)$monitor->SecondPath()];
    if ($monitor->Type() == 'Remote') $links = ['http://'.$monitor->Host().$monitor->Path()];
    foreach ($links as &$link) {
      if (count(extract_auth_values_from_url($link, $end)) == 2) {
        $link = substr($link, 0, strpos($link, '://') + 3).substr($link, $end + 1);
      }
    }
    unset($link);
    $links = array_values(array_filter($links, function($link) { return strpos($link, '://') !== false; }));
    if ($links) $cameras[] = ['id'=>(int)$monitor->Id(), 'name'=>(string)$monitor->Name(), 'links'=>$links];
  }
  return $cameras;
}
