'use strict';

// The Add camera page itself, on a stand-in for the document: which camera's
// links go with which login when someone goes back, or when a reply is late.
//
// node tests/js/add-camera-page.test.js

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const web = path.join(__dirname, '../../web');

class Element {
  constructor(tag = '') {
    Object.assign(this, {tag, dataset: {}, children: [], hidden: false, disabled: false, textContent: '', value: '', className: '', handlers: {}, parts: {}});
  }
  addEventListener(type, handler) {
    this.handlers[type] = handler;
  }
  fire(type) {
    return this.handlers[type]({preventDefault() {}});
  }
  querySelector(name) {
    return this.parts[name] = this.parts[name] || new Element(name);
  }
  replaceChildren(...children) {
    this.children = children;
  }
  append(...children) {
    this.children.push(...children);
  }
  get firstElementChild() {
    return this.querySelector('first');
  }
  setAttribute() {}
  removeAttribute() {}
  insertBefore() {}
  focus() {}
  select() {}
  submit() {
    this.sent = Object.fromEntries(this.children.map((input) => [input.name, input.value]));
  }
}

const stream = (host, name, width, height) => ({url: 'rtsp://' + host + '/' + name, width, height, fps: 10, codec: 'h264', bits: 8, gap: 10, picture: 'data:', reason: ''});
function camera(host) {
  const streams = [stream(host, 'main', 1920, 1080), stream(host, 'sub', 640, 360)];
  return {reason: '', record: streams[0], motion: streams[0], small: false, alone: 'hold', gap: 10, streams};
}

function load() {
  const elements = {};
  const back = new Element();
  const page = {tests: [], pairs: [], posted: []};
  const id = (name) => elements[name] = elements[name] || new Element();
  const selected = {'input[name=cameraRecording]:checked': {value: 'Always'}};
  const document = {
    getElementById: id,
    createElement: (tag) => new Element(tag),
    querySelector: (name) => selected[name] = selected[name] || new Element(name),
    querySelectorAll: (name) => name === '[data-back]' ? [back] : [],
  };
  const window = {matchMedia: () => ({matches: false, addEventListener() {}}), addEventListener() {}, scrollTo() {}};
  const ctx = vm.createContext({document, window, console, URLSearchParams, AbortController, setTimeout, clearTimeout,
    addCameraTexts: {}, addedCameras: [],
    fetch: async (url, {body}) => {
      page.posted.push(Object.fromEntries(body));
      return {ok: true, status: 200, json: async () => ({cameras: [], id: 5, name: 'Camera', reason: '', message: ''})};
    }});
  for (const file of ['js/stream-rule.js', 'js/camera-test.js', 'js/add-camera.js']) vm.runInContext(fs.readFileSync(path.join(web, file), 'utf8'), ctx);
  ctx.testCamera = () => new Promise((resolve) => page.tests.push(resolve));
  ctx.testPair = () => new Promise((resolve) => page.pairs.push(resolve));
  vm.runInContext(fs.readFileSync(path.join(web, 'skins/classic/views/js/add_camera.js'), 'utf8'), ctx);
  const settle = () => new Promise((resolve) => setTimeout(resolve, 0));
  return {...page, page, id, back, settle, async check(host, password) {
    id('cameraAddress').value = host;
    id('cameraUsername').value = 'admin';
    id('cameraPassword').value = password;
    id('cameraConnect').fire('submit');
    page.tests.pop()(camera(host));
    await settle();
  }};
}

const tests = {
  async 'the full form gets the links that were tested'() {
    const {id, check} = load();
    await check('10.0.0.1', 'one');
    id('cameraFullForm').fire('click');
    assert.strictEqual(id('cameraFull').sent['addCamera[record]'], 'rtsp://10.0.0.1/main');
  },
  async 'but not those of the camera before the one that was typed'() {
    const {id, check, back} = load();
    await check('10.0.0.1', 'one');
    back.fire('click');
    id('cameraAddress').value = '10.0.0.2';
    id('cameraPassword').value = 'two';
    id('cameraFullForm').fire('click');
    const sent = id('cameraFull').sent;
    assert.deepStrictEqual([sent['addCamera[record]'], sent['addCamera[motion]'], sent['addCamera[password]']], ['rtsp://10.0.0.2/', '', 'two']);
  },
  async 'a late answer about one camera does not change the next'() {
    const {id, check, back, page, settle} = load();
    await check('10.0.0.1', 'one');
    id('cameraRetry').fire('click');
    back.fire('click');
    await check('10.0.0.2', 'two');
    page.pairs.pop()({reason: '', gap: 10});
    await settle();
    id('cameraDetails').fire('submit');
    await settle();
    const saved = page.posted.filter((one) => one.step === 'save')[0];
    assert.deepStrictEqual([saved.record, saved.password], ['rtsp://10.0.0.2/main', 'two']);
  },
  async 'an answer in time does'() {
    const {id, check, page, settle} = load();
    await check('10.0.0.1', 'one');
    id('cameraRetry').fire('click');
    page.pairs.pop()({reason: '', gap: 10});
    await settle();
    id('cameraDetails').fire('submit');
    await settle();
    assert.strictEqual(page.posted.filter((one) => one.step === 'save')[0].motion, 'rtsp://10.0.0.1/sub');
  },
};

(async () => {
  let failed = 0;
  for (const [name, fn] of Object.entries(tests)) {
    try {
      await fn();
      console.log('  ok ' + name);
    } catch (e) {
      console.error('  FAIL ' + name + '\n    ' + e.message);
      failed++;
    }
  }
  process.exit(failed ? 1 : 0);
})();
