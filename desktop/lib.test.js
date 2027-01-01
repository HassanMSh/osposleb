'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');

const {
  DEFAULT_SETTINGS,
  PRINT_KINDS,
  createPrinter,
  isLocalShopAddress,
  isProgressFromCurrentBoot,
  isHttpUrl,
  nextShopPowerState,
  nextZoom,
  normalizeSettings,
  parseShopProgress,
  progressSincePress,
  resolvePrintJob,
  runsWithoutSandbox,
  shopTaskArguments,
  sameOrigin,
  validateShopAddress,
  zoomKeyAction
} = require('./lib');
const { scripts, build } = require('./package.json');
const fs = require('node:fs');
const path = require('node:path');

test('a new press ignores the record that was already in the file', () => {
  const closed = { state: 'closed', time: 100 };
  const stateAt = (progress, now, launchFailed) => nextShopPowerState(progressSincePress(progress, closed), 101, now, true, launchFailed);
  assert.equal(stateAt({ state: 'closed', time: 100 }, 101, true), 'open-failed');
  assert.equal(stateAt({ state: 'closed', time: 100 }, 101, false), 'starting');
  assert.equal(stateAt({ state: 'closed', time: 100 }, 121, false), 'open-failed');
  assert.equal(stateAt({ state: 'open', time: 103 }, 103, false), 'open');
  assert.equal(stateAt(null, 105, false), 'starting');
});

test('default settings use the local shop address and no printers', () => {
  assert.deepEqual(normalizeSettings(), DEFAULT_SETTINGS);
});

test('shop addresses accept HTTP and HTTPS only', () => {
  assert.equal(validateShopAddress(' http://localhost:8080/ '), 'http://localhost:8080/');
  assert.equal(validateShopAddress('https://shop.example/pos'), 'https://shop.example/pos');
  assert.throws(() => validateShopAddress('file:///tmp/shop'), /HTTP or HTTPS/);
  assert.throws(() => validateShopAddress('ftp://shop.example/'), /HTTP or HTTPS/);
  assert.throws(() => validateShopAddress('https://cashier:secret@shop.example/'), /username or password/);
  assert.throws(() => validateShopAddress(''), /shop address/);
});

test('receipt and label use their selected system printer names', () => {
  const settings = { receiptPrinter: 'receipt-queue', labelPrinter: 'label-queue' };
  const printers = [{ name: 'receipt-queue' }, { name: 'label-queue' }];

  assert.deepEqual(resolvePrintJob('receipt', settings, printers), {
    kind: 'receipt', silent: true, printerName: 'receipt-queue'
  });
  assert.deepEqual(resolvePrintJob('label', settings, printers), {
    kind: 'label', silent: true, printerName: 'label-queue'
  });
});

test('other printing always opens the system dialog without a printer target', () => {
  assert.deepEqual(resolvePrintJob('other', {}, []), {
    kind: 'other', silent: false, printerName: ''
  });
});

test('a missing or removed selected printer is an error and never falls back', () => {
  assert.throws(() => resolvePrintJob('receipt', {}, []), /No receipt printer is selected/);
  assert.throws(
    () => resolvePrintJob('label', { labelPrinter: 'old-label' }, [{ name: 'receipt-queue' }]),
    /old-label.*not available/
  );
});

test('new print kinds are added through the shared kind map', () => {
  assert.deepEqual(Object.keys(PRINT_KINDS), ['receipt', 'label', 'other']);
  assert.equal(PRINT_KINDS.receipt.printerSetting, 'receiptPrinter');
  assert.equal(PRINT_KINDS.label.printerSetting, 'labelPrinter');
  assert.throws(() => resolvePrintJob('toString', {}, []), /Unknown print kind/);
});

test('URL helpers accept only web URLs and compare origins', () => {
  assert.equal(isHttpUrl('http://localhost/'), true);
  assert.equal(isHttpUrl('https://example.test/shop'), true);
  assert.equal(isHttpUrl('file:///tmp/shop'), false);
  assert.equal(sameOrigin('http://localhost/sales', 'http://localhost/items'), true);
  assert.equal(sameOrigin('http://localhost/', 'https://localhost/'), false);
  assert.equal(sameOrigin('invalid', 'http://localhost/'), false);
});

