'use strict';

// What the Add camera page works out from a test result. The page itself is
// skins/classic/views/js/add_camera.js.
//
// node tests/js/add-camera.test.js

const assert = require('assert');
global.splitCameraAddress = require('../../web/js/camera-test.js').splitCameraAddress;
const {cameraFields, cameraAddedAs, cameraAtHost, cameraSummary, streamFacts} = require('../../web/js/add-camera.js');

let failed = 0;
function test(name, fn) {
  try {
    fn();
    console.log('  ok ' + name);
  } catch (e) {
    console.error('  FAIL ' + name + '\n    ' + e.message);
    failed++;
  }
}

const main = {url: 'rtsp://10.0.0.5/main', width: 3840, height: 2160, fps: 15.000000000000018, codec: 'hevc'};
const sub = {url: 'rtsp://10.0.0.5/sub', width: 640, height: 360, fps: 7.5, codec: 'h264'};
const two = {reason: '', record: main, motion: sub, small: false, alone: '', gap: 40, streams: [main, sub]};
const typed = {address: '10.0.0.5', username: 'admin', password: 'p@s"s', name: ' Front door ', recording: 'Always'};

test('what is sent to save a camera', () => {
  assert.deepStrictEqual(cameraFields({...typed, result: two}), {name: 'Front door', recording: 'Always', record: main.url, motion: sub.url,
    username: 'admin', password: 'p@s"s', width: '3840', height: '2160', gap: '40'});
});
test('with one stream there is no second link', () => {
  assert.strictEqual(cameraFields({...typed, result: {...two, motion: main, alone: 'only'}}).motion, '');
});
test('before a test, what was typed goes to the full form', () => {
  const fields = cameraFields({...typed, name: '', result: null});
  assert.deepStrictEqual([fields.record, fields.motion, fields.name, fields.width], ['rtsp://10.0.0.5/', '', '', '0']);
  const record = (address) => cameraFields({...typed, address, result: null}).record;
  assert.strictEqual(record('cam.lan:88'), 'rtsp://cam.lan:88/');
  assert.strictEqual(record('fd12::20'), 'rtsp://[fd12::20]/');
  assert.strictEqual(record('http://10.0.0.5/video.mjpg'), 'http://10.0.0.5/video.mjpg');
  assert.strictEqual(record(''), '');
  assert.strictEqual(record('my camera'), '');
});
test('a login pasted in the link goes along when none was typed', () => {
  const fields = cameraFields({...typed, address: 'rtsp://joe:s%40@10.0.0.5/a', username: '', password: '', result: null});
  assert.deepStrictEqual([fields.record, fields.username, fields.password], ['rtsp://10.0.0.5/a', 'joe', 's@']);
});

const added = [{id: 1, name: 'Garage', links: ['rtsp://10.0.0.5:554/Streaming/Channels/301?a=1', 'rtsp://10.0.0.5/Streaming/Channels/302']},
  {id: 2, name: 'Shed', links: ['rtsp://CAM.lan/live']}];
test('a camera that is already added', () => {
  const name = (...links) => (cameraAddedAs(links, added) || {}).name;
  assert.strictEqual(name('rtsp://10.0.0.5/Streaming/Channels/301?a=1'), 'Garage');
  assert.strictEqual(name('rtsp://10.0.0.5/other', 'rtsp://10.0.0.5/Streaming/Channels/302'), 'Garage');
  assert.strictEqual(name('RTSP://cam.lan:554/live'), 'Shed');
});
test('another channel of the same recorder is not', () => {
  assert.strictEqual(cameraAddedAs(['rtsp://10.0.0.5/Streaming/Channels/101'], added), undefined);
});
test('nor is a link with other letters or another query', () => {
  assert.strictEqual(cameraAddedAs(['rtsp://cam.lan/LIVE', 'rtsp://cam.lan/live?channel=2'], added), undefined);
});
test('cameras found at an address that has been added', () => {
  assert.strictEqual(cameraAtHost('10.0.0.5:10080', added).name, 'Garage');
  assert.strictEqual(cameraAtHost('10.0.0.50', added), undefined);
});

test('which text describes the result', () => {
  assert.strictEqual(cameraSummary(two), 'two');
  assert.strictEqual(cameraSummary({...two, motion: main, alone: 'only'}), 'only');
  assert.strictEqual(cameraSummary({...two, motion: main, alone: 'hold'}), 'hold');
  assert.strictEqual(cameraSummary({...two, motion: main, alone: 'view'}), 'view');
  assert.strictEqual(cameraSummary({...two, motion: main, alone: 'time'}), 'time');
  assert.strictEqual(cameraSummary({...two, record: sub, motion: sub, alone: 'only', small: true}), 'small');
});
test('a stream in words', () => {
  assert.deepStrictEqual(streamFacts(main), {size: '3840 x 2160', fps: '15', codec: 'H.265'});
  assert.deepStrictEqual(streamFacts(sub), {size: '640 x 360', fps: '7.5', codec: 'H.264'});
  assert.deepStrictEqual(streamFacts({width: 0, height: 0, fps: 0, codec: 'mjpeg'}), {size: '', fps: '', codec: 'JPEG'});
  assert.strictEqual(streamFacts({...main, codec: 'av1'}).codec, 'AV1');
});

process.exit(failed ? 1 : 0);
