'use strict';

/* global csrfMagicName, csrfMagicToken */

// The simple Options pages and the search: rows that depend on another, the bar
// that says what is not saved yet, and the questions before a save that deletes
// something. Only what was changed is posted. Used by views/_options_simple.php,
// tested in tests/js/simple-options.test.js.
//
// A field here is {name, saved, value, requires}. elsewhere has the values that
// rows need of options that are not on the page.

// requires is a list such as ZM_OPT_EMAIL=1;rule[email]=motion
function optionApplies(field, fields, elsewhere) {
  return field.requires.split(';').filter(Boolean).every((condition) => {
    const at = condition.indexOf('=');
    const name = condition.slice(0, at).trim();
    const needed = fields.find((one) => one.name === name);
    if (!needed) return elsewhere[name] === condition.slice(at + 1).trim();
    return needed.value === condition.slice(at + 1).trim() && optionApplies(needed, fields, elsewhere);
  });
}

function changedOptions(fields, elsewhere) {
  const same = (text) => text.replace(/\r\n/g, '\n');
  return fields.filter((field) => same(field.value) !== same(field.saved) && optionApplies(field, fields, elsewhere));
}

// The filter that sends the emails is made from these three together
function postedOptions(fields, elsewhere) {
  const changed = changedOptions(fields, elsewhere);
  const email = ['ZM_OPT_EMAIL', 'rule[email]', 'rule[email_to]'];
  if (!changed.some((field) => email.includes(field.name))) return changed;
  return fields.filter((field) => changed.includes(field) || (email.includes(field.name) && optionApplies(field, fields, elsewhere)));
}

// What to ask before saving these changes
function optionQuestions(changed) {
  const questions = [];
  const lower = (field) => Number(field.value) > 0 && (!Number(field.saved) || Number(field.value) < Number(field.saved));
  if (changed.some((field) => field.name === 'ZM_OPT_USE_AUTH' && field.value === '0')) questions.push({text: 'AskLogin'});
  if (changed.some((field) => field.name.startsWith('rule[disk]') && lower(field))) questions.push({text: 'AskDisk'});
  const age = changed.find((field) => field.name === 'rule[age]' && lower(field));
  if (age) questions.push({text: 'AskAge', days: Number(age.value)});
  return questions;
}

function initSimpleOptions(form) {
  const texts = JSON.parse(form.dataset.texts);
  const elsewhere = JSON.parse(form.dataset.values);
  const text = (key, values = {}) => texts[key].replace(/\{(\w+)\}/g, (all, name) => values[name] ?? all);
  const valueOf = (control) => control.type === 'checkbox' ? (control.checked ? '1' : '0') : control.value;
  const rows = [...form.querySelectorAll('.option')].flatMap((row) => {
    const control = row.querySelector('.control :is(input:not([type=hidden]), select, textarea)');
    if (!control) return [];
    const locked = 'locked' in row.dataset;
    return [{row, control, locked, saved: control.dataset.saved ?? valueOf(control),
      name: control.name.replace(/^newConfig\[(\w+)\]$/, '$1'), requires: row.dataset.requires || ''}];
  });
  const fields = () => rows.map(({name, saved, requires, control}) => ({name, saved, requires, value: valueOf(control)}));
  const enable = ({row, control}, on) => {
    control.disabled = !on;
    row.querySelectorAll('.control input[type=hidden]').forEach((hidden) => hidden.disabled = !on);
  };
  const bar = form.querySelector('#optionsSave');
  const restart = document.getElementById('optionsRestart');
  const test = form.querySelector('#testEmail');
  let leaving = false;

  function refresh() {
    const now = fields();
    rows.forEach((one, i) => {
      if (one.locked) return;
      const applies = optionApplies(now[i], now, elsewhere);
      if (form.dataset.hide) one.row.hidden = !applies;
      else enable(one, applies);
    });
    const count = changedOptions(now, elsewhere).length;
    bar.hidden = !count;
    bar.querySelector('[role=status]').textContent = count ? text(count === 1 ? 'Change' : 'Changes', {count}) : '';
    if (restart) restart.hidden = count > 0;
    if (test) test.disabled = count > 0;
  }

  async function ask(step, values = {}) {
    const body = new URLSearchParams({view: 'request', request: 'options', step, ...values});
    if (typeof csrfMagicToken !== 'undefined') body.set(csrfMagicName, csrfMagicToken);
    const response = await fetch('?', {method: 'POST', body, credentials: 'same-origin'});
    const answer = await response.json();
    if (answer.result !== 'Ok') throw new Error(answer.message);
    return answer;
  }

  form.addEventListener('input', refresh);
  form.addEventListener('change', (event) => {
    // The links in emails need an address that works, and the one in use does
    const url = rows.find((one) => one.name === 'ZM_URL');
    if (event.target.name === 'newConfig[ZM_OPT_EMAIL]' && event.target.checked && url && !url.locked && !url.control.value) {
      url.control.value = location.origin + location.pathname;
    }
    refresh();
  });
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const changed = changedOptions(fields(), elsewhere);
    if (!changed.length || leaving) return;
    leaving = true;
    for (const question of optionQuestions(changed)) {
      let message = text(question.text);
      if (question.days) {
        const {count} = await ask('count', {days: question.days}).catch(() => ({}));
        if (count === 0) continue;
        message = count ? text('AskAge', {count, days: question.days}) : text('AskAgeUnknown', {days: question.days});
      }
      if (!confirm(message)) {
        leaving = false;
        return;
      }
    }
    const posted = postedOptions(fields(), elsewhere).map((field) => field.name);
    rows.forEach((one) => enable(one, posted.includes(one.name)));
    form.submit();
  });
  form.querySelector('#optionsUndo').addEventListener('click', () => {
    rows.forEach(({control, saved}) => {
      if (control.type === 'checkbox') control.checked = saved === '1';
      else control.value = saved;
    });
    refresh();
    form.querySelector('.option:not([hidden]) :is(input:not([type=hidden]), select, textarea):not(:disabled)')?.focus();
  });
  form.addEventListener('click', (event) => {
    const button = event.target.closest('[data-show]');
    if (!button) return;
    const input = document.getElementById(button.dataset.show);
    input.type = input.type === 'password' ? 'text' : 'password';
    [button.textContent, button.dataset.hideText] = [button.dataset.hideText, button.textContent];
  });
  if (test) {
    test.addEventListener('click', async () => {
      const status = test.nextElementSibling;
      test.disabled = true;
      status.textContent = text('TestSending');
      const {sent} = await ask('test_email').catch(() => ({}));
      status.innerHTML = text(sent ? 'TestSent' : 'TestFailed');
      refresh();
    });
  }
  window.addEventListener('beforeunload', (event) => {
    if (!leaving && changedOptions(fields(), elsewhere).length) event.preventDefault();
  });
  // The page can come back from the browser's memory as it was when it was left
  window.addEventListener('pageshow', (event) => {
    if (event.persisted) location.reload();
  });
  refresh();
}

if (typeof module !== 'undefined') module.exports = {changedOptions, postedOptions, optionApplies, optionQuestions};
else initSimpleOptions(document.getElementById('simpleOptions'));
