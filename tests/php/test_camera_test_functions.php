<?php
// Tests for web/includes/camera_test.php, which finds and opens the streams of
// a camera that has not been added: which addresses may be opened, the links
// each brand uses, and running the programs that open them.
//
// Run: php tests/php/test_camera_test_functions.php

namespace ZM {
  $GLOBALS['logged'] = '';
  function Debug($m) { $GLOBALS['logged'] .= $m."\n"; }
  function Warning($m) { $GLOBALS['logged'] .= $m."\n"; }
}

namespace {
require __DIR__.'/../../web/includes/camera_test.php';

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

// Which addresses
foreach (array('127.0.0.1', '127.1.2.3', '127.1', '2130706433', 'localhost', '0.0.0.0', '0.1.2.3', '::1', '[::1]', '::',
  '::ffff:127.0.0.1', '::ffff:7f00:1', '::127.0.0.1', '169.254.169.254', '::ffff:169.254.169.254', '100.100.100.200', 'fd00:ec2::254',
  '224.0.0.1', '255.255.255.255', 'ff02::1', '', 'a b', 'fe80::1%lo0', '-x', "10.0.0.5\n", 'cam/../x') as $host) {
  check('refused: '.json_encode($host), cameraTestResolve($host), null);
}
foreach (array('192.168.1.20'=>'192.168.1.20', '10.0.0.5'=>'10.0.0.5', '169.254.10.20'=>'169.254.10.20', '[fd12::20]'=>'fd12::20',
  'FD12:0::20'=>'fd12::20', '::ffff:10.0.0.5'=>'10.0.0.5') as $host=>$ip) {
  check('allowed: '.$host, cameraTestResolve($host), $ip);
}

check('a name nobody knows', cameraTestResolve('no-such-host.invalid'), '');

check('the host becomes the checked address', cameraTestUrl('rtsp://cam.lan:8554/a?b=c&d=%20#e', '10.0.0.5'), 'rtsp://10.0.0.5:8554/a?b=c&d=%20#e');
check('an IPv6 address gets brackets', cameraTestUrl('http://cam.lan/a', 'fd12::20'), 'http://[fd12::20]/a');
check('an IPv6 host is replaced whole', cameraTestUrl('rtsp://[fd12::20]:554/a', 'fd12::21'), 'rtsp://[fd12::21]:554/a');
check('no path', cameraTestUrl('RTSPS://cam.lan', '10.0.0.5'), 'rtsps://10.0.0.5');
foreach (array('file:///etc/passwd', 'ftp://cam/a', 'concat:http://cam/a', '/etc/passwd', 'cam.lan/a', '', 'rtsp:///a', 'tcp://cam:1',
  'rtsp://admin:pass@cam/a', 'rtsp://admin@cam/a', "rtsp://cam/a\nb", 'rtsp://cam/a b', 'rtsp://cam\\@evil/a', 'http://cam:99999/a') as $url) {
  check('not opened: '.json_encode($url), cameraTestUrl($url, '10.0.0.5'), null);
}

check('a link the camera gives with its own address', cameraTestTypedHost('rtsp://192.168.0.64:554/x?y=1', 'cam.example'), 'rtsp://cam.example:554/x?y=1');
check('a login in a link the camera gives is dropped', cameraTestTypedHost('rtsp://a:b@192.168.0.64/x', 'cam.example'), 'rtsp://cam.example/x');
check('a link that is not a video address', cameraTestTypedHost('file:///etc/passwd', 'cam.example'), '');

// Usual links
function urls($links) { return array_map(function($link) { return $link['url']; }, $links); }
$links = cameraTestBrandLinks('cam.lan', 'HIKVISION', 2);
check('Hikvision, channel 2', $links, array(
  array('url'=>'rtsp://cam.lan/Streaming/Channels/201', 'source'=>2, 'name'=>'', 'width'=>0, 'height'=>0, 'from'=>'brand', 'brand'=>'hikvision'),
  array('url'=>'rtsp://cam.lan/Streaming/Channels/202', 'source'=>2, 'name'=>'', 'width'=>0, 'height'=>0, 'from'=>'brand', 'brand'=>'hikvision')));
check('the port that was typed', urls(cameraTestBrandLinks('[fd12::20]:8554', 'TP-Link', 1)),
  array('rtsp://[fd12::20]:8554/stream1', 'rtsp://[fd12::20]:8554/stream2'));
check('Hikvision, whose cameras answer any path, is tried first', cameraTestBrandLinks('cam', '', 1)[0]['brand'], 'hikvision');
check('Amcrest is Dahua', urls(cameraTestBrandLinks('cam', 'Amcrest', 1)),
  array('rtsp://cam/cam/realmonitor?channel=1&subtype=0', 'rtsp://cam/cam/realmonitor?channel=1&subtype=1'));
check('Reolink, both forms', urls(cameraTestBrandLinks('cam', 'Reolink', 3)),
  array('rtsp://cam/Preview_03_main', 'rtsp://cam/Preview_03_sub', 'rtsp://cam/h264Preview_03_main', 'rtsp://cam/h264Preview_03_sub'));
check('Foscam, both ports', urls(cameraTestBrandLinks('cam', 'Foscam', 1)),
  array('rtsp://cam:88/videoMain', 'rtsp://cam:88/videoSub', 'rtsp://cam/videoMain', 'rtsp://cam/videoSub'));
check('Foscam, with a port', urls(cameraTestBrandLinks('cam:89', 'Foscam', 1)), array('rtsp://cam:89/videoMain', 'rtsp://cam:89/videoSub'));
check('a brand with no known links', cameraTestBrandLinks('cam', 'Acme', 1), array());
$all = cameraTestBrandLinks('cam', '', 1);
check('no brand: all of them, Hikvision first', array(count($all) >= 16, $all[0]['brand'], $all[2]['brand']), array(true, 'hikvision', 'dahua'));
$groups = array();
foreach ($all as $link) if (end($groups) !== $link['brand']) $groups[] = $link['brand'];
check('each brand together', $groups, array_values(array_unique($groups)));

check('a pasted link of a known form', cameraTestPastedBrand('rtsp://cam/Streaming/Channels/302?x=1'), array('hikvision', 3));
check('letters of either size', cameraTestPastedBrand('rtsp://cam/streaming/channels/102'), array('hikvision', 1));
check('with a query', cameraTestPastedBrand('rtsp://cam:554/cam/realmonitor?channel=2&subtype=1'), array('dahua', 2));
check('with two digits', cameraTestPastedBrand('rtsp://cam/h264Preview_12_sub'), array('reolink-old', 12));
check('a pasted link of no known form', cameraTestPastedBrand('rtsp://cam/live/ch0'), null);

// Ports. Nothing here leaves this machine.
$open = stream_socket_server('tcp://127.0.0.1:0');
$openPort = (int)substr(strrchr(stream_socket_get_name($open, false), ':'), 1);
$closed = stream_socket_server('tcp://127.0.0.1:0');
$closedPort = (int)substr(strrchr(stream_socket_get_name($closed, false), ':'), 1);
fclose($closed);
check('open ports, in the order asked', cameraTestOpenPorts('127.0.0.1', array($closedPort, $openPort)), array($openPort));
check('a refused connection is an answer', cameraTestOpenPorts('127.0.0.1', array($closedPort)), array());

// Running a program
$php = array(PHP_BINARY, '-r');
$input = "quotes ' \" and\nlines \$HOME `id` \\";
$result = cameraTestRun(array_merge($php, array('echo strrev(stream_get_contents(STDIN));')), $input, 10);
check('the input arrives unchanged', $result, array('ok'=>true, 'output'=>strrev($input)));
$result = cameraTestRun(array_merge($php, array('echo str_repeat("\xFF\x00", 500000);')), '', 10);
check('a megabyte of binary output', array($result['ok'], md5($result['output'])), array(true, md5(str_repeat("\xFF\x00", 500000))));
$result = cameraTestRun(array_merge($php, array('echo "partly"; exit(3);')), 'the-Pa55word', 10);
check('a program that fails', $result['ok'], false);
check('is logged, without its input', array(strpos($logged, '3') !== false, strpos($logged, 'the-Pa55word')), array(true, false));
$result = cameraTestRun(array(__DIR__.'/no/such/program'), '', 5);
check('a program that is not there', $result['ok'], false);

$start = microtime(true);
$result = cameraTestRun(array_merge($php, array('sleep(30);')), '', 0.5);
check('it is stopped when time is up', array($result['ok'], microtime(true) - $start < 3), array(false, true));

$ticks = 0;
$pidFile = tempnam(sys_get_temp_dir(), 'zmct');
$start = microtime(true);
$result = cameraTestRun(array_merge($php, array('file_put_contents('.var_export($pidFile, true).', getmypid()); sleep(30);')), '', 20,
  function() use (&$ticks) { return ++$ticks < 5; });
check('it is stopped when the caller says so', array($result['ok'], $ticks, microtime(true) - $start < 5), array(false, 5, true));
$pid = (int)file_get_contents($pidFile);
unlink($pidFile);
check('and it is gone', $pid ? trim((string)shell_exec("ps -p $pid -o pid= -o stat= | grep -v Z")) : 'did not start', '');

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
}
