<?php
//
// For the Add camera page, next to camera_test.php, which tests the camera.
// POST requests with step:
//
//   search  Lists the cameras that answer on the network, [{address, name}].
//           It only asks who is there. No login is tried on any of them.
//   save    Adds the camera as a monitor: name, recording, record and motion
//           (links, motion is '' when there is one), username, password, width,
//           height and gap (what the test measured). Gives the id it got.
//
// Every reply has a reason, '' when it worked: failed, memory or save.
//
// The login must not reach a log. ajaxError() logs a backtrace with the
// arguments of every function in it, so it is only called from this level.

require_once('includes/camera_request.php');
require_once('includes/add_camera.php');

switch ($_POST['step'] ?? '') {
case 'search':
  set_time_limit(60);
  $ran = cameraTestRun([ZM_PATH_BIN.'/zmonvif-probe.pl', 'probe', '1.1,1.2'], '', 30);
  ajaxResponse(['reason'=>$ran['ok'] ? '' : 'failed', 'cameras'=>addCameraFound(explode("\n", $ran['output']))]);
  break;

case 'save':
  $newMonitor = addCameraMonitor($_POST);
  if (!$newMonitor) ajaxError('This is not a camera that was tested', HTTP_STATUS_BAD_REQUEST);

  // zmc would only say so in its log, and restart without end. With several
  // servers it may be another one that has to have the room.
  $need = addCameraMemory((int)($_POST['width'] ?? 0), (int)($_POST['height'] ?? 0));
  $free = count($Servers) < 2 ? @disk_free_space(ZM_PATH_MAP) : false;
  if ($free !== false and $free < $need) ajaxResponse(['reason'=>'memory', 'need'=>$need, 'free'=>(int)$free]);

  // What the full form does, so that a camera is the same whichever way it was
  // added. Nothing of this request but the monitor is for it to see.
  $_REQUEST = ['newMonitor'=>$newMonitor + ['WebColour'=>random_colour()]];
  $action = 'save';
  $mid = 0;
  $monitor = null;
  require 'includes/actions/monitor.php';

  // It writes for a page
  $message = trim(html_entity_decode(strip_tags(str_replace(['<br/>', '</br>'], "\n", (string)$error_message))));
  if (!$monitor or !$monitor->Id()) ajaxResponse(['reason'=>'save', 'message'=>$message]);
  ajaxResponse(['reason'=>'', 'id'=>(int)$monitor->Id(), 'name'=>$monitor->Name(), 'message'=>$message]);
  break;

default:
  ajaxError('Unknown step', HTTP_STATUS_BAD_REQUEST);
}
