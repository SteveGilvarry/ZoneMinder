'use strict';

// The steps that test a camera before it is added, against a stand-in for
// web/ajax/camera_test.php.
//
// node tests/js/camera-test.test.js

const assert = require('assert');
const {chooseStreams} = require('../../web/js/stream-rule.js');
global.chooseStreams = chooseStreams;
const {splitCameraAddress, testCamera, testPair} = require('../../web/js/camera-test.js');

const tests = [];
const test = (name, fn) => tests.push([name, fn]);

// Addresses
const split = (text) => {
  const at = splitCameraAddress(text);
  return at && [at.host, at.port, at.url, at.username, at.password];
};
const addresses = {
  '192.168.1.20': ['192.168.1.20', 0, '', '', ''],
  '  cam.lan:8554 ': ['cam.lan', 8554, '', '', ''],
  '[fd12::20]:554': ['fd12::20', 554, '', '', ''],
  'fd12::20': ['fd12::20', 0, '', '', ''],
  'rtsp://admin:p%40ss@10.0.0.5/a': ['10.0.0.5', 0, 'rtsp://10.0.0.5/a', 'admin', 'p@ss'],
  'rtsp://admin:p@ss@10.0.0.5:554/a?b=c': ['10.0.0.5', 554, 'rtsp://10.0.0.5:554/a?b=c', 'admin', 'p@ss'],
  'rtsp://admin:p/s?s#@10.0.0.5/a': ['10.0.0.5', 0, 'rtsp://10.0.0.5/a', 'admin', 'p/s?s#'],
  'rtsp://admin:50%@10.0.0.5/a': ['10.0.0.5', 0, 'rtsp://10.0.0.5/a', 'admin', '50%'],
  'rtsp://admin:a:b@10.0.0.5/a': ['10.0.0.5', 0, 'rtsp://10.0.0.5/a', 'admin', 'a:b'],
  'rtsp://admin:P@ss#2024@192.168.1.5/s1': ['192.168.1.5', 0, 'rtsp://192.168.1.5/s1', 'admin', 'P@ss#2024'],
  'rtsp://admin:12/34@192.168.1.5/s1': ['192.168.1.5', 0, 'rtsp://192.168.1.5/s1', 'admin', '12/34'],
  'rtsp://admin:12/34@cam.lan/s1': ['cam.lan', 0, 'rtsp://cam.lan/s1', 'admin', '12/34'],
  'rtsp://10.0.0.5/a?mail=x@y.com': ['10.0.0.5', 0, 'rtsp://10.0.0.5/a?mail=x@y.com', '', ''],
  'rtsp://10.0.0.5/a?user=x@y': ['10.0.0.5', 0, 'rtsp://10.0.0.5/a?user=x@y', '', ''],
  'RTSP://[fd12::20]:554/a': ['fd12::20', 554, 'rtsp://[fd12::20]:554/a', '', ''],
  'admin:secret@10.0.0.5': ['10.0.0.5', 0, '', 'admin', 'secret'],
  'cam.lan/stream1': ['cam.lan', 0, 'rtsp://cam.lan/stream1', '', ''],
  'rtsp://10.0.0.5/': ['10.0.0.5', 0, '', '', ''],
  'http://10.0.0.5:8080/': ['10.0.0.5', 8080, '', '', ''],
  'http://10.0.0.5/doc/page/login.asp?_1700': ['10.0.0.5', 0, '', '', ''],
  'http://10.0.0.5/#/live': ['10.0.0.5', 0, '', '', ''],
  'http://10.0.0.5/video.mjpg': ['10.0.0.5', 0, 'http://10.0.0.5/video.mjpg', '', ''],
};
for (const [text, want] of Object.entries(addresses)) {
  test('address ' + text, () => assert.deepStrictEqual(split(text), want));
}
for (const text of ['', '   ', 'javascript:alert(1)', 'file:///etc/passwd', 'rtsp://', 'my camera', 'cam:99999', '<b>']) {
  test('not an address: ' + JSON.stringify(text), () => assert.strictEqual(splitCameraAddress(text), null));
}

