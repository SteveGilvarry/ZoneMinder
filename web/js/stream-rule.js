'use strict';

// Chooses which of a camera's streams to record and which to use for motion.
// A plain browser script, exported for tests/js/stream-rule.test.js.
//
// streams: what each one sent when it was opened, {url, source, reason, width,
//   height, fps, codec, bits, view}. source is the lens or recorder channel, or
//   null when it is not known. view is 'different' once its picture has turned
//   out to show something else than the recorded one.
// pasted: the one of them that the person gave a link to. It is recorded
//   whatever else there is.
//
// Returns {record, motion, small}. motion is the same stream as record when no
// other one will do. small says that the camera offered nothing of 1280 or more.
// {ask: true} means the streams are of several cameras and the person must pick
// one, and {reason: 'no_picture'} that no stream worked.
function chooseStreams(streams, pasted) {
  const longSide = (s) => Math.max(s.width, s.height);
  const shortSide = (s) => Math.min(s.width, s.height);
  const pixels = (s) => s.width * s.height;
  const compressed = (s) => (s.codec === 'h264' || s.codec === 'hevc' ? 1 : 0);
  const source = (s) => (s.source === undefined || s.source === null ? '' : String(s.source));

  const working = streams.filter((s) => s.reason === '');
  if (pasted ? !working.includes(pasted) : !working.length) return {reason: 'no_picture'};
  if (!pasted && new Set(working.map(source).filter((x) => x !== '')).size > 1) return {ask: true};

  const record = pasted || [...working].sort((a, b) =>
    pixels(b) - pixels(a) || compressed(b) - compressed(a) || b.fps - a.fps)[0];

  // Motion detection reads 8-bit pictures and needs a few of them a second
  const usable = working.filter((s) => s !== record &&
    (source(s) === source(record) || source(s) === '' || source(record) === '') &&
    pixels(s) < pixels(record) && s.fps >= 3 && s.bits === 8 && shortSide(s) >= 64 && s.view !== 'different');
  const smallest = (list) => list.sort((a, b) =>
    pixels(a) - pixels(b) || compressed(b) - compressed(a) || b.fps - a.fps)[0];
  const largest = (list) => list.sort((a, b) =>
    pixels(b) - pixels(a) || compressed(b) - compressed(a) || b.fps - a.fps)[0];

  // A long side of 640 to 1280 shows a person well enough and costs little
  const motion = smallest(usable.filter((s) => longSide(s) >= 640 && longSide(s) <= 1280)) ||
    largest(usable.filter((s) => longSide(s) < 640 && shortSide(s) >= 240)) ||
    smallest(usable.filter((s) => longSide(s) > 1280)) ||
    record;
  return {record, motion, small: longSide(record) < 1280};
}

if (typeof module !== 'undefined' && module.exports) {
  module.exports = {chooseStreams};
}