test('shutdown is enabled only for plain HTTP on the three local shop hosts', () => {
  for (const address of ['http://localhost/', 'http://127.0.0.1/', 'http://[::1]/', 'http://localhost:8080/']) {
    assert.equal(isLocalShopAddress(address), true, address);
  }
  for (const address of [
    'http://192.168.1.10/',
    'https://localhost/',
    'http://localhost.evil.test/',
    'http://localhost./',
    'file:///localhost/',
    'invalid'
  ]) {
    assert.equal(isLocalShopAddress(address), false, address);
  }
});

test('shop task arguments use only the two fixed task names', () => {
  assert.deepEqual(shopTaskArguments('query', 'close'), ['/query', '/tn', 'OSPOS close shop']);
  assert.deepEqual(shopTaskArguments('query', 'open'), ['/query', '/tn', 'OSPOS open shop']);
  assert.deepEqual(shopTaskArguments('run', 'close'), ['/run', '/tn', 'OSPOS close shop']);
  assert.deepEqual(shopTaskArguments('run', 'open'), ['/run', '/tn', 'OSPOS open shop']);
  assert.throws(() => shopTaskArguments('delete', 'close'), /Unknown shop task action/);
  assert.throws(() => shopTaskArguments('run', 'custom'), /Unknown shop task action/);
});

test('shop progress accepts only the exact states and one-line format', () => {
  assert.deepEqual(parseShopProgress('{"state":"closed","time":1798770000}\n'), { state: 'closed', time: 1798770000 });
  assert.deepEqual(parseShopProgress('{"state":"closing","time":1}'), { state: 'closing', time: 1 });
  for (const state of ['closing', 'closed', 'refused', 'failed', 'starting', 'open']) {
    assert.deepEqual(parseShopProgress(`{"state":"${state}","time":42}`), { state, time: 42 });
  }
  for (const contents of [
    '',
    '{"state":"closing","time":1798770000}\nextra',
    '{ "state":"closing","time":1798770000}',
    '{"time":1798770000,"state":"closing"}',
    '{"state":"unknown","time":1798770000}',
    '{"state":"closed","time":"1798770000"}',
    '{"state":"closed","time":1798770000000}',
    null,
    5
  ]) {
    assert.equal(parseShopProgress(contents), null, String(contents));
  }
});

test('shutdown state ignores old progress and changes to fresh progress later', () => {
  const oldClosed = { state: 'closed', time: 97 };
  assert.equal(nextShopPowerState(oldClosed, 100, 101), 'closing');
  assert.equal(nextShopPowerState(oldClosed, 100, 120), 'no-answer');
  assert.equal(nextShopPowerState({ state: 'closed', time: 98 }, 100, 101), 'closed');
  assert.equal(nextShopPowerState({ state: 'refused', time: 101 }, 100, 101), 'refused');
  assert.equal(nextShopPowerState(null, 100, 100, false, true), 'no-answer');
  assert.equal(nextShopPowerState(null, 100, 119, true), 'starting');
  assert.equal(nextShopPowerState(null, 100, 120, true), 'open-failed');
  assert.equal(nextShopPowerState({ state: 'failed', time: 101 }, 100, 101, true), 'open-failed');
  assert.equal(nextShopPowerState({ state: 'open', time: 101 }, 100, 101, true), 'open');
});

test('startup closed progress must be from after this PC booted', () => {
  assert.equal(isProgressFromCurrentBoot({ state: 'closed', time: 103 }, 200, 98), true);
  assert.equal(isProgressFromCurrentBoot({ state: 'failed', time: 104 }, 200, 98), true);
  assert.equal(isProgressFromCurrentBoot({ state: 'closed', time: 100 }, 200, 100), false);
  assert.equal(isProgressFromCurrentBoot({ state: 'open', time: 190 }, 200, 100), false);
  assert.equal(isProgressFromCurrentBoot(null, 200, 100), false);
});

test('zoom changes round to one decimal and stay within the supported range', () => {
  assert.equal(nextZoom(0.96, 0.1), 1.1);
  assert.equal(nextZoom(1.01, 0.02), 1);
  assert.equal(nextZoom(1.95, 0.1), 2);
  assert.equal(nextZoom(0.5, -0.1), 0.5);
});

