<?php
//
// ZoneMinder web options view file, $Date$, $Revision$
// Copyright (C) 2001-2008 Philip Coombes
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

if (!canView('System')) {
  $view = 'error';
  return;
}

require_once('includes/option_pages.php');

$canEdit = canEdit('System');

// A tab of All settings, a search, or one of the simple pages
$tab = (isset($_REQUEST['tab']) and is_string($_REQUEST['tab'])) ? validHtmlStr($_REQUEST['tab']) : '';
$search = (!$tab and isset($_REQUEST['search']) and is_string($_REQUEST['search'])) ? trim($_REQUEST['search']) : '';
$page = '';
if (!$tab and $search === '') {
  $page = (isset($_REQUEST['page']) and is_string($_REQUEST['page']) and isset(SIMPLE_OPTION_PAGES[$_REQUEST['page']])) ? $_REQUEST['page'] : 'general';
}

$focusWindow = true;

xhtmlHeaders(__FILE__, translate('Options'));
getBodyTopHTML();
echo getNavBarHTML();
?>
  <div class="container-fluid <?php echo $tab ? 'tabOptions' : 'simple simpleOptions' ?>" id="content">
    <div class="row flex-nowrap optionsColumns">
      <nav id="sidebar" class="simple" aria-label="<?php echo translate('Options') ?>">
        <button type="button" class="picker" aria-expanded="false" aria-controls="optionsNav"><?php
echo translate('Options').': '.($page ? translate(SIMPLE_OPTION_PAGES[$page]) : ($tab ? validHtmlStr($zmMenu::$submenuOptionsItems[$tab] ?? $tab) : translate('OptionsSearch'))) ?></button>
        <div id="optionsNav">
          <ul>
<?php
foreach (SIMPLE_OPTION_PAGES as $name=>$title) {
  echo '<li><a href="?view=options&amp;page='.$name.'"'.($page == $name ? ' class="active" aria-current="page"' : '').'>'.translate($title).'</a></li>'.PHP_EOL;
}
?>
          </ul>
          <hr/>
<?php
if (!$tab) {
  echo '<ul><li><a href="?view=options&amp;tab=system">'.translate('OptionsAll').'</a></li></ul>'.PHP_EOL;
} else {
?>
          <div class="label"><?php echo translate('OptionsAll') ?></div>
          <form method="get" action="?" role="search">
            <input type="hidden" name="view" value="options"/>
            <input type="text" name="search" placeholder="<?php echo translate('OptionsSearch') ?>" aria-label="<?php echo translate('OptionsSearchAll') ?>" autocomplete="off"/>
          </form>
          <ul class="tabs">
<?php
  foreach ($zmMenu::$submenuOptionsItems as $name=>$value) {
    echo '<li class="'.$name.'"><a href="?view=options&amp;tab='.$name.'"'.($tab == $name ? ' class="active" aria-current="page"' : '').'>'.$value.'</a></li>'.PHP_EOL;
  }
  echo '</ul>'.PHP_EOL;
}
?>
        </div>
      </nav>
      <div id="optionsContainer">