// A camera. streams: what open answers for each path. Everything asked is in
// camera.log as 'find', 'open /path' or 'hold /path /path'.
const PASSWORD = 'p@ss w0rd';
const good = (width, height, extra = {}) =>
  ({reason: '', width, height, bits: 8, fps: 15, codec: 'h264', audio: '', picture: 'data:' + width, ...extra});
const link = (path, source = 1, extra = {}) =>
  ({url: 'rtsp://cam' + path, source, name: '', width: 0, height: 0, from: 'onvif', brand: '', ...extra});
const usual = (brand, ...paths) => paths.map((path) => link(path, 1, {from: 'brand', brand}));
const path = (url) => url.replace(/^\w+:\/\/[^/]*/, '');

function makeCamera({links, find = {}, streams = {}, hold = () => ({}), delay = 1}) {
  const camera = {log: [], sent: [], steps: [], most: 0, running: 0, aborted: 0};
  camera.post = (fields, signal) => new Promise((resolve, reject) => {
    const urls = fields.urls || (fields.step === 'open' ? [fields.url] : []);
    camera.log.push([fields.step, ...urls.map(path)].join(' '));
    camera.sent.push(fields);
    camera.most = Math.max(camera.most, ++camera.running);
    let reply;
    if (fields.step === 'find') {
      reply = {reason: '', onvif: 'ok', there: true, links, ...find};
    } else if (fields.step === 'open') {
      reply = streams[path(fields.url)] || {reason: 'not_found', width: 0, height: 0};
    } else {
      reply = {reason: '', failed: -1, view: 'same', key_frame_gap: 30, ...hold(urls.map(path))};
    }
    let stop = null;
    const timer = setTimeout(() => {
      signal.removeEventListener('abort', stop);
      camera.running--;
      if (reply instanceof Error) reject(reply);
      else resolve(reply);
    }, reply.delay || delay);
    stop = () => {
      clearTimeout(timer);
      camera.running--;
      camera.aborted++;
      reject(Object.assign(new Error('aborted'), {name: 'AbortError'}));
    };
    signal.addEventListener('abort', stop, {once: true});
  });
  camera.test = (options = {}) => testCamera({address: 'cam', username: 'admin', password: PASSWORD,
    post: camera.post, onStep: (step) => camera.steps.push(step), ...options});
  return camera;
}

test('two streams: recorded, used for motion, and held together', async () => {
  const camera = makeCamera({links: [link('/main'), link('/sub')], streams: {'/main': good(3840, 2160), '/sub': good(640, 360)}});
  const result = await camera.test();
  assert.strictEqual(result.reason, '');
  assert.strictEqual(result.record.url, 'rtsp://cam/main');
  assert.strictEqual(result.record.picture, 'data:3840');
  assert.strictEqual(result.motion.url, 'rtsp://cam/sub');
  assert.deepStrictEqual([result.small, result.alone, result.gap], [false, '', 30]);
  assert.deepStrictEqual(camera.log, ['find', 'open /main', 'open /sub', 'hold /main /sub']);
  assert.deepStrictEqual(camera.sent[0], {step: 'find', host: 'cam', port: 0, url: '', source: '', username: 'admin', password: PASSWORD});
});

test('one stream does both jobs', async () => {
  const camera = makeCamera({links: [link('/main')], streams: {'/main': good(1920, 1080)}});
  const result = await camera.test();
  assert.deepStrictEqual([result.motion === result.record, result.alone, result.gap], [true, 'only', 30]);
  assert.deepStrictEqual(camera.log, ['find', 'open /main', 'hold /main']);
});

