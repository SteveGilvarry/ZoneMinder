'use strict';

/* global splitCameraAddress */

// What the Add camera page works out from what was typed and what the test
// found. A plain browser script that needs web/js/camera-test.js, exported for
// tests/js/add-camera.test.js. The page is skins/classic/views/js/add_camera.js.

// The camera as web/ajax/add_camera.php saves it, and as the full form takes
// it over. result is what testCamera() gave, or null if there is none yet.
function cameraFields({address, username, password, name, recording, result}) {
  const at = splitCameraAddress(address) || {host: '', port: 0, url: '', username: '', password: ''};
  const host = at.host.includes(':') ? '[' + at.host + ']' : at.host;
  const typed = at.url || (host ? 'rtsp://' + host + (at.port ? ':' + at.port : '') + '/' : '');
  const login = username || password ? {username, password} : {username: at.username, password: at.password};
  const {record, motion, gap} = result || {record: {url: typed, width: 0, height: 0}, gap: 0};
  return {
    name: name.trim(),
    recording,
    record: record.url,
    motion: motion && motion !== record ? motion.url : '',
    ...login,
    width: String(record.width),
    height: String(record.height),
    gap: String(gap),
  };
}

// Host names are the same in any case, paths are not
function streamKey(url) {
  const [, host, path] = url.match(/^\w+:\/\/(\[[^\]]*\]|[^:/?#]*)(?::\d+)?(.*)$/s) || [null, '', url];
  return host.toLowerCase() + path;
}

// Which of the monitors, [{id, name, links}], one of these links belongs to.
// The channels of a recorder are at one address, so the address says nothing.
function cameraAddedAs(links, monitors) {
  const keys = links.map(streamKey);
  return monitors.find((monitor) => monitor.links.some((link) => keys.includes(streamKey(link))));
}

// One of the monitors at an address, for the list of cameras on the network
function cameraAtHost(address, monitors) {
  const host = (url) => streamKey(url + '/').split(/[/?#]/)[0];
  return monitors.find((monitor) => monitor.links.some((link) => host(link) === host('http://' + address)));
}

// Which text says how the camera will be used: two streams, or why just one
function cameraSummary(result) {
  if (result.motion !== result.record) return 'two';
  return result.small && result.alone === 'only' ? 'small' : result.alone;
}

function streamFacts({width, height, fps, codec}) {
  const names = {h264: 'H.264', hevc: 'H.265', mjpeg: 'JPEG'};
  return {
    size: width && height ? width + ' x ' + height : '',
    fps: fps ? String(Math.round(fps * 10) / 10) : '',
    codec: names[codec] || (codec || '').toUpperCase(),
  };
}

if (typeof module !== 'undefined' && module.exports) {
  module.exports = {cameraFields, cameraAddedAs, cameraAtHost, cameraSummary, streamFacts};
}