<?php
if (!$tab) {
  include('_options_simple.php');
} else if ($tab == 'display') {
?>
          <form name="optionsForm" method="get" action="?">
            <input type="hidden" name="view" value="<?php echo $view ?>"/>
            <input type="hidden" name="tab" value="<?php echo $tab ?>"/>
            <!-- #optionsContainer is a flex row, so this has to live inside the
                 form rather than beside it, or the two share the width. -->
            <div class="form-text text-muted mb-3"><?php echo translate('ThisSessionHint') ?></div>
            <div class="col button-block">
              <div id="contentButtons">
                <button value="Save" type="submit"><?php echo translate('Save') ?></button>
              </div>
            </div>
<?php
$rawFileConfig = loadConfigFiles();
$forceFileConfig = applyForceSkinConfig($rawFileConfig);
$forceSkinEntry = (isset($rawFileConfig['ZM_FORCE_SKIN_DEFAULT']) || defined('ZM_FORCE_SKIN_DEFAULT'))
  ? $forceFileConfig['ZM_SKIN_DEFAULT']
  : null;
$forceCssEntry = (isset($rawFileConfig['ZM_FORCE_CSS_DEFAULT']) || defined('ZM_FORCE_CSS_DEFAULT'))
  ? $forceFileConfig['ZM_CSS_DEFAULT']
  : null;

$skinCssMap = array();
foreach (glob('skins/*', GLOB_ONLYDIR) ?: array() as $skinDir) {
  $skinName = basename($skinDir);
  $skinCssMap[$skinName] = array_map('basename', glob($skinDir.'/css/*', GLOB_ONLYDIR) ?: array());
}

if ($forceSkinEntry !== null && isset($skinCssMap[$forceSkinEntry['Value']])) {
  $selectedSkin = $forceSkinEntry['Value'];
} else {
  $selectedSkin = $skin;
  if (isset($_REQUEST['skin']) && is_string($_REQUEST['skin']) && isset($skinCssMap[$_REQUEST['skin']])) {
    $selectedSkin = $_REQUEST['skin'];
  } else if (isset($_COOKIE['zmSkin']) && is_string($_COOKIE['zmSkin']) && isset($skinCssMap[$_COOKIE['zmSkin']])) {
    $selectedSkin = $_COOKIE['zmSkin'];
  }
}
?>
            <div class="form-group row">
              <label for="skin" class="col-sm-3 col-form-label"><?php echo translate('Skin')?></label>
              <div class="col-sm-6">
<?php
if ($forceSkinEntry !== null) {
  echo '<input type="text" id="skin" class="form-control-sm" value="'.validHtmlStr($forceSkinEntry['Value']).'" disabled="disabled" />'.PHP_EOL;
  echo '<p class="form-text text-warning font-weight-bold optionfileset">'.validHtmlStr(sprintf(translate('OptionSetInConfigFile'), $forceSkinEntry['File'])).'</p>'.PHP_EOL;
} else {
?>
                <select id="skin" name="skin" class="form-control chosen" data-css-map="<?php echo htmlspecialchars(json_encode($skinCssMap), ENT_QUOTES, 'UTF-8'); ?>">
<?php
  foreach (array_keys($skinCssMap) as $dir) {
    echo '<option value="'.htmlspecialchars($dir).'" '.($selectedSkin == $dir ? 'selected="selected"' : '').'>'.htmlspecialchars($dir).'</option>';
  }
?>
                </select>
                <span class="form-text"><?php echo translate('SkinDescription'); ?></span>
<?php
}
?>
              </div>
            </div>
            <div class="form-group row">
              <label for="css" class="col-sm-3 col-form-label">CSS</label>
              <div class="col-sm-6">
<?php
if ($forceCssEntry !== null) {
  echo '<input type="text" id="css" class="form-control-sm" value="'.validHtmlStr($forceCssEntry['Value']).'" disabled="disabled" />'.PHP_EOL;
  echo '<p class="form-text text-warning font-weight-bold optionfileset">'.validHtmlStr(sprintf(translate('OptionSetInConfigFile'), $forceCssEntry['File'])).'</p>'.PHP_EOL;
} else {
  $activeCssList = isset($skinCssMap[$selectedSkin]) ? $skinCssMap[$selectedSkin] : array();
  $selectedCss = $css;
  if (isset($_REQUEST['css']) && is_string($_REQUEST['css']) && in_array($_REQUEST['css'], $activeCssList, true)) {
    $selectedCss = $_REQUEST['css'];
  } else if (isset($_COOKIE['zmCSS']) && is_string($_COOKIE['zmCSS']) && in_array($_COOKIE['zmCSS'], $activeCssList, true)) {
    $selectedCss = $_COOKIE['zmCSS'];
  }
?>
                <select id="css" name="css" class="form-control chosen">
<?php
  foreach ($activeCssList as $dir) {
    echo '<option value="'.htmlspecialchars($dir).'" '.($selectedCss == $dir ? 'selected="selected"' : '').'>'.htmlspecialchars($dir).'</option>';
  }
?>
                </select>
                <span class="form-text"><?php echo translate('CSSDescription'); ?></span>
<?php
}
?>
              </div>
            </div>
            <div class="form-group row">
            <label for="navbar_type" class="col-sm-3 col-form-label"><?php echo translate('Navbar Type') ?></label>
              <div class="col-sm-6">
                <label for="navbar_type_normal">
                  <input type="radio" name="navbar_type" value="normal" id="navbar_type_normal" <?php echo $navbar_type == 'normal' ? 'checked="checked"' : '' ?>/>
                  <?php echo translate('Normal') ?>
                </label> 
                <label for="navbar_type_collapsed">
                  <input type="radio" name="navbar_type" value="collapsed" id="navbar_type_collapsed" <?php echo $navbar_type == 'collapsed' ? 'checked="checked"' : '' ?>/>
                  <?php echo translate('Collapsed') ?>
                </label> 
                <label for="navbar_type_left">
                  <input type="radio" name="navbar_type" value="left" id="navbar_type_left" <?php echo $navbar_type == 'left' ? 'checked="checked"' : '' ?>/>
                  <?php echo translate('Left') ?>
                </label> 
              </div>
            </div>
          </form>
<?php
} else if ($tab == 'control') {
  if (ZM_OPT_CONTROL && canView('Control')) {
    include('_options_controlcaps.php');
  } else {
    $redirect = '?view=error';
    // Have to do this 
    header('Location: '.$redirect);
  }
} else if ($tab == 'privacy') {
  if (canView('System')) {
    $redirect = '?view=privacy';
  } else {
    $redirect = '?view=error';
  }
  // Have to do this 
  header('Location: '.$redirect);
} else if ($tab == 'groups') {
  if (canView('Groups')) {
    $redirect = '?view=groups';
  } else {
    $redirect = '?view=error';
  }
  // Have to do this 
  header('Location: '.$redirect);
} else if ($tab == 'cron') {
  if (canView('System')) {
    $redirect = '?view=cron';
  } else {
    $redirect = '?view=error';
  }
  // Have to do this
  header('Location: '.$redirect);
} else if ($tab == 'servers') {
  include('_options_servers.php');
} else if ($tab == 'storage') { 
  include('_options_storage.php');
} else if ($tab == 'dnsmasq' and file_exists('skins/classic/views/_options_dnsmasq.php')) {
  include('_options_dnsmasq.php');
} else if ($tab == 'users') {
  include('_options_users.php');
} else if ($tab == 'roles') {
  include('_options_roles.php');
} else if ($tab == 'API') {
  include('_options_api.php');
} else if ($tab == 'menu') {
  include('_options_menu.php');
} else if ($tab == 'encoderTemplates') {
  include('_options_encoderTemplates.php');
} else if ($tab == 'ai_datasets') {
  include('_options_ai_datasets.php');
} else if ($tab == 'ai_models') {
  include('_options_ai_models.php');
} else if ($tab == 'ai_classes') {
  include('_options_ai_classes.php');
}  // $tab == API/menu/encoderTemplates/ai_*
  else {
  $options = allOptions();
  $optionFiles = optionFiles();
  $optionValues = optionValues($options, $optionFiles);
  $tabOptions = optionsOnTab($options, $tab);
?>
      <form name="optionsForm" method="post" action="?">
        <input type="hidden" name="view" value="<?php echo $view ?>"/>
        <input type="hidden" name="tab" value="<?php echo $tab ?>"/>
        <input type="hidden" name="action" value="options"/>
        <div id="options">
          <div class="col button-block">
            <div id="contentButtons">
              <button type="submit" <?php echo $canEdit?'':' disabled="disabled"' ?>><?php echo translate('Save') ?></button>
            </div>
          </div>
          <div class="wrapper-scroll-table">
<?php
          if (!$tabOptions) {
            echo 'There are no config entries for category '.$tab.'.<br/>';
          } else {
            // Options set in zm.conf or conf.d belong to the system owner and win over the database
            // everywhere, so they are shown with the value in effect and can't be changed here.
            // Their Config row is left as is.
            foreach ($tabOptions as $name=>$value) {
              $shortName = preg_replace( '/^ZM_/', '', $name );
              $state = optionState($value, $optionValues, $optionFiles, $canEdit);
              $optionCanEdit = $state['editable'];
              $choices = optionChoices($value, $optionValues);
              $value['Value'] = $state['value'];
?>
            <div class="form-group form-row <?php echo $name ?>"<?php if ($state['changeable'] && !empty($value['Requires'])) echo ' data-requires="'.htmlspecialchars($value['Requires'], ENT_QUOTES).'"' ?>>
              <label for="<?php echo $name ?>" class="col-md-4 control-label text-md-right"><?php echo $shortName ?></label>
              <div class="col-md">
<?php   
              if ($value['Type'] == 'boolean') {
                // A browser does not send an unticked checkbox. This 0 does it instead, and has to
                // come first: PHP keeps the last value of a repeated name.
                echo '<input type="hidden" name="newConfig['.$name.']" value="0"'.($optionCanEdit ? '' : ' disabled="disabled"').'/>'.PHP_EOL;
                echo '<input type="checkbox" id="'.$name.'" name="newConfig['.$name.']" value="1"'.
                ( $value['Value'] ? ' checked="checked"' : '').
                ( $optionCanEdit ? '' : ' disabled="disabled"').' />'.PHP_EOL;
              } else if ($choices and (count($choices) > 3 or strpos((string)$value['Hint'], '|') === false)) {
                $attributes = ['id'=>$name, 'class'=>'form-control-sm chosen'];
                if (!$optionCanEdit) $attributes['disabled']='disabled';
                if ($name == 'ZM_SKIN_DEFAULT') $attributes['data-css-map'] = json_encode(skinCssMap());
                echo htmlSelect("newConfig[$name]", configSelectChoices($choices, $value['Value']), $value['Value'], $attributes);
              } else if ($choices) {
                foreach ($choices as $optionValue => $optionLabel) {
?>
                    <label class="font-weight-bold form-control-sm">
                      <input type="radio" id="<?php echo $name.'_'.preg_replace('/[^a-zA-Z0-9]/', '', $optionValue) ?>" name="newConfig[<?php echo $name ?>]" value="<?php echo validHtmlStr($optionValue) ?>"<?php if ( $value['Value'] == $optionValue ) { ?> checked="checked"<?php } ?><?php echo $optionCanEdit?'':' disabled="disabled"' ?>/>
                      <?php echo validHtmlStr($optionLabel) ?>
                    </label>
<?php
                } # end foreach choice
              } else if ( $value['Type'] == 'text' ) {
                echo '<textarea class="form-control-sm" id="'.$name.'" name="newConfig['.$name.']" rows="5" cols="40"'.($optionCanEdit?'':' disabled="disabled"').'>'.validHtmlStr($value['Value']).'</textarea>'.PHP_EOL;
              } else if ( $value['Type'] == 'integer' ) {
                echo '<input type="number" class="form-control-sm" id="'.$name.'" name="newConfig['.$name.']" value="'.validHtmlStr($value['Value']).'" '.($optionCanEdit?'':' disabled="disabled"' ).' step="1"/>'.PHP_EOL;
              } else if ( $value['Type'] == 'hexadecimal' ) {
                echo '<input type="text" class="form-control-sm" id="'.$name.'" name="newConfig['.$name.']" value="'.validHtmlStr($value['Value']).'" '.($optionCanEdit?'':' disabled="disabled"' ).'/>'.PHP_EOL;
              } else if ( $value['Type'] == 'decimal' ) {
                echo '<input type="text" class="form-control-sm" id="'.$name.'" name="newConfig['.$name.']" value="'.validHtmlStr($value['Value']).'" '.($optionCanEdit?'':' disabled="disabled"' ).'/>'.PHP_EOL;
              } else if ($state['secret']) {
                // Password options and Private ones such as ZM_AUTH_HASH_SECRET are masked, with a
                // toggle to show the value; none for a file's placeholder, or for an empty value the
                // user can't edit. new-password stops the browser filling in a saved login password,
                // which a save would then store as this option.
                echo '<input type="password" class="form-control-sm" id="'.$name.'" name="newConfig['.$name.']" value="'.validHtmlStr($value['Value']).'" autocomplete="new-password" '.($optionCanEdit?'':' disabled="disabled"' ).'/>'.PHP_EOL;
                if (!$state['file'] && ($optionCanEdit || $value['Value'] !== ''))
                  echo '<span class="material-icons md-18" data-on-click-this="toggle_password_visibility" data-password-input="'.$name.'">visibility</span>';
              } else {
                echo '<input type="text" class="form-control-sm" id="'.$name.'" name="newConfig['.$name.']" value="'.validHtmlStr($value['Value']).'" '.($optionCanEdit?'':' disabled="disabled"' ).'/>'.PHP_EOL;
              }
              if ($state['file']) {
                $fileText = $state['secret'] ? 'OptionSetInConfigFileHidden' : 'OptionSetInConfigFile';
                echo '<p class="form-text text-warning font-weight-bold optionfileset">'.validHtmlStr(sprintf(translate($fileText), $state['file'])).'</p>'.PHP_EOL;
              } else if ($state['hidden']) {
                // One note: for a file-set secret, OptionSetInConfigFileHidden already says it isn't shown.
                echo '<p class="form-text">'.translate('PrivateValueHidden').'</p>'.PHP_EOL;
              }
?>
                <span class="form-text"><?php echo validHtmlStr(optionText($value, 'Prompt')); echo makeHelpLink($name) ?></span>
              </div><!-- End .col-md -->
            </div><!-- End .form-group -->
<?php
            } # end foreach config entry in the category
        } # end if category exists
?>
          </div>
        </div><!--#options-->
      </form>
<script nonce="<?php echo $cspNonce ?>">
// Dynamic enable/disable of config fields based on data-requires attribute.
// Supports compound requires: "ZM_A=1;ZM_B=hashed" (all conditions must be met).
document.addEventListener('DOMContentLoaded', function() {
  const $opts = $j('#options');
  if (!$opts.length) return;
  const $depRows = $opts.find('[data-requires]');

  // An option greyed out because its own requirement is unmet counts as off for the options that depend on it.
  function getVal(name, seen) {
    const $el = $opts.find('[name="newConfig[' + name + ']"]');
    if (!$el.length) return '';
    const $row = $el.closest('[data-requires]');
    if ($row.length && !seen.includes(name) && !evalRequires($row.attr('data-requires'), seen.concat(name))) {
      return $el.is(':checkbox') ? '0' : '';
    }
    if ($el.is(':checkbox')) return $el.is(':checked') ? '1' : '0';
    if ($el.is(':radio')) return $el.filter(':checked').val() || '';
    return $el.val();
  }

  function evalRequires(req, seen) {
    for (const chunk of req.split(';')) {
      const part = chunk.trim();
      if (!part) continue;
      const m = part.match(/^(ZM_\w+)=(.+)$/);
      if (!m) return false;
      if (getVal(m[1], seen) !== m[2]) return false;
    }
    return true;
  }

  function refresh() {
    $depRows.each(function() {
      const $row = $j(this);
      const met = evalRequires($row.attr('data-requires'), []);
      $row.find('input, select, textarea').each(function() {
        const $input = $j(this);
        $input.prop('disabled', !met);
        if ($input.is('select.chosen')) {
          $input.trigger('chosen:updated');
        }
      });
    });
  }

  $opts.on('change', refresh);

  // Apply initial state so dependents match current values on first render.
  refresh();
});
</script>
<?php
}
?>
      </div><!-- end #optionsContainer -->
    </div> <!-- end row -->
