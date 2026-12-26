'use strict';

/* global addCameraTexts, addedCameras, splitCameraAddress, testCamera, testPair, cameraFields, cameraAddedAs, cameraAtHost, cameraSummary, streamFacts, chooseStreams,
   csrfMagicName, csrfMagicToken */

// The Add camera page. The login that was typed stays in the two fields and in
// the requests of this page. It is never put in the address bar, in Technical
// details or in what is shown.

(function() {
  const id = (name) => document.getElementById(name);
  if (!id('cameraColumns')) return;

  const field = {address: id('cameraAddress'), username: id('cameraUsername'), password: id('cameraPassword'), name: id('cameraName')};
  let stopper = null; // ends the test that is running
  let tested = null; // what testCamera() gave
  let picked = null; // the streams in use, {record, motion, gap}, and why
  let cameras = null; // the cameras of a recorder, while adding from it
  let missing = 0;
  let found = []; // cameras on the network
  let foundName = ''; // the name of the one that was picked there
  let left = 'connect';
  let technical = [];

  // Texts are only ever put in as text, never as HTML
  function text(key, values = {}) {
    return (addCameraTexts[key] || key).replace(/\{(\w+)\}/g, (all, name) => name in values ? values[name] : all);
  }
  function put(element, value) {
    element.textContent = value;
    element.hidden = !value;
  }
  function make(tag, options = {}, ...children) {
    const element = Object.assign(document.createElement(tag), options);
    element.append(...children);
    return element;
  }
  const say = (value) => id('cameraStatus').textContent = value;

  // On a phone there is one column. The part that matters most comes first in
  // the document as well, so that what is read and what is seen agree.
  const phone = window.matchMedia('(max-width: 700px)');
  function arrange() {
    const [leftSide, rightSide] = ['leftSide', 'rightSide'].map((name) => document.querySelector('.' + name));
    const first = phone.matches && (left === 'details' || (left === 'connect' && !id('cameraAddressError').textContent && !id('cameraLoginError').textContent &&
      !document.querySelector('[data-right=found]').hidden));
    const columns = id('cameraColumns');
    if ((columns.firstElementChild === rightSide) !== first) columns.insertBefore(first ? rightSide : leftSide, first ? leftSide : rightSide);
  }
  phone.addEventListener('change', arrange);

  function show(leftPart, rightPart) {
    left = leftPart;
    id('cameraColumns').dataset.left = leftPart;
    document.querySelectorAll('[data-left], [data-right]').forEach((element) => {
      if (element === id('cameraColumns')) return;
      element.hidden = element.dataset.left ? element.dataset.left !== leftPart : element.dataset.right !== rightPart;
    });
    id('cameraFoot').hidden = leftPart === 'checking';
    const details = technical.join('\n');
    id('cameraTechnical').hidden = !details || leftPart === 'checking';
    id('cameraTechnical').open = false;
    id('cameraTechnical').querySelector('pre').textContent = details;
    arrange();
  }

  function wrong(input, error, message, also = []) {
    put(error, message);
    for (const one of [input, ...also]) {
      if (message) one.setAttribute('aria-invalid', 'true');
      else one.removeAttribute('aria-invalid');
    }
  }
  function clearWrong() {
    wrong(field.address, id('cameraAddressError'), '');
    wrong(field.username, id('cameraLoginError'), '', [field.password]);
    wrong(field.name, id('cameraNameError'), '');
    put(id('cameraSaveError'), '');
    id('cameraAddressHelp').hidden = id('cameraLoginHelp').hidden = false;
  }

  async function post(request, fields, signal) {
    const body = new URLSearchParams({view: 'request', request});
    if (typeof csrfMagicToken !== 'undefined') body.set(csrfMagicName, csrfMagicToken);
    for (const [name, value] of Object.entries(fields)) {
      if (Array.isArray(value)) value.forEach((one) => body.append(name + '[]', one));
      else body.set(name, value);
    }
    const reply = await fetch('?', {method: 'POST', body, signal, credentials: 'same-origin'});
    if (reply.status === 401 || reply.status === 403) throw new Error(text('Expired'));
    if (!reply.ok) throw new Error(text('OtherFailed') + ' (' + reply.status + ')');
    const answer = await reply.json();
    if (answer.result === 'Error') throw new Error(answer.message);
    return answer;
  }

  // Connect

  function resetConnect({another = false, again = false} = {}) {
    id('cameraAnother').hidden = !another;
    id('cameraAddressHelp').textContent = text('AddressHelp');
    id('cameraLoginHelp').textContent = text(another && (field.username.value || field.password.value) ? 'LoginKept' : 'LoginHelp');
    id('cameraCheck').textContent = text(again ? 'CheckAgain' : 'Check');
  }

  function showPassword(visible) {
    field.password.type = visible ? 'text' : 'password';
    id('cameraShowPassword').textContent = text(visible ? 'Hide' : 'Show');
    id('cameraShowPassword').setAttribute('aria-pressed', String(visible));
  }

  // A login pasted in the link goes to its own fields, where it is hidden
  function moveLogin() {
    const at = splitCameraAddress(field.address.value);
    if (!at) return null;
    if (at.username || at.password) {
      if (!field.username.value && !field.password.value) {
        field.username.value = at.username;
        field.password.value = at.password;
      }
      const host = at.host.includes(':') ? '[' + at.host + ']' : at.host;
      field.address.value = at.url || host + (at.port ? ':' + at.port : '');
    }
    return at;
  }

  // The address that is shown, which never has a login in it
  const shownAddress = () => {
    const at = splitCameraAddress(field.address.value);
    return at ? at.host + (at.port ? ':' + at.port : '') : '';
  };

  function fill() {
    const username = field.username.value;
    const values = {address: shownAddress(), username: text(username ? 'Username' : 'NoUsername', {username}),
      loggedIn: text(username ? 'LoggedIn' : 'NoUsername', {username})};
    document.querySelectorAll('[data-fill]').forEach((element) => element.textContent = values[element.dataset.fill]);
  }

  async function check(source = null) {
    if (stopper) return;
    clearWrong();
    if (!field.address.value.trim() || !moveLogin()) {
      failAddress(field.address.value.trim() ? 'AddressWrong' : 'AddressMissing');
      return;
    }
    showPassword(false);
    technical = [];
    tested = picked = null;
    fill();
    progress({});
    id('cameraWait').textContent = text('Wait');
    const slow = setTimeout(() => id('cameraWait').textContent = text('Slow'), 20000);
    show('checking', 'empty');
    id('cameraStop').focus();

    stopper = new AbortController();
    let result = null;
    let problem = '';
    try {
      result = await testCamera({
        address: field.address.value, username: field.username.value, password: field.password.value, source,
        post: (fields, signal) => post('camera_test', fields, signal), signal: stopper.signal, onStep: progress,
      });
    } catch (error) {
      problem = error.name === 'AbortError' ? 'stopped' : error.message;
    }
    clearTimeout(slow);
    stopper = null;

    if (problem === 'stopped') {
      say(text('Stopped'));
      back();
    } else if (problem) {
      fail('failed', problem);
    } else if (result.cameras) {
      cameras = result.cameras;
      missing = result.missing;
      showCameras();
      id('cameraSeveral').focus();
    } else if (result.reason) {
      fail(result.reason);
    } else {
      tested = result;
      picked = {record: result.record, motion: result.motion, gap: result.gap, why: cameraSummary(result)};
      showDetails(source);
    }
  }

  // The steps that are shown are not quite the ones of the test: that the login
  // was right is known once a stream has opened
  function progress({step, state, reason}) {
    const steps = ['find', 'login', 'picture', 'hold'];
    const items = steps.map((name) => id('cameraSteps').querySelector('[data-step=' + name + ']'));
    if (step === 'open' && state === 'failed') technical.push('open: ' + reason);
    if ((step === 'find' || step === 'hold') && state === 'failed') technical.push(step + ': ' + reason);
    let now = 0;
    if (step === 'find') now = state === 'done' ? 1 : 0;
    if (step === 'open') now = state === 'done' ? 2 : items[1].className === 'done' ? 2 : 1;
    if (step === 'hold') now = 3;
    items.forEach((item, i) => {
      const name = i < now ? 'done' : i === now ? 'now' : '';
      if (item.className === name) return;
      item.className = name;
      if (name === 'now') {
        item.setAttribute('aria-current', 'step');
        say(item.textContent);
      } else {
        item.removeAttribute('aria-current');
      }
    });
  }

  // Back to the first step, with everything that was typed
  function back() {
    resetConnect({again: !!tested || technical.length > 0});
    tested = picked = null;
    show('connect', 'found');
    field.address.focus();
  }

  function failAddress(key) {
    resetConnect({again: true});
    wrong(field.address, id('cameraAddressError'), text(key));
    id('cameraAddressHelp').hidden = true;
    show('connect', 'found');
    field.address.focus();
  }

  function fail(reason, message = '') {
    const at = splitCameraAddress(field.address.value);
    technical.unshift(...[shownAddress(), reason, message].filter(Boolean));
    resetConnect({again: true});
    if (reason === 'address') {
      failAddress('AddressWrong');
    } else if (reason === 'login') {
      wrong(field.username, id('cameraLoginError'), text('LoginWrong'), [field.password]);
      id('cameraLoginHelp').hidden = true;
      id('cameraOwnPage').href = 'http://' + (at.host.includes(':') ? '[' + at.host + ']' : at.host) + '/';
      show('connect', 'login');
      field.password.focus();
      field.password.select();
    } else if (reason === 'no_answer' || reason === 'no_video' || reason === 'not_found') {
      wrong(field.address, id('cameraAddressError'), text(reason === 'no_answer' ? 'NoAnswer' : at.url ? 'NoLink' : 'NoVideo'));
      id('cameraAddressHelp').hidden = true;
      show('connect', reason === 'no_answer' ? 'no_answer' : 'no_video');
      field.address.focus();
    } else {
      const title = text({no_picture: 'OtherNoPicture', unsupported: 'OtherUnsupported', camera_error: 'OtherError'}[reason] || 'OtherFailed');
      id('cameraOther').textContent = message && message !== title ? title + ' ' + message : title;
      say(id('cameraOther').textContent);
      show('connect', 'other');
      id('cameraOther').focus();
    }
  }

  // Cameras on the network

  function showFound(state) {
    const list = id('cameraFound');
    id('cameraFoundTitle').textContent = text(state === 'searching' ? 'Searching' : found.length ? 'Found' : 'NoneFound');
    put(id('cameraFoundHelp'), state === 'searching' ? '' : text(found.length ? 'NotListed' : 'NoneFoundHelp'));
    id('cameraSearch').hidden = state === 'searching';
    list.hidden = !found.length;
    const all = list.dataset.all || found.length <= 6;
    list.replaceChildren(...found.slice(0, all ? undefined : 5).map((camera) => {
      const monitor = cameraAtHost(camera.address, addedCameras);
      const name = camera.name || text('Unnamed');
      const use = make('button', {type: 'button', className: monitor ? 'link' : 'button quiet small', textContent: text(monitor ? 'UseAgain' : 'Use')});
      use.setAttribute('aria-label', use.textContent + ': ' + name + ', ' + camera.address);
      use.addEventListener('click', () => {
        field.address.value = camera.address;
        foundName = camera.name;
        clearWrong();
        if (field.username.value || field.password.value) check();
        else field.username.focus();
      });
      return make('li', {}, make('div', {}, make('b', {textContent: name}), make('span', {className: 'help', textContent: camera.address})),
          make('div', {className: 'right'}, ...(monitor ? [make('span', {className: 'help', textContent: text('AddedAs', {name: monitor.name})})] : []), use));
    }));
    id('cameraShowAll').hidden = all;
    id('cameraShowAll').firstElementChild.textContent = text('ShowAll', {count: found.length});
  }

  async function search() {
    found = [];
    delete id('cameraFound').dataset.all;
    showFound('searching');
    try {
      found = (await post('add_camera', {step: 'search'})).cameras;
    } catch (error) {
      console.warn('Searching for cameras: ' + error.message);
    }
    showFound();
    arrange();
  }

  // A recorder

  function showCameras() {
    const free = cameras.filter((camera) => camera.picture && !cameraAddedAs(camera.links, addedCameras)).length;
    id('cameraSeveral').textContent = text('Several', {count: free});
    put(id('cameraMissing'), missing ? text('Missing', {count: missing}) : '');
    id('cameraMany').replaceChildren(...cameras.map((camera) => {
      const name = camera.name || text('Channel', {number: camera.source});
      const monitor = cameraAddedAs(camera.links, addedCameras);
      const below = [make('b', {textContent: name})];
      if (monitor) {
        below.push(make('span', {className: 'help', textContent: text('AddedAs', {name: monitor.name})}));
      } else if (camera.picture) {
        const use = make('button', {type: 'button', className: 'button quiet small', textContent: text('Use')});
        use.setAttribute('aria-label', use.textContent + ': ' + name);
        use.addEventListener('click', () => {
          foundName = name;
          check(camera.source);
        });
        below.push(use);
      }
      return make('div', {}, camera.picture ? make('img', {className: 'picture', src: camera.picture, alt: name}) :
        make('div', {className: 'empty', textContent: text('NoPicture')}), make('div', {className: 'below'}, ...below));
    }));
    fill();
    show('several', 'cameras');
  }

  // Name and recording

  const recording = () => document.querySelector('input[name=cameraRecording]:checked').value;
  const showRecording = () => id('cameraRecordingHelp').textContent = text(recording() === 'None' ? 'NeverHelp' : recording() + 'Help');

  function freeName(name) {
    const names = addedCameras.map((monitor) => monitor.name);
    let free = name;
    for (let i = 2; names.includes(free); i++) free = name + ' ' + i;
    return free;
  }

  function showDetails() {
    fill();
    // As Monitor.php cleans it, so that what is shown is what is saved
    const name = foundName.replace(/[^\p{L}\p{M}\p{N}_\-.():/ ]/gu, '').trim();
    field.name.value = freeName(name || text('DefaultName')).slice(0, 64);
    showRecording();
    const links = tested.streams.filter((stream) => !stream.reason).map((stream) => stream.url);
    const monitor = cameraAddedAs(links, addedCameras);
    put(id('cameraDuplicate'), monitor ? text('Duplicate', {name: monitor.name}) : '');
    id('cameraSave').textContent = text(monitor ? 'SaveAnyway' : 'Save');
    id('cameraSave').disabled = false;
    id('cameraPicking').hidden = true;
    showPicked();
    show('details', 'picture');
    say(text('Works'));
    id('cameraWorks').focus();
  }

  function showPicked() {
    const {record, motion, why} = picked;
    const size = streamFacts(record).size;
    id('cameraPicture').src = record.picture;
    id('cameraMotionPicture').hidden = motion === record;
    if (motion !== record) id('cameraMotionPicture').src = motion.picture;
    id('cameraRecords').textContent = text(why === 'small' ? 'RecordsSmall' : 'Records', {size});
    const looks = {two: 'LooksTwo', only: 'LooksOnly', view: 'LooksView', hold: 'LooksHold', time: 'LooksTime', small: 'LooksSmall', picked: 'LooksPicked'}[why];
    id('cameraLooks').textContent = text(looks, {size: streamFacts(motion).size});
    id('cameraRetry').hidden = !(why === 'hold' || why === 'time');
    id('cameraPick').hidden = tested.streams.filter((stream) => !stream.reason).length < 2;
    id('cameraUse').hidden = !id('cameraPicking').hidden;
  }

  function showPicking() {
    for (const [name, box] of [['record', id('cameraPickRecord')], ['motion', id('cameraPickMotion')]]) {
      const largest = Math.max(...tested.streams.map((stream) => stream.width * stream.height));
      box.querySelector('div').replaceChildren(...tested.streams.map((stream, i) => {
        const {size, fps, codec} = streamFacts(stream);
        // Motion detection reads pictures of 8 bits a colour
        const odd = name === 'motion' && stream.bits !== 8 && stream !== picked.record;
        const notes = [stream.reason ? text('StreamFailed') : odd ? text('StreamOdd') : text('StreamFacts', {fps, codec})];
        if (!stream.reason && name === 'motion' && stream === tested.motion) notes.push(text('StreamPicked'));
        else if (!stream.reason && name === 'motion' && stream.width * stream.height === largest) notes.push(text('StreamMost'));
        const input = make('input', {type: 'radio', name: 'cameraPick-' + name, value: i, checked: picked[name] === stream, disabled: !!stream.reason || odd});
        input.addEventListener('change', () => pick({...picked, [name]: stream}, input));
        return make('label', {className: input.disabled ? 'off' : ''}, input,
            make('span', {}, size || stream.url.replace(/^\w+:\/\/[^/]*/, ''), make('span', {className: 'help', textContent: notes.join(' ')})));
      }));
    }
  }

  // Tries what was picked at once. If it will not do, the last pair stays.
  async function pick(wanted, input) {
    const before = picked;
    let after = null;
    const boxes = document.querySelectorAll('#cameraPicking input, #cameraPicking button, #cameraRetry, #cameraPick');
    boxes.forEach((box) => box.disabled = true);
    id('cameraSave').disabled = true;
    put(id('cameraPickError'), '');
    say(text('PickTesting'));
    id('cameraSave').textContent = text('PickTesting');
    let problem = '';
    try {
      const held = await testPair({record: wanted.record, motion: wanted.motion, username: field.username.value, password: field.password.value,
        post: (fields, signal) => post('camera_test', fields, signal)});
      if (held.reason) problem = text(held.reason === 'view' ? 'PickView' : 'PickHold');
      else after = {record: wanted.record, motion: wanted.motion, gap: held.gap, why: wanted.motion === wanted.record ? 'picked' : 'two'};
    } catch (error) {
      problem = error.message;
    }
    boxes.forEach((box) => box.disabled = false);
    // Someone went back, and may be adding another camera by now
    if (left !== 'details' || picked !== before) return;
    if (after) picked = after;
    showPicked();
    showPicking();
    if (!id('cameraPicking').hidden) {
      put(id('cameraPickError'), problem);
      if (input) (document.querySelector('input[name=' + input.name + ']:checked') || input).focus();
    } else if (problem) {
      id('cameraLooks').textContent = problem;
    }
    if (!problem) say(text('Works'));
    id('cameraSave').disabled = false;
    id('cameraSave').textContent = text(id('cameraDuplicate').hidden ? 'Save' : 'SaveAnyway');
  }

  // Saving

  function fields() {
    return cameraFields({address: field.address.value, username: field.username.value, password: field.password.value,
      name: field.name.value, recording: recording(), result: picked});
  }

  async function save() {
    wrong(field.name, id('cameraNameError'), field.name.value.trim() ? '' : text('NameMissing'));
    if (!field.name.value.trim()) {
      field.name.focus();
      return;
    }
    const label = id('cameraSave').textContent;
    id('cameraSave').disabled = true;
    id('cameraSave').textContent = text('Saving');
    put(id('cameraSaveError'), '');
    const sent = fields();
    let reply;
    try {
      reply = await post('add_camera', {step: 'save', ...sent});
    } catch (error) {
      reply = {reason: 'save', message: error.message};
    }
    id('cameraSave').disabled = false;
    id('cameraSave').textContent = label;
    if (reply.reason) {
      const mb = (bytes) => String(Math.ceil(bytes / 1048576));
      put(id('cameraSaveError'), reply.reason === 'memory' ? text('NoMemory', {need: mb(reply.need), free: String(Math.floor(reply.free / 1048576))}) :
        (text('NotAdded') + ' ' + (reply.message || '')).trim());
      return;
    }

    addedCameras.push({id: reply.id, name: reply.name, links: [sent.record, sent.motion].filter(Boolean)});
    const box = id('cameraAdded');
    box.querySelector('img').src = picked.motion.picture || picked.record.picture;
    box.querySelector('h2').textContent = text('Added', {name: reply.name});
    box.querySelector('p').textContent = (text({Always: 'AddedAlways', OnMotion: 'AddedOnMotion', None: 'AddedNever'}[sent.recording]) + ' ' + reply.message).trim();
    id('cameraWatch').href = '?view=watch&mid=' + reply.id;
    box.hidden = false;
    tested = picked = null;
    foundName = '';
    technical = [];
    if (cameras) {
      showCameras();
    } else {
      field.address.value = '';
      resetConnect({another: true});
      showFound();
      show('connect', 'found');
    }
    window.scrollTo(0, 0);
    say(box.querySelector('h2').textContent);
    box.querySelector('h2').focus();
  }

  // Everything typed goes along in a form, because a link would put the
  // password in the address bar and in the web server's log
  function fullForm() {
    const form = id('cameraFull');
    moveLogin();
    form.replaceChildren(...Object.entries(fields()).map(([name, value]) => make('input', {type: 'hidden', name: 'addCamera[' + name + ']', value})));
    if (typeof csrfMagicToken !== 'undefined') form.append(make('input', {type: 'hidden', name: csrfMagicName, value: csrfMagicToken}));
    form.submit();
  }

  id('cameraConnect').addEventListener('submit', (event) => {
    event.preventDefault();
    cameras = null;
    check();
  });
  id('cameraDetails').addEventListener('submit', (event) => {
    event.preventDefault();
    if (!id('cameraSave').disabled) save();
  });
  field.address.addEventListener('input', () => foundName = '');
  id('cameraShowPassword').addEventListener('click', () => showPassword(field.password.type === 'password'));
  id('cameraStop').addEventListener('click', () => stopper && stopper.abort());
  id('cameraSearch').addEventListener('click', search);
  id('cameraShowAll').addEventListener('click', () => {
    id('cameraFound').dataset.all = '1';
    showFound();
  });
  document.querySelectorAll('[data-back]').forEach((button) => button.addEventListener('click', () => {
    cameras = null;
    technical = [];
    back();
  }));
  document.querySelectorAll('input[name=cameraRecording]').forEach((input) => input.addEventListener('change', showRecording));
  id('cameraPick').addEventListener('click', () => {
    id('cameraPicking').hidden = false;
    put(id('cameraPickError'), '');
    showPicked();
    showPicking();
    id('cameraPickRecord').querySelector('legend').focus();
  });
  id('cameraAutomatic').addEventListener('click', () => {
    picked = {record: tested.record, motion: tested.motion, gap: tested.gap, why: cameraSummary(tested)};
    id('cameraPicking').hidden = true;
    showPicked();
    id('cameraPick').focus();
  });
  // The pair that did not hold, or that there was no time for
  id('cameraRetry').addEventListener('click', () => {
    const {motion} = chooseStreams(tested.streams.filter((stream) => stream.view !== 'different'), tested.record);
    pick({...picked, motion});
  });
  id('cameraFullForm').addEventListener('click', fullForm);
  window.addEventListener('pagehide', () => stopper && stopper.abort());

  showPassword(false);
  resetConnect();
  show('connect', 'found');
  search();
})();
