'use strict';

const DEFAULT_SETTINGS = Object.freeze({
  shopAddress: 'http://localhost/',
  receiptPrinter: '',
  labelPrinter: ''
});

const PRINT_KINDS = Object.freeze({
  receipt: Object.freeze({ printerSetting: 'receiptPrinter', silent: true }),
  label: Object.freeze({ printerSetting: 'labelPrinter', silent: true }),
  other: Object.freeze({ printerSetting: null, silent: false })
});

const SHOP_TASKS = Object.freeze({
  close: 'OSPOS close shop',
  open: 'OSPOS open shop'
});

/** Returns whether the address is plain HTTP on one of the local shop hosts. */
function isLocalShopAddress(value) {
  try {
    const address = new URL(value);
    return address.protocol === 'http:'
      && !address.username
      && !address.password
      && ['localhost', '127.0.0.1', '[::1]'].includes(address.hostname.toLowerCase());
  } catch {
    return false;
  }
}

/** Returns the fixed arguments passed to schtasks for a supported shop task. */
function shopTaskArguments(action, task) {
  if (!['query', 'run'].includes(action) || !Object.hasOwn(SHOP_TASKS, task)) {
    throw new Error('Unknown shop task action.');
  }

  return [action === 'query' ? '/query' : '/run', '/tn', SHOP_TASKS[task]];
}

/** Parses only the single-line progress format written by shop-tasks. */
function parseShopProgress(contents) {
  if (typeof contents !== 'string') return null;

  const match = /^\{"state":"(closing|closed|refused|failed|starting|open)","time":([0-9]{1,12})\}\r?\n?$/.exec(contents);
  if (!match) return null;

  return { state: match[1], time: Number(match[2]) };
}

/** Returns the record that counts for a new press: null while the file still holds the record from before it. */
function progressSincePress(progress, before) {
  return progress && before && progress.state === before.state && progress.time === before.time ? null : progress;
}

/** Returns the screen state for fresh progress, a failed task launch, or a 20 second wait. */
function nextShopPowerState(progress, pressedAt, now, opening = false, launchFailed = false) {
  const fresh = progress && progress.time >= pressedAt - 2;
  if (fresh) {
    if (progress.state === 'failed' && opening) return 'open-failed';
    return progress.state;
  }

  if (opening && launchFailed) return 'open-failed';
  if (launchFailed || now - pressedAt >= 20) return opening ? 'open-failed' : 'no-answer';
  return opening ? 'starting' : 'closing';
}

/** Returns whether closed progress was written after this Windows session started. */
function isProgressFromCurrentBoot(progress, now, uptime) {
  if (!progress || !['closed', 'failed'].includes(progress.state)) return false;
  return progress.time > now - uptime;
}

function validateShopAddress(value) {
  if (typeof value !== 'string' || value.trim() === '') {
    throw new Error('Enter the shop address. | أدخل عنوان المتجر.');
  }

  let address;
  try {
    address = new URL(value.trim());
  } catch {
    throw new Error('Enter a valid shop address. | أدخل عنوانًا صحيحًا للمتجر.');
  }

  if (!['http:', 'https:'].includes(address.protocol) || address.username || address.password) {
    throw new Error('The shop address must use HTTP or HTTPS and must not contain a username or password. | يجب أن يبدأ العنوان بـ http أو https ومن دون اسم مستخدم أو كلمة مرور.');
  }

  return address.href;
}

function normalizeSettings(settings = {}) {
  if (!settings || typeof settings !== 'object' || Array.isArray(settings)) {
    throw new Error('Settings must be an object.');
  }

  return {
    shopAddress: validateShopAddress(settings.shopAddress ?? DEFAULT_SETTINGS.shopAddress),
    receiptPrinter: typeof settings.receiptPrinter === 'string' ? settings.receiptPrinter : '',
    labelPrinter: typeof settings.labelPrinter === 'string' ? settings.labelPrinter : ''
  };
}

function resolvePrintJob(kind, settings, printers) {
  const definition = Object.hasOwn(PRINT_KINDS, kind) ? PRINT_KINDS[kind] : null;
  if (!definition) {
    throw new Error('Unknown print kind.');
  }

  if (!definition.printerSetting) {
    return { kind, silent: false, printerName: '' };
  }

  const printerName = settings[definition.printerSetting];
  if (!printerName) {
    throw new Error(kind === 'label'
      ? 'No label printer is selected. Choose one in Printer settings. | لم يتم اختيار طابعة الملصقات. اخترها من إعدادات الطابعة.'
      : 'No receipt printer is selected. Choose one in Printer settings. | لم يتم اختيار طابعة الإيصالات. اخترها من إعدادات الطابعة.');
  }

  if (!printers.some((printer) => printer.name === printerName)) {
    throw new Error(`The printer "${printerName}" is not available. | الطابعة "${printerName}" غير متوفرة.`);
  }

  return { kind, silent: true, printerName };
}

/**
 * Returns a print function that sends one job per page at a time.
 * A second request from the same page while one is open joins the first, so one action never prints twice.
 * A failed job is sent again only when the person asks for it.
 *
 * getSettings() returns the saved settings, getPrinters(page) the printers installed on the computer,
 * send(page, job) resolves once the job was sent, and askRetry(page, message) says whether to try again.
 */
function createPrinter({ getSettings, getPrinters, send, askRetry }) {
  const openJobs = new Map();

  async function run(page, kind) {
    for (;;) {
      try {
        const needsPrinter = Object.hasOwn(PRINT_KINDS, kind) && PRINT_KINDS[kind].printerSetting;
        const job = resolvePrintJob(kind, getSettings(), needsPrinter ? await getPrinters(page) : []);
        await send(page, job);
        return true;
      } catch (error) {
        if (!await askRetry(page, error.message)) throw error;
      }
    }
  }

  return function print(page, kind) {
    if (!Object.hasOwn(PRINT_KINDS, kind)) return Promise.reject(new Error('Unknown print kind.'));
    if (!openJobs.has(page)) {
      openJobs.set(page, run(page, kind).finally(() => openJobs.delete(page)));
    }
    return openJobs.get(page);
  };
}

function isHttpUrl(value) {
  try {
    return ['http:', 'https:'].includes(new URL(value).protocol);
  } catch {
    return false;
  }
}

function sameOrigin(first, second) {
  try {
    return new URL(first).origin === new URL(second).origin;
  } catch {
    return false;
  }
}

/** Rounds a zoom change to one decimal place and keeps it between 0.5 and 2. */
function nextZoom(current, amount) {
  const rounded = Math.round((current + amount) * 10) / 10;
  return Math.min(2, Math.max(0.5, rounded));
}

/** Returns the zoom action for a supported Ctrl key press. */
function zoomKeyAction(input) {
  if (!input || !input.control || input.alt || input.meta) return null;

  if (input.key === '+' || input.key === '=') return 'in';
  if (input.key === '-') return 'out';
  if (input.key === '0' || (input.code === 'Digit0' && !input.shift)) return 'reset';

  return null;
}

/**
 * Says whether the app was started on Linux with Chromium's sandbox turned off.
 * The AppImage start script turns it off by itself on computers that block user namespaces.
 */
function runsWithoutSandbox(platform, noSandboxSwitch) {
  return platform === 'linux' && noSandboxSwitch;
}

module.exports = {
  DEFAULT_SETTINGS,
  PRINT_KINDS,
  SHOP_TASKS,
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
};
