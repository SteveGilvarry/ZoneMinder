<?php
// The monitors there are, so that the page can say what has been added, and
// the texts that add_camera.js fills in. {this} is replaced by a value.
$addCameraTexts = array();
foreach (array(
  'AddCameraAddressHelp', 'AddCameraAddressMissing', 'AddCameraAddressWrong', 'AddCameraLoginHelp', 'AddCameraLoginKept', 'AddCameraLoginWrong',
  'AddCameraCheck', 'AddCameraCheckAgain', 'AddCameraShow', 'AddCameraHide', 'AddCameraNoAnswer', 'AddCameraNoVideo', 'AddCameraNoLink',
  'AddCameraUsername', 'AddCameraNoUsername', 'AddCameraLoggedIn', 'AddCameraWait', 'AddCameraSlow', 'AddCameraSave', 'AddCameraSaving', 'AddCameraSaveAnyway',
  'AddCameraDuplicate', 'AddCameraNameMissing', 'AddCameraDefaultName', 'AddCameraAlwaysHelp', 'AddCameraOnMotionHelp', 'AddCameraNeverHelp',
  'AddCameraSearching', 'AddCameraFound', 'AddCameraNoneFound', 'AddCameraNotListed', 'AddCameraNoneFoundHelp', 'AddCameraUnnamed', 'AddCameraShowAll',
  'AddCameraUse', 'AddCameraUseAgain', 'AddCameraAddedAs', 'AddCameraRecords', 'AddCameraRecordsSmall', 'AddCameraLooksTwo', 'AddCameraLooksOnly',
  'AddCameraLooksView', 'AddCameraLooksHold', 'AddCameraLooksTime', 'AddCameraLooksPicked', 'AddCameraLooksSmall', 'AddCameraStreamFacts', 'AddCameraStreamFailed',
  'AddCameraStreamOdd', 'AddCameraStreamPicked', 'AddCameraStreamMost', 'AddCameraPickTesting', 'AddCameraPickHold', 'AddCameraPickView',
  'AddCameraSeveral', 'AddCameraMissing', 'AddCameraNoPicture', 'AddCameraChannel', 'AddCameraNotAdded', 'AddCameraNoMemory', 'AddCameraAdded', 'AddCameraAddedAlways',
  'AddCameraAddedOnMotion', 'AddCameraAddedNever', 'AddCameraOtherNoPicture', 'AddCameraOtherUnsupported', 'AddCameraOtherError', 'AddCameraOtherFailed',
  'AddCameraExpired', 'AddCameraStopped', 'AddCameraWorks',
) as $key) $addCameraTexts[substr($key, 9)] = translate($key);
?>
const addCameraTexts = <?php echo json_encode($addCameraTexts, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
const addedCameras = <?php echo json_encode(addCameraLinks(), JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