<?php
// After a change that ZoneMinder only reads when it starts, this stays on every Options page until it has
$from = ($page ? 'page='.$page : ($tab ? 'tab='.$tab : 'search='.urlencode($search)));
$saved = (!empty($_REQUEST['saved']) and !$error_message);
$waits = ($canEdit and optionsRestartWaits($_SESSION['optionsChanged'] ?? null));
if ($waits) {
  list($fromKey, $fromName) = explode('=', $from, 2);
?>
    <form class="simple bottomBar" id="optionsRestart" method="post" action="?">
      <input type="hidden" name="view" value="options"/>
      <input type="hidden" name="<?php echo $fromKey ?>" value="<?php echo $fromKey == 'search' ? validHtmlStr($search) : $fromName ?>"/>
      <input type="hidden" name="action" value="restart"/>
      <span role="status"><?php echo translate($saved ? 'OptionsSavedRestart' : 'OptionsRestart') ?></span>
      <div class="row">
<?php if ($saved) echo '<a href="?view=options&amp;'.$from.'">'.translate('OptionsLater').'</a>'.PHP_EOL; ?>
        <button type="submit" class="button" data-busy="<?php echo translate('OptionsRestarting') ?>"><?php echo translate('OptionsRestartNow') ?></button>
      </div>
    </form>
<?php
} else if ($saved) {
?>
    <div class="simple bottomBar" id="optionsRestart"><span role="status"><?php echo translate('OptionsSaved') ?></span></div>
<?php
}
?>
</div>
<?php xhtmlFooter() ?>
