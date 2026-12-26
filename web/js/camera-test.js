'use strict';

/* global chooseStreams */

// Tests a camera before it is added: finds its streams, opens them, and picks
// the one to record and the one to use for motion. web/ajax/camera_test.php
// does the work of each step. A plain browser script that needs
// web/js/stream-rule.js, exported for tests/js/camera-test.test.js.

// What was typed or pasted as the camera's address, taken apart:
// {host, port, url, username, password}, or null if it is not an address.
// url is a link to a stream, without its login, or '' if only a camera was
// named. People paste the address of the camera's web page as well, and that
// names a camera.
function splitCameraAddress(text) {
  const [, scheme, rest] = text.trim().match(/^(?:([a-z][a-z0-9+.-]*):\/\/)?(.*)$/is);
  const protocol = (scheme || 'rtsp').toLowerCase();
  if (!['rtsp', 'rtsps', 'http', 'https'].includes(protocol)) return null;

  const parts = (at) => {
    const [, authority, path] = rest.slice(at + 1).match(/^([^/?#]*)(.*)$/s);
    const [, host, port] = authority.match(/^(\[[0-9a-f:.]+\]|[a-z0-9_](?:[a-z0-9._-]*))(?::(\d{1,5}))?$/i) ||
      authority.match(/^([0-9a-f]*:[0-9a-f:.]*:[0-9a-f:.]*)$/i) || [];
    if (!host || Number(port) > 65535) return null;
    return {login: rest.slice(0, Math.max(at, 0)), authority, path, host: host.replace(/^\[|\]$/g, ''), port: Number(port || 0)};
  };
  // The login ends at the last @ before the path. But a password pasted as it
  // is can hold a / or a # too, and then it ends at the last @ of all. That is
  // so when what follows looks more like the address of a camera.
  const likely = (found) => !found ? 0 : /^[\d.]+$|:/.test(found.host) ? 3 : found.host.includes('.') ? 2 : 1;
  const usual = parts(rest.split(/[/?#]/)[0].lastIndexOf('@'));
  const last = parts(rest.lastIndexOf('@'));
  const found = likely(last) > likely(usual) ? last : usual;
  if (!found) return null;

  const decode = (part) => {
    try {
      return decodeURIComponent(part);
    } catch {
      return part; // a % that is part of the password
    }
  };
  const colon = found.login.indexOf(':');
  const page = found.path.split(/[?#]/)[0];
  const link = page.length > 1 && !/\.(aspx?|html?|php)$/i.test(page);
  return {
    host: found.host,
    port: found.port,
    url: link ? protocol + '://' + found.authority + found.path : '',
    username: decode(colon < 0 ? found.login : found.login.slice(0, colon)),
    password: colon < 0 ? '' : decode(found.login.slice(colon + 1)),
  };
}

// Tests the camera at an address. Resolves to:
//   reason   '' when it can be added, or why not. See web/ajax/camera_test.php,
//            and no_video when the camera is there but shows no video.
//   record, motion   the streams, each what opening it gave with url, source,
//            name and picture. They are the same one if one does both jobs.
//   alone    why it does: 'only' (there is no other that will do), 'view' (the
//            other shows something else), 'hold' (they do not stay up together)
//            or 'time' (there was no time left to try). '' if there are two.
//   small    true if the camera offered nothing of 1280 or more
//   gap      the most frames between key frames
//   streams  every stream that was opened, for the person to pick from
// or, for a recorder, to {reason: '', cameras: [{source, name, picture,
// links}], missing}. missing is how many more cameras it has that there was no time to
// list. Call it again with the source that the person picks.
//
// post(fields, signal) sends one request and returns a promise of the reply.
// onStep({step, state, done, total, reason}) is told about progress: step is
// find, open or hold, and state is run, then done or failed.
// It rejects when post does, and with an AbortError when signal is aborted.
async function testCamera({address, username = '', password = '', source = null, post, signal, onStep = () => {}, limit = 45000}) {
  const at = splitCameraAddress(address);
  if (!at) return {reason: 'address'};
  const login = username || password ? {username, password} : {username: at.username, password: at.password};

  // One controller ends the request in progress, for Stop and for time up
  const controller = new AbortController();
  let timeUp = false;
  const stop = () => controller.abort();
  if (signal) {
    if (signal.aborted) stop();
    signal.addEventListener('abort', stop);
  }
  let timer = setTimeout(() => {
    timeUp = true;
    stop();
  }, limit);

  const ask = async (fields) => {
    if (controller.signal.aborted) throw Object.assign(new Error('Stopped'), {name: 'AbortError'});
    return await post({...fields, ...login}, controller.signal);
  };
  // Null when time ran out
  const askInTime = async (fields) => {
    try {
      return await ask(fields);
    } catch (error) {
      if (timeUp && !(signal && signal.aborted)) return null;
      stop(); // the other requests are of no use any more
      throw error;
    }
  };

  const opened = [];
  let total = 0;
  const open = async (link) => {
    onStep({step: 'open', state: 'run', done: opened.length, total});
    const reply = await askInTime({step: 'open', url: link.url});
    if (!reply) return null;
    const stream = {...link, ...reply};
    opened.push(stream);
    onStep({step: 'open', state: reply.reason ? 'failed' : 'done', done: opened.length, total, reason: reply.reason});
    return stream;
  };
  const openAll = async (links, atOnce) => {
    const waiting = [...links];
    const worker = async () => {
      while (waiting.length && !timeUp && !opened.some((stream) => stream.reason === 'login')) await open(waiting.shift());
    };
    await Promise.all(Array.from({length: Math.min(atOnce, links.length)}, worker));
  };

  try {
    onStep({step: 'find', state: 'run'});
    const found = await askInTime({step: 'find', host: at.host, port: at.port, url: at.url, source: source === null ? '' : String(source)});
    if (!found || found.reason) {
      const reason = found ? found.reason : 'no_answer';
      onStep({step: 'find', state: 'failed', reason});
      return {reason};
    }
    onStep({step: 'find', state: 'done', total: found.links.length});

    const pasted = found.links.find((link) => link.from === 'pasted');
    // A link of an unknown source is not another camera
    const sources = [...new Set(found.links.map((link) => link.source))].filter((x) => x !== null);
    const cameras = Math.max(sources.length, found.sources || 0);
    if (!pasted && source === null && sources.length && cameras > 1) {
      clearTimeout(timer); // the limit is for one camera
      timer = null;
      return await listCameras(found.links, sources, cameras - sources.length);
    }
    const links = source === null ? found.links : found.links.filter((link) => link.source === null || String(link.source) === String(source));
    total = links.length;
    await openStreams(links);
    return await chooseAndHold(found, pasted);
  } finally {
    clearTimeout(timer);
    if (signal) signal.removeEventListener('abort', stop);
  }

  // A picture of each camera of a recorder, from its smallest stream
  async function listCameras(links, sources, missing) {
    const smallest = sources.map((wanted) => links.filter((link) => link.source === wanted)
        .reduce((a, b) => (b.width * b.height || Infinity) <= (a.width * a.height || Infinity) ? b : a));
    total = smallest.length;
    // The first by itself, so that a wrong password is tried once
    await open(smallest[0]);
    await openAll(smallest.slice(1), 4);
    const refused = opened.find((stream) => stream.reason === 'login');
    if (refused) return {reason: 'login'};
    return {reason: '', missing, cameras: sources.map((wanted) => ({
      source: wanted,
      name: links.find((link) => link.source === wanted).name,
      picture: (opened.find((stream) => stream.source === wanted) || {}).picture || '',
      links: links.filter((link) => link.source === wanted).map((link) => link.url),
    }))};
  }

  // One at a time until there is a picture. That shows that the login is right
  // and, where the brand was not known, which brand it is.
  async function openStreams(links) {
    const host = (link) => link.url.split('/')[2];
    let waiting = [...links];
    while (waiting.length && !timeUp) {
      const link = waiting.shift();
      const stream = await open(link);
      if (!stream || stream.reason === 'login') return;
      if (stream.reason === '') {
        const usual = waiting.filter((other) => other.from === 'brand' && (link.from !== 'brand' || other.brand === link.brand));
        const listed = waiting.filter((other) => other.from !== 'brand');
        total = opened.length + listed.length;
        await openAll(listed, 2);
        // The usual links lead to the same streams as the ones a camera lists,
        // so they are only of use when it did not list a large and a small one
        const sizes = new Set(opened.filter((other) => other.reason === '').map((other) => other.width * other.height));
        if (sizes.size < 2) {
          total = opened.length + usual.length;
          await openAll(usual, 2);
        }
        return;
      }
      if (stream.reason === 'no_answer') waiting = waiting.filter((other) => host(other) !== host(link));
      if (stream.reason === 'not_found' && link.from === 'brand') waiting = waiting.filter((other) => other.brand !== link.brand);
      total = opened.length + waiting.length;
    }
  }

  async function chooseAndHold(found, pastedLink) {
    if (opened.some((stream) => stream.reason === 'login')) return {reason: 'login'};
    const pasted = pastedLink && opened.find((stream) => stream.url === pastedLink.url);
    if (pastedLink ? !pasted || pasted.reason : !opened.some((stream) => stream.reason === '')) {
      return {reason: whyNone(found, pasted ? [pasted] : opened)};
    }

    let alone = 'only';
    while (true) {
      const choice = chooseStreams(opened, pasted);
      if (choice.ask || choice.reason) return {reason: 'failed'}; // links of one source only get here
      const {record, small} = choice;
      const motion = alone === 'hold' ? record : choice.motion;
      const result = {reason: '', record, motion, small, gap: 0, alone: motion === record ? alone : '', streams: opened};

      onStep({step: 'hold', state: 'run'});
      const urls = motion === record ? [record.url] : [record.url, motion.url];
      const held = timeUp ? null : await askInTime({step: 'hold', urls});
      if (!held) {
        onStep({step: 'hold', state: 'failed', reason: 'time'});
        return {...result, motion: record, alone: 'time'};
      }
      onStep({step: 'hold', state: held.reason ? 'failed' : 'done', reason: held.reason});
      if (urls.length === 1) return held.reason ? {reason: held.reason} : {...result, gap: held.key_frame_gap};
      if (held.reason) {
        alone = 'hold';
      } else if (held.view === 'different') {
        motion.view = 'different';
        alone = 'view';
      } else {
        return {...result, gap: held.key_frame_gap};
      }
    }
  }

  // The reason that says most about why no stream worked
  function whyNone(found, streams) {
    const reasons = streams.map((stream) => stream.reason);
    const telling = ['camera_error', 'unsupported', 'no_picture', 'failed', 'address', 'not_found'].find((reason) => reasons.includes(reason));
    if (telling) return telling;
    if (timeUp) return 'no_picture';
    return found.there ? 'no_video' : 'no_answer';
  }
}

// Holds the streams that the person picked open together. They may be the same
// one. Resolves to {reason, gap}: '' if they will do, 'hold' if they do not
// stay up together, or 'view' if they show different things.
async function testPair({record, motion, username, password, post, signal}) {
  const urls = motion === record ? [record.url] : [record.url, motion.url];
  const held = await post({step: 'hold', urls, username, password}, signal);
  return {reason: held.reason ? 'hold' : held.view === 'different' ? 'view' : '', gap: held.key_frame_gap || 0};
}

if (typeof module !== 'undefined' && module.exports) {
  module.exports = {splitCameraAddress, testCamera, testPair};
}
