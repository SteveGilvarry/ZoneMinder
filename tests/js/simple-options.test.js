'use strict';

// What the simple Options pages work out about their fields: what has changed,
// what is posted, which rows apply and what to ask before saving.
//
// node tests/js/simple-options.test.js

const assert = require('assert');
const {changedOptions, postedOptions, optionApplies, optionQuestions} = require('../../web/js/simple-options.js');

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
const field = (name, saved, value, requires = '') => ({name, saved, value, requires});
const names = (fields) => fields.map((one) => one.name);

test('a changed option', () => {
  const fields = [field('ZM_WEB_TITLE', 'a', 'b'), field('ZM_URL', 'x', 'x')];
  assert.deepStrictEqual(names(changedOptions(fields, {})), ['ZM_WEB_TITLE']);
});
test('a line end in the database may be of another kind', () => {
  assert.deepStrictEqual(changedOptions([field('ZM_TEXT', 'a\r\nb', 'a\nb')], {}), []);
});

const email = (on, to = 'me@example.com', when = 'motion') => [
  field('ZM_OPT_EMAIL', '0', on),
  field('rule[email]', 'motion', when, 'ZM_OPT_EMAIL=1'),
  field('rule[email_to]', 'me@example.com', to, 'ZM_OPT_EMAIL=1;rule[email]=motion'),
  field('ZM_FROM_EMAIL', '', '', 'ZM_OPT_EMAIL=1'),
];
test('a row applies when what it needs is set', () => {
  const fields = email('0');
  assert.strictEqual(optionApplies(fields[0], fields, {}), true);
  assert.strictEqual(optionApplies(fields[1], fields, {}), false);
  assert.strictEqual(optionApplies(email('1')[1], email('1'), {}), true);
});
test('and not when that does not apply itself', () => {
  const fields = [field('ZM_A', '0', '0'), field('ZM_B', '1', '1', 'ZM_A=1'), field('ZM_C', '', '', 'ZM_B=1')];
  assert.strictEqual(optionApplies(fields[2], fields, {}), false);
});
test('what is needed can be on another page', () => {
  const field1 = field('ZM_C', '', '', 'ZM_B=1');
  assert.strictEqual(optionApplies(field1, [field1], {ZM_B: '1'}), true);
  assert.strictEqual(optionApplies(field1, [field1], {ZM_B: '0'}), false);
});
test('a change in a row that does not apply is not one', () => {
  assert.deepStrictEqual(changedOptions(email('0', 'you@example.com'), {}), []);
});

test('only what changed is posted', () => {
  const fields = [field('ZM_WEB_TITLE', 'a', 'b'), field('ZM_URL', 'x', 'x')];
  assert.deepStrictEqual(names(postedOptions(fields, {})), ['ZM_WEB_TITLE']);
});
test('turning emails on posts the rule too, or nothing would send them', () => {
  assert.deepStrictEqual(names(postedOptions(email('1'), {})), ['ZM_OPT_EMAIL', 'rule[email]', 'rule[email_to]']);
  assert.deepStrictEqual(names(changedOptions(email('1'), {})), ['ZM_OPT_EMAIL']);
});
test('so does another address', () => {
  const fields = email('1', 'you@example.com');
  fields[0].saved = '1';
  assert.deepStrictEqual(names(postedOptions(fields, {})), ['ZM_OPT_EMAIL', 'rule[email]', 'rule[email_to]']);
});
test('another mail server does not touch the rule', () => {
  const fields = email('1');
  fields[0].saved = '1';
  fields[3].value = 'zm@example.com';
  assert.deepStrictEqual(names(postedOptions(fields, {})), ['ZM_FROM_EMAIL']);
});

const asks = (...args) => optionQuestions([field(...args)]);
test('turning the login off asks first', () => {
  assert.deepStrictEqual(asks('ZM_OPT_USE_AUTH', '1', '0'), [{text: 'AskLogin'}]);
  assert.deepStrictEqual(asks('ZM_OPT_USE_AUTH', '0', '1'), []);
});
test('so does a lower disk limit, or a first one', () => {
  assert.deepStrictEqual(asks('rule[disk][2]', '95', '80'), [{text: 'AskDisk'}]);
  assert.deepStrictEqual(asks('rule[disk][2]', '0', '95'), [{text: 'AskDisk'}]);
  assert.deepStrictEqual(asks('rule[disk][2]', '80', '95'), []);
  assert.deepStrictEqual(asks('rule[disk][2]', '80', '0'), []);
});
test('and a shorter age, with how many recordings that is', () => {
  assert.deepStrictEqual(asks('rule[age]', '0', '30'), [{text: 'AskAge', days: 30}]);
  assert.deepStrictEqual(asks('rule[age]', '90', '30'), [{text: 'AskAge', days: 30}]);
  assert.deepStrictEqual(asks('rule[age]', '30', '90'), []);
  assert.deepStrictEqual(asks('rule[age]', '30', '0'), []);
});
test('two disks are one question', () => {
  assert.strictEqual(optionQuestions([field('rule[disk][1]', '95', '80'), field('rule[disk][2]', '95', '80')]).length, 1);
});

process.exit(failed ? 1 : 0);