test('the login in a pasted link is used, and a typed one wins', async () => {
  const camera = makeCamera({links: [link('/main')], streams: {'/main': good(1920, 1080)}});
  await camera.test({address: 'rtsp://joe:s%40cret@cam/main', username: '', password: ''});
  assert.deepStrictEqual([camera.sent[0].url, camera.sent[0].username, camera.sent[0].password], ['rtsp://cam/main', 'joe', 's@cret']);
  camera.sent.length = 0;
  await camera.test({address: 'rtsp://joe:s%40cret@cam/main', username: 'ann', password: 'x'});
  assert.deepStrictEqual([camera.sent[0].username, camera.sent[0].password], ['ann', 'x']);
});

test('a pasted link is recorded, though a larger stream is there', async () => {
  const camera = makeCamera({links: [link('/mid', 1, {from: 'pasted'}), link('/main'), link('/sub')],
    streams: {'/main': good(3840, 2160), '/mid': good(1280, 720), '/sub': good(640, 360)}});
  const result = await camera.test({address: 'rtsp://cam/mid'});
  assert.deepStrictEqual([path(result.record.url), path(result.motion.url)], ['/mid', '/sub']);
});

test('a pasted link that does not work is not swapped for another', async () => {
  const camera = makeCamera({links: [link('/mid', 1, {from: 'pasted'}), link('/main')], streams: {'/main': good(3840, 2160)}});
  assert.strictEqual((await camera.test({address: 'rtsp://cam/mid'})).reason, 'not_found');
});

test('one at a time until there is a picture, then two at a time', async () => {
  const names = ['/a', '/b', '/c', '/d', '/e', '/f'];
  const streams = {'/a': {reason: 'camera_error'}};
  names.slice(1).forEach((name, i) => streams[name] = good(1920 - i * 100, 1080, {delay: 20}));
  const camera = makeCamera({links: names.map((name) => link(name)), streams, delay: 5});
  const post = camera.post;
  const during = {};
  camera.post = (fields, signal) => {
    const promise = post(fields, signal);
    if (fields.step === 'open') during[path(fields.url)] = camera.running;
    return promise;
  };
  await testCamera({address: 'cam', post: camera.post});
  assert.deepStrictEqual([during['/a'], during['/b']], [1, 1]);
  assert.strictEqual(camera.most, 2);
});

test('a refused login ends it', async () => {
  const camera = makeCamera({links: [link('/main'), link('/sub')], streams: {'/main': {reason: 'login'}, '/sub': good(640, 360)}});
  assert.strictEqual((await camera.test()).reason, 'login');
  assert.deepStrictEqual(camera.log, ['find', 'open /main']);
});

test('ONVIF refusing the login does not stop the usual links', async () => {
  const camera = makeCamera({links: usual('hikvision', '/101', '/102'), find: {onvif: 'login'},
    streams: {'/101': good(2688, 1520), '/102': good(640, 360)}});
  assert.strictEqual((await camera.test()).reason, '');
});

test('the first brand that works ends the guessing', async () => {
  const camera = makeCamera({links: [...usual('hikvision', '/h1', '/h2'), ...usual('dahua', '/d1', '/d2'), ...usual('axis', '/a1', '/a2')],
    find: {onvif: 'none'}, streams: {'/d1': good(2688, 1520), '/d2': good(704, 480)}});
  const result = await camera.test();
  assert.deepStrictEqual([path(result.record.url), path(result.motion.url)], ['/d1', '/d2']);
  // Nor is the small stream tried of a brand whose main one is not there
  assert.deepStrictEqual(camera.log, ['find', 'open /h1', 'open /d1', 'open /d2', 'hold /d1 /d2']);
});

