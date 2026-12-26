<?php
//
// ZoneMinder HTML configuration file, $Date$, $Revision$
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

$whatDisplay = array(
  'OnlyVideo' => translate('Only video'),
  'OnlyAudioVisualization' => translate('Only audio visualization'),
  'VideoAudioVisualization' => translate('Video and audio visualization'),
);

$RTSP2WebTypes = array(
  'HLS' => 'HLS',
  'MSE' => 'MSE',
  'WebRTC' => 'WebRTC',
);
$rates = array(
  -1600 => '-16x',
  -1000 => '-10x',
  -500  => '-5x',
  -200  => '-2x',
  -100  => '-1x',
  -50   => '-1/2x',
  -25   => '-1/4x',
  0     => translate('Stop'),
  25    => '1/4x',
  50    => '1/2x',
  100   => '1x',
  200   => '2x',
  500   => '5x',
  1000  => '10x',
  1600  => '16x', // Max that Chrome will support
);

$scales = array(
  # We use 0 instead of words because we are saving this in the monitor
  # and use this array to populate the default scale option
  '0' => translate('Auto'),
  #  '400' => '4x',
  #  '300' => '3x',
  #  '200' => '2x',
  #  '150' => '1.5x',
  '100' => translate('Actual'),
  #  '75' => '3/4x',
  #  '50' => '1/2x',
  #  '33' => '1/3x',
  #  '25' => '1/4x',
  #  '12.5' => '1/8x',
  'fit_to_width' => translate('Fit to width'),
  '480px' => translate('Max 480px'),
  '640px' => translate('Max 640px'),
  '800px' => translate('Max 800px'),
  '1024px' => translate('Max 1024px'),
  '1280px' => translate('Max 1280px'),
  '1600px' => translate('Max 1600px'),
);

$streamQuality = array(
  # In %
  '+50' => '+50%',
  '+40' => '+40%',
  '+30' => '+30%',
  '+20' => '+20%',
  '+10' => '+10%',
  '0' => translate('Optimal'),
  '-10' => '-10%',
  '-20' => '-20%',
  '-30' => '-30%',
  '-40' => '-40%',
  '-50' => '-50%',
);

if ( isset($_REQUEST['view']) && ($_REQUEST['view'] == 'montage') ) {
  unset($scales['auto']); //Remove auto on montage, use everywhere else
}

// How the pages refresh, scale and stream. These are not options.
foreach (array(
    'REFRESH_MAIN'   => 240,      // How often (in seconds) the main console window refreshes
    'REFRESH_NAVBAR' => 60,       // How often (in seconds) the nav header refreshes
    'REFRESH_CYCLE'  => 10,       // How often the cycle watch windows swaps to the next monitor
    'REFRESH_STATUS' => 1,        // How often the little status frame refreshes itself in the watch window
    'REFRESH_LOGS'   => 30,       // How often (in seconds) the listing is refreshed in the log window
    'DEFAULT_SCALE'  => 100,      // What the default scaling factor applied to 'live' or 'event' views is (%)
    'DEFAULT_RATE'   => 100,      // What the default replay rate factor applied to 'event' views is (%)
    'VIDEO_MAXFPS'   => 30,       // What the maximum frame rate of any streamed video should be
    'SCALE_THUMBS'   => 0,        // Image scaling for thumbnails, bandwidth versus cpu in rescaling
    'EVENTS_VIEW'    => 'events', // What the default view of multiple events should be.
    'SHOW_PROGRESS'  => 1,        // Whether to show the progress of replay in event view.
  ) as $setting => $value) {
  define('ZM_WEB_'.$setting, $value);
}

// These two are options. They have no row, and so no constant, between an upgrade and
// zmupdate.pl -f.
if (!defined('ZM_WEB_VIEWING_TIMEOUT')) define('ZM_WEB_VIEWING_TIMEOUT', 0);
if (!defined('ZM_WEB_AJAX_TIMEOUT')) define('ZM_WEB_AJAX_TIMEOUT', 10000);

?>