test('zoom keys require Ctrl and ignore AltGr and Meta', () => {
  assert.equal(zoomKeyAction({ control: true, key: '+', type: 'keyDown' }), 'in');
  assert.equal(zoomKeyAction({ control: true, key: '=', type: 'keyDown' }), 'in');
  assert.equal(zoomKeyAction({ control: true, key: '-', type: 'keyDown' }), 'out');
  assert.equal(zoomKeyAction({ control: true, key: '0', type: 'keyDown' }), 'reset');
  assert.equal(zoomKeyAction({ control: true, key: '٠', code: 'Digit0', shift: false }), 'reset');
  assert.equal(zoomKeyAction({ control: true, key: '0', code: 'Numpad0' }), 'reset');
  assert.equal(zoomKeyAction({ control: true, key: 'Insert', code: 'Numpad0' }), null);
  assert.equal(zoomKeyAction({ control: true, key: '٠', code: 'Digit0', shift: true }), null);
  assert.equal(zoomKeyAction({ control: false, key: '+' }), null);
  assert.equal(zoomKeyAction({ control: true, alt: true, key: '+' }), null);
  assert.equal(zoomKeyAction({ control: true, meta: true, key: '+' }), null);
  assert.equal(zoomKeyAction({ control: true, key: 'p' }), null);
});

function printerWith(overrides = {}) {
  const sent = [];
  const questions = [];
  const print = createPrinter({
    getSettings: () => ({ receiptPrinter: 'receipt-queue', labelPrinter: 'label-queue' }),
    getPrinters: async () => [{ name: 'receipt-queue' }, { name: 'label-queue' }],
    send: async (page, job) => { sent.push(job); },
    askRetry: async (page, message) => { questions.push(message); return false; },
    ...overrides
  });
  return { print, sent, questions };
}

test('two requests from one page while a job is open print once', async () => {
  const { print, sent } = printerWith();
  const page = {};
  await Promise.all([print(page, 'receipt'), print(page, 'receipt')]);
  assert.equal(sent.length, 1);
  await print(page, 'receipt');
  assert.equal(sent.length, 2);
});

test('receipts and labels from two pages keep their own printers', async () => {
  const { print, sent } = printerWith();
  await Promise.all([print({}, 'receipt'), print({}, 'label')]);
  assert.deepEqual(sent.map((job) => job.printerName).sort(), ['label-queue', 'receipt-queue']);
});

test('a missing printer sends nothing and rejects', async () => {
  const { print, sent, questions } = printerWith({ getPrinters: async () => [{ name: 'label-queue' }] });
  await assert.rejects(print({}, 'receipt'), /not available/);
  assert.equal(sent.length, 0);
  assert.equal(questions.length, 1);
});

test('a failed job is sent again only after the person asks', async () => {
  let attempts = 0;
  const send = async () => { if (++attempts === 1) throw new Error('paper'); };
  await assert.rejects(printerWith({ send }).print({}, 'receipt'), /paper/);
  assert.equal(attempts, 1);

  attempts = 0;
  assert.equal(await printerWith({ send, askRetry: async () => true }).print({}, 'receipt'), true);
  assert.equal(attempts, 2);
});

test('Linux refuses to run without the sandbox and Windows is not checked', () => {
  assert.equal(runsWithoutSandbox('linux', true), true);
  assert.equal(runsWithoutSandbox('linux', false), false);
  assert.equal(runsWithoutSandbox('win32', true), false);
});

test('the Linux build adds no launch switches and the Windows build command is unchanged', () => {
  assert.deepEqual(build.linux.executableArgs, []);
  assert.equal(scripts['build:linux'], 'electron-builder --linux AppImage --x64');
  assert.equal(scripts.build, 'electron-builder --win nsis --x64');
});

test('the settings page does not name Windows, because it is also used on Linux', () => {
  const page = fs.readFileSync(path.join(__dirname, 'settings.html'), 'utf8');
  assert.doesNotMatch(page, /Windows/);
});

test('the local closed page and its isolated preload are packaged', () => {
  for (const file of ['closed.html', 'closed.js', 'closed-preload.js']) {
    assert.ok(build.files.includes(file), `${file} is missing from build.files`);
  }
});