test('the usual links are left out when the camera listed two sizes itself', async () => {
  const links = [link('/101?profile=1'), link('/102?profile=2'), ...usual('hikvision', '/101', '/102')];
  const streams = {'/101?profile=1': good(3840, 2160), '/102?profile=2': good(640, 360), '/101': good(3840, 2160), '/102': good(640, 360)};
  const camera = makeCamera({links, streams});
  assert.strictEqual((await camera.test()).reason, '');
  assert.deepStrictEqual(camera.log, ['find', 'open /101?profile=1', 'open /102?profile=2', 'hold /101?profile=1 /102?profile=2']);
});
test('and tried when it listed one, or two that are the same size', async () => {
  for (const size of [null, good(3840, 2160)]) {
    const links = [link('/101?profile=1'), link('/x'), ...usual('hikvision', '/101', '/102')];
    const camera = makeCamera({links, streams: {'/101?profile=1': good(3840, 2160), '/x': size || undefined, '/101': good(3840, 2160), '/102': good(640, 360)}});
    const result = await camera.test();
    assert.strictEqual(path(result.motion.url), '/102');
  }
});

test('nothing more is tried on a port that does not answer', async () => {
  const foscam = {...usual('foscam', '/videoMain')[0], url: 'rtsp://cam:88/videoMain'};
  const camera = makeCamera({links: [...usual('hikvision', '/h1', '/h2'), ...usual('dahua', '/d1'), foscam],
    streams: {'/h1': {reason: 'no_answer'}, '/videoMain': good(1920, 1080)}});
  assert.strictEqual((await camera.test()).reason, '');
  assert.deepStrictEqual(camera.log.slice(0, 3), ['find', 'open /h1', 'open /videoMain']);
});

for (const [there, reason] of [[true, 'no_video'], [false, 'no_answer']]) {
  test('no video at all, with the camera there: ' + there, async () => {
    const camera = makeCamera({links: [link('/main')], find: {there}, streams: {'/main': {reason: 'no_answer'}}});
    assert.strictEqual((await camera.test()).reason, reason);
  });
}
test('no links and the camera is there', async () => {
  assert.strictEqual((await makeCamera({links: []}).test()).reason, 'no_video');
});
test('the most telling reason is given', async () => {
  const camera = makeCamera({links: [link('/a'), link('/b'), link('/c')],
    streams: {'/a': {reason: 'not_found'}, '/b': {reason: 'unsupported'}, '/c': {reason: 'not_found'}}});
  assert.strictEqual((await camera.test()).reason, 'unsupported');
});
test('a reason from find', async () => {
  const camera = makeCamera({links: [], find: {reason: 'address'}});
  assert.strictEqual((await camera.test()).reason, 'address');
  assert.strictEqual((await camera.test({address: 'my camera'})).reason, 'address');
  assert.deepStrictEqual(camera.log, ['find']);
});

test('a recorder: the small stream of each camera, four at a time', async () => {
  const links = [];
  const streams = {};
  for (let i = 1; i <= 9; i++) {
    links.push(link('/' + i + 'main', i, {width: 3840, height: 2160, name: 'Camera ' + i}), link('/' + i + 'sub', i, {width: 640, height: 360, name: 'sub'}));
    streams['/' + i + 'sub'] = i === 9 ? {reason: 'no_picture'} : good(640, 360, {delay: 10});
  }
  const camera = makeCamera({links, streams});
  const result = await camera.test();
  assert.strictEqual(result.reason, '');
  assert.strictEqual(camera.most, 4);
  assert.strictEqual(camera.log.filter((line) => line.includes('main')).length, 0);
  assert.strictEqual(result.cameras.length, 9);
  assert.deepStrictEqual(result.cameras[1], {source: 2, name: 'Camera 2', picture: 'data:640', links: ['rtsp://cam/2main', 'rtsp://cam/2sub']});
  assert.deepStrictEqual(result.cameras[8], {source: 9, name: 'Camera 9', picture: '', links: ['rtsp://cam/9main', 'rtsp://cam/9sub']});
});

test('a recorder that refuses the login gets one try', async () => {
  const camera = makeCamera({links: [1, 2, 3, 4, 5].map((i) => link('/' + i, i)),
    streams: Object.fromEntries([1, 2, 3, 4, 5].map((i) => ['/' + i, {reason: 'login'}]))});
  assert.strictEqual((await camera.test()).reason, 'login');
  assert.deepStrictEqual(camera.log, ['find', 'open /1']);
});

