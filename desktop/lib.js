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
  createPrinter,
  isHttpUrl,
  nextZoom,
  normalizeSettings,
  resolvePrintJob,
  runsWithoutSandbox,
  sameOrigin,
  validateShopAddress,
  zoomKeyAction
};
