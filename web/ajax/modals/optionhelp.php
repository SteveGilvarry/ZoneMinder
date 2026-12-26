<?php

// Returns the modal html representing the selected Option Help item
if ( empty($_REQUEST['ohndx']) ) {
  ajaxError('Option Help Index Not Provided');
  return;
}

require_once('includes/option_pages.php');
$optionName = is_string($_REQUEST['ohndx']) ? $_REQUEST['ohndx'] : '';
$option = dbFetchOne('SELECT `Name`, `Help` FROM `Config` WHERE `Name`=?', null, array($optionName));
?>
<div id="optionhelp" class="modal" tabindex="-1" role="dialog">
  <div class="modal-dialog" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><?php echo translate('OptionHelp') ?></h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>
      <div class="modal-body">
        <h3><?php echo validHtmlStr(preg_replace('/^ZM_/', '', $optionName)) ?></h3>
        <p class="textblock"><?php echo $option ? optionHelp(optionText($option, 'Help')) : '' ?></p>
      </div>
      <div class="modal-footer">
        <button type="button" id="ohCloseBtn" class="btn btn-secondary" data-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