test('a stream that names no source is not another camera', async () => {
  const camera = makeCamera({links: [link('/main'), link('/sub', null)], streams: {'/main': good(1920, 1080), '/sub': good(640, 360)}});
  const result = await camera.test();
  assert.deepStrictEqual([result.cameras, path(result.record.url), path(result.motion.url)], [undefined, '/main', '/sub']);
  const picked = await camera.test({source: 1});
  assert.strictEqual(path(picked.motion.url), '/sub');
});
test('cameras of a recorder that there was no time to list', async () => {
  const camera = makeCamera({links: [link('/1', 1), link('/2', 2)], find: {sources: 16}, streams: {'/1': good(640, 360), '/2': good(640, 360)}});
  const result = await camera.test();
  assert.deepStrictEqual([result.cameras.length, result.missing], [2, 14]);
});
test('a recorder of which only one camera was listed in time is still one', async () => {
  const camera = makeCamera({links: [link('/1', 1)], find: {sources: 16}, streams: {'/1': good(640, 360)}});
  assert.strictEqual((await camera.test()).cameras.length, 1);
});

test('the camera picked from a recorder', async () => {
  const camera = makeCamera({links: [link('/1main', 1), link('/2main', 2), link('/2sub', 2)],
    streams: {'/1main': good(3840, 2160), '/2main': good(1920, 1080), '/2sub': good(640, 360)}});
  const result = await camera.test({source: 2});
  assert.deepStrictEqual([path(result.record.url), path(result.motion.url)], ['/2main', '/2sub']);
  assert.ok(!camera.log.includes('open /1main'));
  assert.strictEqual(camera.sent[0].source, '2');
});

test('a small stream of another view is passed over', async () => {
  const camera = makeCamera({links: [link('/main'), link('/other'), link('/sub')],
    streams: {'/main': good(3840, 2160), '/other': good(640, 360), '/sub': good(1280, 720)},
    hold: (paths) => ({view: paths[1] === '/other' ? 'different' : 'same'})});
  const result = await camera.test();
  assert.deepStrictEqual([path(result.motion.url), result.alone], ['/sub', '']);
});
test('and with no other, one stream does both jobs', async () => {
  const camera = makeCamera({links: [link('/main'), link('/other')], streams: {'/main': good(3840, 2160), '/other': good(640, 360)},
    hold: () => ({view: 'different'})});
  const result = await camera.test();
  assert.deepStrictEqual([result.motion === result.record, result.alone, result.gap], [true, 'view', 30]);
});

test('two streams that will not stay up together', async () => {
  const camera = makeCamera({links: [link('/main'), link('/sub')], streams: {'/main': good(3840, 2160), '/sub': good(640, 360)},
    hold: (paths) => paths.length === 2 ? {reason: 'camera_error', failed: 1, key_frame_gap: 0} : {key_frame_gap: 60}});
  const result = await camera.test();
  assert.deepStrictEqual([result.reason, result.motion === result.record, result.alone, result.gap], ['', true, 'hold', 60]);
  assert.strictEqual(camera.log[camera.log.length - 1], 'hold /main');
});
test('a stream that will not stay up at all', async () => {
  const camera = makeCamera({links: [link('/main')], streams: {'/main': good(3840, 2160)}, hold: () => ({reason: 'no_answer', failed: 0})});
  assert.strictEqual((await camera.test()).reason, 'no_answer');
});

