'use strict';

// The Add buttons open the Add camera page. An address found by the network
// scan still opens the full form, which it fills in.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

let failed = 0;
function test(name, fn) {
  try {
    fn();
    console.log('  ok ' + name);
  } catch (e) {
    console.error('  FAIL ' + name);
    console.error('    ' + e.message);
    failed++;
  }
}

function load(file, allowed) {
  const went = [];
  const alerts = [];
  const stub = new Proxy(function() {}, {
    get: (target, key) => (key === 'length' ? 0 : key === Symbol.toPrimitive ? () => '' : stub),
    apply: () => stub,
  });
  const ctx = {
    $j: stub, console, document: {forms: {}}, getCookie: () => '', setCookie() {}, setInterval() {},
    consoleRefreshTimeout: 0, showDonatePopup: false, icons: {}, thisUrl: 'index.php', zmAuth: {},
    user: {Monitors: allowed}, alert: (message) => alerts.push(message),
    window: {location: {assign: (url) => went.push(url)}},
  };
  vm.createContext(ctx);
  vm.runInContext(fs.readFileSync(path.join(__dirname, '../../web/skins/classic/views/js', file), 'utf8'), ctx);
  return {ctx, went, alerts};
}

test('the console Add button opens the Add camera page', () => {
  const {ctx, went} = load('console.js', 'Create');
  ctx.addMonitor({});
  assert.deepStrictEqual(went, ['?view=add_camera']);
});

test('the console Add button still needs the Create permission', () => {
  const {ctx, went, alerts} = load('console.js', 'Edit');
  ctx.addMonitor({});
  assert.deepStrictEqual([went, alerts.length], [[], 1]);
});

test('the Add button of the network scan opens the Add camera page', () => {
  const {ctx, went} = load('add_monitors.js', 'Create');
  ctx.addMonitor({getAttribute: () => null});
  assert.deepStrictEqual(went, ['?view=add_camera']);
});

process.exit(failed ? 1 : 0);
