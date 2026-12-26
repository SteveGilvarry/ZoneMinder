<?php
//
// ZoneMinder web add camera view file
// Copyright (C) 2026 ZoneMinder Inc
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

// Adds a network camera from its address and login. The camera is tested before
// it is saved. views/js/add_camera.js shows one part of each column at a time:
// data-left and data-right are the names it uses for them.

if (!canCreate('Monitors')) {
  $view = 'error';
  return;
}
require_once('includes/add_camera.php');

xhtmlHeaders(__FILE__, translate('AddCamera'));
getBodyTopHTML();
// The search shows the address of every camera, so it is not for people who may only see some
$fullFormOnly = count($Servers) > 1 ? 'AddCameraServers' : ($user->unviewableMonitorIds() ? 'AddCameraRestricted' : '');
?>
  <div id="page">
    <?php echo getNavBarHTML(); ?>
    <div id="content" class="simple addCamera">
      <h1><?php echo translate('AddCamera') ?></h1>
      <p id="cameraStatus" class="sr-only" role="status"></p>
<?php
if ($fullFormOnly) {
?>
      <p style="margin-top: 20px"><?php echo translate($fullFormOnly) ?></p>
      <p><a class="button" href="?view=monitor"><?php echo mb_ucfirst(translate('AddCameraAllSettings')) ?></a></p>
<?php
} else {
?>
      <section class="added" id="cameraAdded" hidden>
        <img alt=""/>
        <div>
          <h2 tabindex="-1"></h2>
          <p></p>
          <div class="row">
            <a class="button small" id="cameraWatch" href="?view=watch"><?php echo translate('AddCameraWatch') ?></a>
            <a class="button small quiet" href="?view=console"><?php echo translate('Done') ?></a>
          </div>
        </div>
      </section>

      <div class="columns" id="cameraColumns">
        <div class="leftSide">
          <form data-left="connect" id="cameraConnect" novalidate autocomplete="off">
            <h2 id="cameraAnother" style="margin-bottom: 14px" hidden><?php echo translate('AddCameraAnother') ?></h2>
            <div class="field">
              <label for="cameraAddress"><?php echo translate('AddCameraAddress') ?></label>
              <input type="text" id="cameraAddress" aria-describedby="cameraAddressError cameraAddressHelp" placeholder="<?php echo translate('AddCameraAddressExample') ?>"
                autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false"/>
              <p class="error" id="cameraAddressError" hidden></p>
              <p class="help" id="cameraAddressHelp"><?php echo translate('AddCameraAddressHelp') ?></p>
            </div>
            <div class="field">
              <div class="two">
                <div>
                  <label for="cameraUsername"><?php echo translate('Username') ?></label>
                  <input type="text" id="cameraUsername" aria-describedby="cameraLoginError cameraLoginHelp"
                    autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false"/>
                </div>
                <div>
                  <label for="cameraPassword"><?php echo translate('Password') ?></label>
                  <span class="password">
                    <input type="password" id="cameraPassword" aria-describedby="cameraLoginError cameraLoginHelp"
                      autocomplete="new-password" autocapitalize="none" autocorrect="off" spellcheck="false"/>
                    <button type="button" class="link" id="cameraShowPassword" aria-controls="cameraPassword"></button>
                  </span>
                </div>
              </div>
              <p class="error" id="cameraLoginError" hidden></p>
              <p class="help" id="cameraLoginHelp"></p>
            </div>
            <button type="submit" class="button" id="cameraCheck"></button>
          </form>

          <div data-left="checking" hidden>
            <div class="summary"><div><b data-fill="address"></b><span class="help" data-fill="username"></span></div></div>
            <ul class="steps" id="cameraSteps">
              <li data-step="find"><?php echo translate('AddCameraStepFind') ?></li>
              <li data-step="login"><?php echo translate('AddCameraStepLogin') ?></li>
              <li data-step="picture"><?php echo translate('AddCameraStepPicture') ?></li>
              <li data-step="hold"><?php echo translate('AddCameraStepHold') ?></li>
            </ul>
            <p class="help" id="cameraWait" style="margin-bottom: 18px"></p>
            <button type="button" class="button quiet" id="cameraStop"><?php echo translate('Stop') ?></button>
          </div>

          <form data-left="details" id="cameraDetails" novalidate autocomplete="off" hidden>
            <div class="summary">
              <div><b data-fill="address"></b><span class="help" data-fill="loggedIn"></span></div>
              <button type="button" class="link" data-back><?php echo translate('AddCameraChange') ?></button>
            </div>
            <p class="notice" id="cameraDuplicate" hidden></p>
            <div class="field">
              <label for="cameraName"><?php echo translate('Name') ?></label>
              <input type="text" id="cameraName" maxlength="64" aria-describedby="cameraNameError" autocomplete="off"/>
              <p class="error" id="cameraNameError" hidden></p>
            </div>
            <fieldset class="field">
              <legend><?php echo translate('AddCameraRecording') ?></legend>
              <div class="choices">
                <label><input type="radio" name="cameraRecording" value="Always" checked="checked" aria-describedby="cameraRecordingHelp"/><span><?php echo translate('AddCameraAlways') ?></span></label>
                <label><input type="radio" name="cameraRecording" value="OnMotion" aria-describedby="cameraRecordingHelp"/><span><?php echo translate('AddCameraOnMotion') ?></span></label>
                <label><input type="radio" name="cameraRecording" value="None" aria-describedby="cameraRecordingHelp"/><span><?php echo translate('AddCameraNever') ?></span></label>
              </div>
              <p class="help" id="cameraRecordingHelp"></p>
            </fieldset>
            <div class="notice bad" id="cameraSaveError" role="alert" hidden></div>
            <button type="submit" class="button" id="cameraSave"></button>
          </form>

          <div data-left="several" hidden>
            <div class="summary">
              <div><b data-fill="address"></b><span class="help" data-fill="loggedIn"></span></div>
              <button type="button" class="link" data-back><?php echo translate('AddCameraChange') ?></button>
            </div>
            <h2 tabindex="-1" id="cameraSeveral"></h2>
            <p><?php echo translate('AddCameraSeveralHelp') ?></p>
            <p id="cameraMissing" hidden></p>
          </div>
        </div>

        <div class="rightSide">
          <div data-right="found">
            <h2 id="cameraFoundTitle"></h2>
            <ul class="found" id="cameraFound" hidden></ul>
            <p id="cameraShowAll" hidden><button type="button" class="link"></button></p>
            <p id="cameraFoundHelp" hidden></p>
            <p><button type="button" class="link" id="cameraSearch" hidden><?php echo translate('AddCameraSearch') ?></button></p>
          </div>

          <div data-right="empty" class="empty" hidden><?php echo translate('AddCameraEmpty') ?></div>

          <div data-right="picture" hidden>
            <img class="picture" id="cameraPicture" alt="<?php echo translate('AddCameraPicture') ?>"/>
            <h2 class="works" tabindex="-1" id="cameraWorks"><?php echo translate('AddCameraWorks') ?></h2>
            <div class="use" id="cameraUse">
              <img id="cameraMotionPicture" alt="<?php echo translate('AddCameraMotionPicture') ?>"/>
              <div>
                <p id="cameraRecords"></p>
                <p id="cameraLooks"></p>
                <button type="button" class="link" id="cameraRetry" hidden><?php echo translate('AddCameraRetry') ?></button>
                <button type="button" class="link" id="cameraPick"><?php echo translate('AddCameraPick') ?></button>
              </div>
            </div>
            <div id="cameraPicking" hidden>
              <p class="notice bad" id="cameraPickError" role="alert" hidden></p>
              <fieldset class="pick" id="cameraPickRecord"><legend tabindex="-1"><?php echo translate('AddCameraPickRecord') ?></legend><div></div></fieldset>
              <fieldset class="pick" id="cameraPickMotion"><legend><?php echo translate('AddCameraPickMotion') ?></legend><div></div></fieldset>
              <p><button type="button" class="link" id="cameraAutomatic"><?php echo translate('AddCameraAutomatic') ?></button></p>
            </div>
          </div>

          <div data-right="cameras" class="many" id="cameraMany" hidden></div>

          <div data-right="login" class="tip" hidden>
            <h2 tabindex="-1"><?php echo translate('AddCameraLoginTitle') ?></h2>
            <p><?php echo translate('AddCameraLogin1') ?></p>
            <p><?php echo translate('AddCameraLogin2') ?></p>
            <p><a id="cameraOwnPage" target="_blank" rel="noopener noreferrer"><?php echo translate('AddCameraLogin3') ?></a></p>
            <p><?php echo translate('AddCameraLogin4') ?></p>
          </div>

          <div data-right="no_answer" class="tip" hidden>
            <h2 tabindex="-1"><?php echo translate('AddCameraNoAnswerTitle') ?></h2>
            <ul>
              <li><?php echo translate('AddCameraNoAnswer1') ?></li>
              <li><?php echo translate('AddCameraNoAnswer2') ?></li>
              <li><?php echo translate('AddCameraNoAnswer3') ?></li>
            </ul>
            <p style="margin-top: 18px"><?php echo translate('AddCameraNoAnswer4') ?></p>
          </div>

          <div data-right="no_video" class="tip" hidden>
            <h2 tabindex="-1"><?php echo translate('AddCameraNoVideoTitle') ?></h2>
            <p><?php echo translate('AddCameraNoVideo1') ?></p>
            <ol>
              <li><?php echo translate('AddCameraNoVideo2') ?></li>
              <li><?php echo translate('AddCameraNoVideo3') ?></li>
            </ol>
            <p style="margin-top: 14px"><?php echo translate('AddCameraNoVideo4') ?></p>
          </div>

          <div data-right="other" class="tip" hidden>
            <h2 tabindex="-1" id="cameraOther"></h2>
            <ul>
              <li><?php echo translate('AddCameraOther1') ?></li>
              <li><?php echo translate('AddCameraOther2') ?></li>
              <li><?php echo translate('AddCameraOther3') ?></li>
            </ul>
          </div>

          <details id="cameraTechnical" hidden>
            <summary><?php echo translate('AddCameraTechnical') ?></summary>
            <pre></pre>
          </details>
        </div>
      </div>

      <p class="foot help" id="cameraFoot"><?php echo translate('AddCameraFullForm') ?>
        <button type="button" class="link" id="cameraFullForm"><?php echo translate('AddCameraAllSettings') ?></button></p>
      <form id="cameraFull" method="post" action="?view=monitor" hidden></form>
<?php
} // end if the full form is needed
?>
    </div><!--content-->
  </div><!--page-->
  <script src="<?php echo cache_bust('js/stream-rule.js') ?>"></script>
  <script src="<?php echo cache_bust('js/camera-test.js') ?>"></script>
  <script src="<?php echo cache_bust('js/add-camera.js') ?>"></script>
<?php xhtmlFooter() ?>
