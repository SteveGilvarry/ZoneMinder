'use strict';

// Which stream to record and which to use for motion. The cameras are made up
// from known layouts.
//
// node tests/js/stream-rule.test.js

const assert = require('assert');
const {chooseStreams} = require('../../web/js/stream-rule.js');

let passed = 0;
let failed = 0;
function test(name, fn) {
  try {
    fn();
    console.log('  ok ' + name);
    passed++;
  } catch (e) {
    console.error('  FAIL ' + name);
    console.error('    ' + e.message);
    failed++;
  }
}

const s = (width, height, fps = 15, codec = 'h264', extra = {}) => ({width, height, fps, codec, bits: 8, reason: '', ...extra});
const size = (stream) => stream.width + 'x' + stream.height + ' ' + stream.codec;
const link = s(1280, 720);
const lens = s(3840, 2160, 15, 'h264', {source: 1});

// name, streams, recorded, used for motion, pasted link
const pairs = [
  ['three streams', [s(3840, 2160, 20, 'hevc'), s(896, 512), s(640, 360, 10)], '3840x2160 hevc', '640x360 h264'],
  ['a recorder with a CIF second stream', [s(3840, 2160), s(352, 288, 6)], '3840x2160 h264', '352x288 h264'],
  ['two second streams, one tiny', [s(3840, 2160), s(1920, 1080), s(352, 240)], '3840x2160 h264', '352x240 h264'],
  ['H.264 and JPEG at one size', [s(1920, 1080, 30, 'mjpeg'), s(1920, 1080, 25)], '1920x1080 h264', '1920x1080 h264'],
  ['one stream', [s(1920, 1080)], '1920x1080 h264', '1920x1080 h264'],
  ['a second stream that sent nothing', [s(3840, 2160), s(704, 480, 15, 'h264', {reason: 'no_picture'})], '3840x2160 h264', '3840x2160 h264'],
  ['a 10-bit second stream', [s(3840, 2160), s(640, 360, 15, 'hevc', {bits: 10})], '3840x2160 h264', '3840x2160 h264'],
  ['a second stream of 1 fps', [s(3840, 2160), s(640, 360, 1)], '3840x2160 h264', '3840x2160 h264'],
  ['a second stream of another view', [s(3840, 2160), s(640, 360, 15, 'h264', {view: 'different'})], '3840x2160 h264', '3840x2160 h264'],
  ['only a large second stream', [s(3840, 2160), s(1920, 1080)], '3840x2160 h264', '1920x1080 h264'],
  ['a second stream too small to use', [s(1920, 1080), s(320, 180)], '1920x1080 h264', '1920x1080 h264'],
  ['an upright doorbell', [s(1536, 2048), s(480, 640)], '1536x2048 h264', '480x640 h264'],
  ['a pasted link to the middle stream', [s(3840, 2160), link, s(640, 360)], '1280x720 h264', '640x360 h264', link],
  ['a main stream found by a usual link', [s(3840, 2160, 15, 'hevc'), s(640, 360, 15, 'h264', {source: 1})], '3840x2160 hevc', '640x360 h264'],
  ['a pasted link, two lenses', [lens, s(640, 480, 15, 'h264', {source: 1}), s(640, 360, 15, 'h264', {source: 2})],
    '3840x2160 h264', '640x480 h264', lens],
  ['two links to one stream', [s(1920, 1080), s(1920, 1080)], '1920x1080 h264', '1920x1080 h264'],
  ['a source as a number and as text', [s(3840, 2160, 15, 'h264', {source: 1}), s(640, 360, 15, 'h264', {source: '1'})],
    '3840x2160 h264', '640x360 h264'],
  ['a source that is null', [s(3840, 2160, 15, 'h264', {source: null}), s(640, 360, 15, 'h264', {source: 1})],
    '3840x2160 h264', '640x360 h264'],
];
for (const [name, streams, record, motion, pasted] of pairs) {
  test(name, () => {
    const choice = chooseStreams(streams, pasted);
    assert.strictEqual(size(choice.record), record);
    assert.strictEqual(size(choice.motion), motion);
  });
}

test('a main stream hidden by the camera is reported as small', () => {
  assert.strictEqual(chooseStreams([s(640, 360)]).small, true);
  assert.strictEqual(chooseStreams([s(1280, 720)]).small, false);
});
test('two lenses are for the person to choose from', () => {
  assert.deepStrictEqual(chooseStreams([lens, s(2560, 1440, 15, 'h264', {source: 2})]), {ask: true});
});
test('nothing sent a picture', () => {
  assert.deepStrictEqual(chooseStreams([s(1920, 1080, 15, 'h264', {reason: 'no_picture'})]), {reason: 'no_picture'});
  assert.deepStrictEqual(chooseStreams([]), {reason: 'no_picture'});
});

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
