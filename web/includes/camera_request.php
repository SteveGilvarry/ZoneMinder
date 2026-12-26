<?php
//
// ZoneMinder add camera request checks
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
// Included first by the ajax files behind the Add camera page. Ends the request
// unless it is one that may be answered.

if (($_SERVER['REQUEST_METHOD'] ?? '') != 'POST') ajaxError('Adding a camera needs a POST request', HTTP_STATUS_BAD_REQUEST);

// index.php leaves requests out of its CSRF check. These make the server
// connect to an address, so another site must not be able to send them.
if (ZM_ENABLE_CSRF_MAGIC) {
  require_once('includes/csrf/csrf-magic.php');
  if (!csrf_check(false)) ajaxError('The page has expired. Reload it and try again', HTTP_STATUS_FORBIDDEN);
}

// The same as for saving a new monitor
if (!canCreate('Monitors') or $user->unviewableMonitorIds()) {
  ajaxError('You do not have permission to add monitors', HTTP_STATUS_FORBIDDEN);
}

foreach ($_POST as $name => $value) {
  if (!is_string($value) and $name != 'urls') ajaxError('Invalid '.validHtmlStr($name), HTTP_STATUS_BAD_REQUEST);
}

// Requests for one session wait for each other while it is open
if (session_status() == PHP_SESSION_ACTIVE) session_write_close();
