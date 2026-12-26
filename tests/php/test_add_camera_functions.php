<?php
// Tests for web/includes/add_camera.php: reading the cameras that answered on
// the network, and turning what the Add camera page sends into a monitor.
//
// Run: php tests/php/test_add_camera_functions.php

namespace ZM {
  function Debug($m) {}
  function Warning($m) {}
  class Monitor {
    public static $all = array();
    private $row;
    function __construct($row) { $this->row = $row; }
    static function find($parameters) { return self::$all; }
    function __call($name, $arguments) { return $this->row[$name] ?? ''; }
  }
}

namespace {
set_include_path(__DIR__.'/../../web');
$source = file_get_contents(__DIR__.'/../../web/includes/functions.php');
if (!preg_match('/^function extract_auth_values_from_url\(.*?^}/ms', $source, $matches)) exit("no extract_auth_values_from_url\n");
eval($matches[0]);
require __DIR__.'/../../web/includes/add_camera.php';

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

// Cameras that answered
$line = function($address, $soap, $scopes) { return "http://$address/onvif/device_service, $soap, ($scopes)"; };
check('named, in order of address, each once', addCameraFound([
  $line('192.168.1.20:8000', '1.1', "type='video_encoder', hardware='DS-2CD2143', name='HIKVISION%20DS-2CD2143'"),
  $line('192.168.1.9', '1.1', "hardware='RLC-810A', name='Reolink'"),
  $line('192.168.1.9', '1.2', "hardware='RLC-810A', name='Reolink'"),
  'Unable to find IPv4 address from xaddr http://[fe80::1]/onvif/device_service',
  $line('192.168.1.30', '1.2', "location='country/china'"),
]), [
  ['address'=>'192.168.1.9', 'name'=>'Reolink RLC-810A'],
  ['address'=>'192.168.1.20', 'name'=>'HIKVISION DS-2CD2143'],
  ['address'=>'192.168.1.30', 'name'=>''],
]);
check('a port that is not where cameras are looked for is kept', addCameraFound([$line('10.0.0.5:10080', '1.2', '')]),
  [['address'=>'10.0.0.5:10080', 'name'=>'']]);
check('a name that is not UTF-8', addCameraFound([$line('10.0.0.5', '1.2', "name='Caf%E9'")]), [['address'=>'10.0.0.5', 'name'=>'Caf?']]);
check('nothing', addCameraFound([]), []);

// Shared memory: 3 pictures and 3 for analysis, 4 bytes a pixel
check('memory for 3840 x 2160', addCameraMemory(3840, 2160), 6 * 3840 * 4 * 2160 + 1048576);
check('memory for a width that is not a multiple of 8', addCameraMemory(1, 1), 6 * 32 + 1048576);

// The monitor
$post = ['name'=>'Front door', 'recording'=>'OnMotion', 'record'=>'rtsp://10.0.0.5/main', 'motion'=>'rtsp://10.0.0.5/sub',
  'username'=>'admin', 'password'=>'p@s"s/#', 'width'=>'3840', 'height'=>'2160', 'gap'=>'40'];
$two = [
  'Name'=>'Front door',
  'Type'=>'Ffmpeg',
  'Path'=>'rtsp://10.0.0.5/main',
  'SecondPath'=>'rtsp://10.0.0.5/sub',
  'User'=>'admin',
  'Pass'=>'p@s"s/#',
  'Options'=>'',
  'Method'=>'rtpRtsp',
  'AutoResolution'=>1,
  'ServerId'=>'auto',
  'ManufacturerId'=>'',
  'ModelId'=>'',
  'Capturing'=>'Always',
  'Analysing'=>'Always',
  'AnalysisSource'=>'Secondary',
  'AnalysisFPSLimit'=>2,
  'Recording'=>'OnMotion',
  'Decoding'=>'KeyFrames+Ondemand',
  'SectionLengthWarn'=>1,
  'Go2RTCDisableBackChannel'=>1,
];
check('two streams', addCameraMonitor($post), $two);
$one = ['SecondPath'=>'', 'AnalysisSource'=>'Primary', 'Decoding'=>'Always'] + $two;
$same = function($got, $expected) { ksort($got); ksort($expected); return $got === $expected; };
check('one stream', $same(addCameraMonitor(['motion'=>''] + $post), $one), true);
check('the same stream twice is one', $same(addCameraMonitor(['motion'=>$post['record']] + $post), $one), true);
check('path before the login', array_search('Path', array_keys($two)) < array_search('User', array_keys($two)), true);
check('more buffers for key frames far apart', addCameraMonitor(['gap'=>'150'] + $post)['MaxImageBufferCount'], 300);
check('the default when they are close', isset(addCameraMonitor(['gap'=>'60'] + $post)['MaxImageBufferCount']), false);
check('but not without end', addCameraMonitor(['gap'=>'99999'] + $post)['MaxImageBufferCount'], 2000);
foreach (['rtsps://10.0.0.5/main', 'HTTPS://10.0.0.5/main'] as $url) {
  check("the camera's own certificate, $url", addCameraMonitor(['record'=>$url] + $post)['Options'], 'tls_verify=0');
}
check('and for the second one', addCameraMonitor(['motion'=>'https://10.0.0.5/sub'] + $post)['Options'], 'tls_verify=0');
check('a name is trimmed', addCameraMonitor(['name'=>" Front door\n"] + $post)['Name'], 'Front door');
check('no name', addCameraMonitor(['name'=>' '] + $post), null);
foreach (['', 'file:///etc/passwd', 'rtsp://a:b@10.0.0.5/main', '/dev/video0', 'rtsp://'] as $url) {
  check('refused link: '.$url, addCameraMonitor(['record'=>$url] + $post), null);
  if ($url) check('refused second link: '.$url, addCameraMonitor(['motion'=>$url] + $post), null);
}
// The full form takes over what there is, tested or not
$values = addCameraValues(['name'=>'', 'record'=>'rtsp://10.0.0.5/', 'motion'=>''] + $post);
check('no name leaves the one the form suggests', array_key_exists('Name', $values), false);
check('an address by itself', [$values['Path'], $values['SecondPath'], $values['User'], $values['AutoResolution']], ['rtsp://10.0.0.5/', '', 'admin', 1]);
check('nothing typed', addCameraValues([])['Path'], '');
check('a link that is not one', addCameraValues(['record'=>'file:///etc/passwd', 'motion'=>['a'], 'recording'=>'x'] + $post)['Path'], '');
check('refused recording mode', addCameraMonitor(['recording'=>'Sometimes'] + $post), null);

// What is already added
ZM\Monitor::$all = [
  new ZM\Monitor(['Id'=>1, 'Name'=>'Garage', 'Type'=>'Ffmpeg', 'Path'=>'rtsp://u:p%2Fw@10.0.0.6:554/a?b=1', 'SecondPath'=>'rtsp://u:p@10.0.0.6/b']),
  new ZM\Monitor(['Id'=>2, 'Name'=>'Shed', 'Type'=>'Remote', 'Host'=>'me:pw@10.0.0.7', 'Path'=>'/video.mjpg']),
  new ZM\Monitor(['Id'=>3, 'Name'=>'Usb', 'Type'=>'Local', 'Path'=>'']),
];
check('links without their login', addCameraLinks(), [
  ['id'=>1, 'name'=>'Garage', 'links'=>['rtsp://10.0.0.6:554/a?b=1', 'rtsp://10.0.0.6/b']],
  ['id'=>2, 'name'=>'Shed', 'links'=>['http://10.0.0.7/video.mjpg']],
]);

echo "$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
}
