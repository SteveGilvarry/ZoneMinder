<?php
//
// For the simple Options pages. POST requests with step:
//
//   count       How many recordings an age limit of days deletes now.
//   test_email  Sends an email with the saved options to the address that the
//               emails go to, so not to any address a request could name.

require_once('includes/option_rules.php');

if (($_SERVER['REQUEST_METHOD'] ?? '') != 'POST') ajaxError('Options need a POST request', HTTP_STATUS_BAD_REQUEST);

// index.php leaves requests out of its CSRF check
if (ZM_ENABLE_CSRF_MAGIC) {
  require_once('includes/csrf/csrf-magic.php');
  if (!csrf_check(false)) ajaxError('The page has expired. Reload it and try again', HTTP_STATUS_FORBIDDEN);
}
if (!canEdit('System')) ajaxError('You do not have permission to change the options', HTTP_STATUS_FORBIDDEN);

switch ($_POST['step'] ?? '') {
case 'count':
  $days = $_POST['days'] ?? '';
  if (!is_string($days) or !ctype_digit($days) or !$days or $days > 3650) ajaxError('Invalid days', HTTP_STATUS_BAD_REQUEST);
  ajaxResponse(['count'=>ageRuleCount((int)$days)]);
  break;

case 'test_email':
  $to = emailRule((bool)ZM_OPT_EMAIL)['to'];
  if (!ZM_OPT_EMAIL or !$to) ajaxError('Emails are not set up', HTTP_STATUS_BAD_REQUEST);
  // The mail server can take a minute to answer, and other requests of this session wait for it
  if (session_status() == PHP_SESSION_ACTIVE) session_write_close();
  set_time_limit(150);
  exec(escapeshellarg(ZM_PATH_BIN.'/zmfilter.pl').' '.escapeshellarg('--test_email='.$to).' 2>&1', $output, $status);
  if ($status) ZM\Warning('The test email was not sent: '.implode(' ', $output));
  ajaxResponse(['sent'=>$status == 0]);
  break;

default:
  ajaxError('Unknown step', HTTP_STATUS_BAD_REQUEST);
}