test('time up with a picture in hand', async () => {
  const camera = makeCamera({links: [link('/main'), link('/slow')], streams: {'/main': good(3840, 2160), '/slow': good(640, 360, {delay: 5000})}});
  const result = await camera.test({limit: 60});
  assert.deepStrictEqual([result.reason, path(result.record.url), result.motion === result.record, result.alone], ['', '/main', true, 'time']);
  assert.strictEqual(camera.aborted, 1);
});
test('time up without one', async () => {
  const camera = makeCamera({links: [link('/slow')], streams: {'/slow': good(640, 360, {delay: 5000})}});
  assert.strictEqual((await camera.test({limit: 40})).reason, 'no_picture');
});

test('every stream that was opened is in the result', async () => {
  const camera = makeCamera({links: [link('/main'), link('/bad'), link('/sub')],
    streams: {'/main': good(3840, 2160), '/bad': {reason: 'no_picture'}, '/sub': good(640, 360)}});
  const result = await camera.test();
  assert.deepStrictEqual(result.streams.map((stream) => path(stream.url) + stream.reason), ['/main', '/badno_picture', '/sub']);
});

// Two that the person picked
const pair = async (options, picked = ['/main', '/sub']) => {
  const camera = makeCamera({links: [], ...options});
  const [record, motion] = picked.map((name) => ({url: 'rtsp://cam' + name, width: 640, height: 360}));
  const result = await testPair({record, motion: picked[0] === picked[1] ? record : motion, username: 'admin', password: PASSWORD, signal: new AbortController().signal,
    post: camera.post});
  return [camera, result];
};
test('a picked pair is held together, with the login', async () => {
  const [camera, result] = await pair({});
  assert.deepStrictEqual(result, {reason: '', gap: 30});
  assert.deepStrictEqual(camera.sent, [{step: 'hold', urls: ['rtsp://cam/main', 'rtsp://cam/sub'], username: 'admin', password: PASSWORD}]);
});
test('one stream picked for both jobs', async () => {
  const [camera] = await pair({}, ['/main', '/main']);
  assert.deepStrictEqual(camera.log, ['hold /main']);
});
test('a picked pair that shows different things', async () => {
  assert.strictEqual((await pair({hold: () => ({view: 'different'})}))[1].reason, 'view');
});
test('a picked pair that does not stay up together', async () => {
  assert.strictEqual((await pair({hold: () => ({reason: 'no_answer', failed: 1})}))[1].reason, 'hold');
});

test('Stop', async () => {
  const camera = makeCamera({links: [link('/main')], streams: {'/main': good(3840, 2160, {delay: 5000})}});
  const stop = new AbortController();
  setTimeout(() => stop.abort(), 30);
  await assert.rejects(camera.test({signal: stop.signal}), {name: 'AbortError'});
  assert.strictEqual(camera.aborted, 1);
  await assert.rejects(camera.test({signal: stop.signal}), {name: 'AbortError'});
});
test('a request that fails', async () => {
  const camera = makeCamera({links: [link('/main'), link('/sub')], streams: {'/main': good(3840, 2160), '/sub': new Error('403')}});
  await assert.rejects(camera.test(), {message: '403'});
});

test('progress, without the login', async () => {
  const camera = makeCamera({links: [link('/main'), link('/sub')], streams: {'/main': good(3840, 2160), '/sub': good(640, 360)}});
  await camera.test({address: 'rtsp://joe:s%40cret@cam/main', username: '', password: ''});
  assert.deepStrictEqual(camera.steps.map((step) => step.step + ' ' + step.state),
      ['find run', 'find done', 'open run', 'open done', 'open run', 'open done', 'hold run', 'hold done']);
  assert.ok(!/cret|p@ss/.test(JSON.stringify(camera.steps)), JSON.stringify(camera.steps));
});

(async () => {
  let failed = 0;
  for (const [name, fn] of tests) {
    try {
      await fn();
      console.log('  ok ' + name);
    } catch (e) {
      console.error('  FAIL ' + name);
      console.error('    ' + e.message);
      failed++;
    }
  }
  console.log('\n' + (tests.length - failed) + ' passed, ' + failed + ' failed');
  process.exit(failed ? 1 : 0);
})();
