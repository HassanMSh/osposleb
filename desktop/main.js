'use strict';

const { app, BrowserWindow, clipboard, dialog, Menu, net, session, shell } = require('electron');
const { execFile } = require('node:child_process');
const fs = require('node:fs/promises');
const os = require('node:os');
const path = require('node:path');
const { fileURLToPath, pathToFileURL } = require('node:url');
const {
  DEFAULT_SETTINGS,
  createPrinter,
  isLocalShopAddress,
  isProgressFromCurrentBoot,
  isHttpUrl,
  nextShopPowerState,
  nextZoom,
  normalizeSettings,
  parseShopProgress,
  progressSincePress,
  runsWithoutSandbox,
  shopTaskArguments,
  sameOrigin,
  zoomKeyAction
} = require('./lib');

const APP_ID = 'lb.ospos.till';
const SHOP_PARTITION = 'persist:ospos-till';
const RETRY_INTERVAL_MS = 3000;
const appDir = __dirname;
const waitingPage = path.join(appDir, 'waiting.html');
const settingsPage = path.join(appDir, 'settings.html');
const closedPage = path.join(appDir, 'closed.html');
const waitingPageUrl = pathToFileURL(waitingPage).href;
const lock = app.requestSingleInstanceLock();

if (!lock) {
  app.quit();
} else {
  let mainWindow = null;
  let closedWindow = null;
  let settingsWindow = null;
  let shopSettings = { ...DEFAULT_SETTINGS };
  let retryTimer = null;
  let retryGeneration = 0;
  let checkingShop = false;
  let creatingSettingsWindow = false;
  let creatingClosedWindow = false;
  let closedMode = false;
  let shopPowerLanguage = 'en';
  let shopPowerPressedAt = 0;
  let shopPowerOpening = false;
  let shopPowerLaunchFailed = false;
  let shopPowerBefore = null;
  let shopPowerLast = null;
  let startupClosedProgress = null;
  let shopTasksFound = null;
  let secondLaunchPending = false;

  app.setName('OSPOS Till');
  app.setAppUserModelId(APP_ID);
  const settingsFile = path.join(app.getPath('userData'), 'settings.json');

  app.on('second-instance', () => {
    if (closedWindow && !closedWindow.isDestroyed()) {
      closedWindow.show();
      closedWindow.focus();
      return;
    }

    if (mainWindow && !mainWindow.isDestroyed()) {
      if (mainWindow.isMinimized()) mainWindow.restore();
      mainWindow.show();
      if (settingsWindow && !settingsWindow.isDestroyed()) settingsWindow.focus();
      else mainWindow.focus();
    } else {
      secondLaunchPending = true;
    }
  });

  function isSettingsFrame(frame) {
    if (!frame || frame.parent !== null) return false;

    try {
      const url = new URL(frame.url);
      url.search = '';
      url.hash = '';
      return path.resolve(fileURLToPath(url)) === path.resolve(settingsPage);
    } catch {
      return false;
    }
  }

  /** Returns whether a main frame is the bundled closed-shop page. */
  function isClosedFrame(frame) {
    if (!frame || frame.parent !== null) return false;

    try {
      const url = new URL(frame.url);
      url.search = '';
      url.hash = '';
      return path.resolve(fileURLToPath(url)) === path.resolve(closedPage);
    } catch {
      return false;
    }
  }

  function requireSettingsFrame(event) {
    if (!isSettingsFrame(event.senderFrame)) {
      throw new Error('Settings are available only from the local settings page.');
    }
  }

  /** Refuses a closed-page request unless it came from the guarded local window. */
  function requireClosedFrame(event) {
    if (!closedMode || !isClosedFrame(event.senderFrame)) {
      throw new Error('Shop power is available only from the local closed-shop page.');
    }
  }

  /** Refuses shop power requests unless they came from the configured shop origin. */
  function requireShopFrame(event) {
    const frame = event.senderFrame;
    if (!frame || frame.parent !== null || !sameOrigin(frame.url, shopSettings.shopAddress)) {
      throw new Error('Shop power is available only from the shop.');
    }
  }

  /** Refuses shutdown calls unless they came from the main shop window and its configured origin. */
  function requireMainShopFrame(event) {
    requireShopFrame(event);
    if (!mainWindow || mainWindow.isDestroyed() || event.sender !== mainWindow.webContents) {
      throw new Error('Shop power is available only from the main shop window.');
    }
  }

  function openExternalIfWebUrl(url) {
    if (isHttpUrl(url)) {
      void shell.openExternal(url).catch(() => {});
    }
  }

  /** Sends the till focus message only while its window still has focus. */
  function sendMenuClosed(contents, window) {
    if (contents.isDestroyed() || !window || window.isDestroyed() || !window.isFocused()) return;
    contents.send('posApp:menuClosed');
  }

  /** Adds the limited edit and selection menu to a window's web contents. */
  function attachContextMenu(contents) {
    contents.on('context-menu', (event, params) => {
      event.preventDefault();

      const window = BrowserWindow.fromWebContents(contents);
      if (!window || window.isDestroyed()) return;

      let items;
      if (params.isEditable) {
        items = [
          { label: 'Cut | قص', click: () => contents.cut(), enabled: params.editFlags?.canCut ?? false },
          { label: 'Copy | نسخ', click: () => contents.copy(), enabled: params.editFlags?.canCopy ?? false },
          {
            label: 'Paste | لصق',
            click: () => contents.paste(),
            enabled: (params.editFlags?.canPaste ?? false) && clipboard.readText() !== ''
          }
        ];
      } else if (typeof params.selectionText === 'string' && params.selectionText.trim() !== '') {
        items = [{ label: 'Copy | نسخ', click: () => clipboard.writeText(params.selectionText) }];
      } else {
        sendMenuClosed(contents, window);
        return;
      }

      const menu = Menu.buildFromTemplate(items);
      if (params.isEditable) {
        menu.popup({ window });
      } else {
        menu.popup({ window, callback: () => sendMenuClosed(contents, window) });
      }
    });
  }

  function attachShopWindow(contents) {
    attachContextMenu(contents);

    const keepInShop = (event) => {
      if (sameOrigin(event.url, shopSettings.shopAddress)) return;

      event.preventDefault();
      if (event.isMainFrame) openExternalIfWebUrl(event.url);
    };

    contents.on('will-redirect', keepInShop);
    contents.on('will-frame-navigate', keepInShop);

    contents.setWindowOpenHandler(({ url }) => {
      if (sameOrigin(url, shopSettings.shopAddress)) {
        return {
          action: 'allow',
          overrideBrowserWindowOptions: {
            width: 900,
            height: 700,
            show: true,
            webPreferences: secureWebPreferences()
          }
        };
      }

      openExternalIfWebUrl(url);
      return { action: 'deny' };
    });

    contents.on('will-attach-webview', (event) => event.preventDefault());

    // Put the cashier back in the till after a label window closes.
    contents.on('did-create-window', (child) => {
      child.on('closed', () => {
        if (mainWindow && !mainWindow.isDestroyed()) focusPage(mainWindow.webContents);
      });
    });

    // Ctrl/Cmd+P and Ctrl zoom keys are handled here; F12 and every other key reach the till.
    contents.on('before-input-event', (event, input) => {
      const zoomAction = zoomKeyAction(input);
      if (zoomAction) {
        event.preventDefault();
        if (input.type === 'keyDown') {
          if (zoomAction === 'in') changeZoom(contents, 0.1);
          if (zoomAction === 'out') changeZoom(contents, -0.1);
          if (zoomAction === 'reset') setZoom(contents, 1);
        }
        return;
      }

      const key = typeof input.key === 'string' ? input.key.toLowerCase() : '';
      if (!(input.control || input.meta) || input.alt || key !== 'p') return;
      event.preventDefault();
      if (input.type === 'keyDown' && !input.isAutoRepeat) void print(contents, 'other').catch(() => {});
    });

    // Ctrl with the mouse wheel.
    contents.on('zoom-changed', (event, direction) => changeZoom(contents, direction === 'in' ? 0.1 : -0.1));

    contents.on('did-fail-load', (event, errorCode, errorDescription, validatedURL, isMainFrame) => {
      if (contents === mainWindow?.webContents && isMainFrame && errorCode !== -3 && !closedMode) {
        void showWaitingAndRetry();
      }
    });
  }

  function secureWebPreferences(preload = path.join(appDir, 'preload.js')) {
    return {
      preload,
      partition: SHOP_PARTITION,
      contextIsolation: true,
      sandbox: true,
      nodeIntegration: false,
      webSecurity: true,
      webviewTag: false
    };
  }

  function attachSettingsWindow(contents) {
    attachContextMenu(contents);

    contents.on('will-navigate', (event) => {
      let targetPath = '';
      try {
        targetPath = path.resolve(fileURLToPath(event.url));
      } catch {
        // Non-file navigation is blocked below.
      }
      if (targetPath !== path.resolve(settingsPage)) event.preventDefault();
    });
    contents.setWindowOpenHandler(({ url }) => {
      openExternalIfWebUrl(url);
      return { action: 'deny' };
    });
    contents.on('will-attach-webview', (event) => event.preventDefault());
  }

  /** Keeps the closed-shop window on its bundled page and blocks external content. */
  function attachClosedWindow(contents) {
    attachContextMenu(contents);

    contents.on('will-navigate', (event, url) => {
      if (!isClosedFrame({ parent: null, url })) event.preventDefault();
    });
    contents.on('will-redirect', (event, url, isInPlace, isMainFrame) => {
      if (isMainFrame && !isClosedFrame({ parent: null, url })) event.preventDefault();
    });
    contents.setWindowOpenHandler(() => ({ action: 'deny' }));
    contents.on('will-attach-webview', (event) => event.preventDefault());
  }

  function focusPage(contents) {
    const window = BrowserWindow.fromWebContents(contents);
    if (!window || window.isDestroyed()) return;
    window.focus();
    contents.focus();
  }

  const print = createPrinter({
    getSettings: () => shopSettings,
    getPrinters: (contents) => contents.getPrintersAsync(),
    send: (contents, job) => new Promise((resolve, reject) => {
      // Paper size and quality come from the printer's own settings in Windows or CUPS.
      // Receipts keep the margins set by the page. Labels use the whole label.
      const options = job.silent
        ? {
            silent: true,
            deviceName: job.printerName,
            usePrinterDefaultPageSize: true,
            margins: { marginType: job.kind === 'label' ? 'none' : 'default' },
            printBackground: false
          }
        : { silent: false, printBackground: false };

      contents.print(options, (success, failureReason) => {
        const cancelled = !job.silent && /cancel/i.test(failureReason || '');
        if (success || cancelled) {
          focusPage(contents);
          resolve();
        } else {
          reject(new Error(`${failureReason || 'Print job failed'}${job.printerName ? ` (${job.printerName})` : ''}`));
        }
      });
    }),
    askRetry: async (contents, message) => {
      const parent = BrowserWindow.fromWebContents(contents);
      if (!parent) return false;
      const { response } = await dialog.showMessageBox(parent, {
        type: 'error',
        title: 'OSPOS Till',
        message: 'Not sent to the printer. | لم يتم الإرسال إلى الطابعة.',
        detail: message.split(' | ').join('\n'),
        buttons: ['Try again | إعادة المحاولة', 'Close | إغلاق'],
        defaultId: 0,
        cancelId: 1,
        noLink: true
      });
      focusPage(contents);
      return response === 0;
    }
  });

  async function readSettings() {
    try {
      const contents = await fs.readFile(settingsFile, 'utf8');
      return { saved: true, settings: normalizeSettings(JSON.parse(contents)) };
    } catch {
      return { saved: false, settings: { ...DEFAULT_SETTINGS } };
    }
  }

  async function saveSettings(input) {
    const next = normalizeSettings(input);
    const printers = await mainWindow.webContents.getPrintersAsync();

    // A shop may have no label printer, so an empty choice is allowed. Printing to it shows an error.
    const missing = [next.receiptPrinter, next.labelPrinter]
      .find((name) => name && !printers.some((printer) => printer.name === name));
    if (missing) {
      throw new Error(`The printer "${missing}" is not available. | الطابعة "${missing}" غير متوفرة.`);
    }

    await fs.mkdir(path.dirname(settingsFile), { recursive: true });
    const temporaryFile = `${settingsFile}.tmp`;
    await fs.writeFile(temporaryFile, `${JSON.stringify(next, null, 2)}\n`, 'utf8');
    await fs.rename(temporaryFile, settingsFile);

    const addressChanged = next.shopAddress !== shopSettings.shopAddress;
    shopSettings = next;
    if (addressChanged) {
      retryGeneration++;
      checkingShop = false;
      clearTimeout(retryTimer);
      void startShopCheck();
    }
    return { ...shopSettings };
  }

  /** Runs one fixed Task Scheduler command without passing text through a shell. */
  function runShopTask(action, task) {
    const executable = path.win32.join(process.env.SystemRoot || 'C:\\Windows', 'System32', 'schtasks.exe');
    const args = shopTaskArguments(action, task);

    return new Promise((resolve) => {
      execFile(executable, args, { timeout: 5000, windowsHide: true }, (error) => resolve(!error));
    });
  }

  /**
   * Says whether this Windows app can show the shutdown button and start either fixed task.
   * Windows is asked once per app start, so tasks set up while the app is open count after it is restarted.
   */
  async function canShutDownShop() {
    if (process.platform !== 'win32' || !isLocalShopAddress(shopSettings.shopAddress)) return false;

    shopTasksFound ??= Promise.all([
      runShopTask('query', 'close'),
      runShopTask('query', 'open')
    ]);
    return (await shopTasksFound).every(Boolean);
  }

  /** Reads a complete progress record from the protected Windows progress folder. */
  async function readShopProgress() {
    if (process.platform !== 'win32') return null;

    const directory = process.env.ProgramData || 'C:\\ProgramData';
    try {
      return parseShopProgress(await fs.readFile(path.win32.join(directory, 'OSPOS', 'shop-progress.json'), 'utf8'));
    } catch {
      return null;
    }
  }

  /** Creates the guarded local page before the fixed task starts, then hides the shop window. */
  async function showClosedPage(language, pressedAt, before = null) {
    if (!mainWindow || mainWindow.isDestroyed()) return false;

    closedMode = true;
    retryGeneration++;
    checkingShop = false;
    clearTimeout(retryTimer);
    shopPowerLanguage = language === 'ar' ? 'ar' : 'en';
    shopPowerPressedAt = pressedAt;
    shopPowerOpening = false;
    shopPowerLaunchFailed = false;
    shopPowerBefore = before;
    shopPowerLast = null;

    if (!closedWindow || closedWindow.isDestroyed()) {
      creatingClosedWindow = true;
      closedWindow = new BrowserWindow({
        ...mainWindow.getBounds(),
        fullscreen: mainWindow.isFullScreen(),
        show: false,
        title: 'OSPOS Till',
        webPreferences: secureWebPreferences(path.join(appDir, 'closed-preload.js'))
      });
      creatingClosedWindow = false;
      closedWindow.on('closed', () => {
        closedWindow = null;
        // The fixed task goes on without the app, so closing this page closes the app.
        if (closedMode) app.quit();
      });
    }

    try {
      await closedWindow.loadFile(closedPage, { query: { language: shopPowerLanguage } });
      if (mainWindow && !mainWindow.isDestroyed()) {
        if (mainWindow.isMaximized()) closedWindow.maximize();
        mainWindow.hide();
      }
      closedWindow.show();
      closedWindow.focus();
      return true;
    } catch {
      closedMode = false;
      if (closedWindow && !closedWindow.isDestroyed()) closedWindow.close();
      return false;
    }
  }

  /** Restores the existing shop window and either checks now or resumes its normal retry loop. */
  async function returnToShop(checkNow = true) {
    closedMode = false;
    shopPowerOpening = false;
    if (closedWindow && !closedWindow.isDestroyed()) closedWindow.close();
    if (!mainWindow || mainWindow.isDestroyed()) return;

    mainWindow.show();
    await mainWindow.loadFile(waitingPage).catch(() => {});
    if (checkNow) void startShopCheck();
  }

  /** Reads progress and returns a safe display state without exposing file contents. */
  async function getClosedPageState() {
    // A read that fails while the file is being replaced keeps the last answer.
    shopPowerLast = progressSincePress(await readShopProgress(), shopPowerBefore) ?? shopPowerLast;
    const progress = shopPowerLast;
    const now = Math.floor(Date.now() / 1000);
    const state = nextShopPowerState(
      progress,
      shopPowerPressedAt,
      now,
      shopPowerOpening,
      shopPowerLaunchFailed
    );

    if (shopPowerOpening && ['closed', 'refused', 'no-answer'].includes(state)) {
      return { state: 'starting' };
    }

    if (state === 'starting') shopPowerOpening = true;
    if (state === 'open') {
      await returnToShop(true);
      return { state: 'starting' };
    }

    return {
      state,
      closedTime: state === 'closed' && progress ? progress.time : null,
      showPowerOff: state === 'closed' && progress ? now - progress.time < 90 : false
    };
  }

  /** Checks boot-time close progress only when the local shop tasks are registered. */
  async function findStartupClosedProgress() {
    if (!await canShutDownShop()) return null;

    const progress = await readShopProgress();
    const now = Date.now() / 1000;
    return isProgressFromCurrentBoot(progress, now, os.uptime()) ? progress : null;
  }

  function openSettings() {
    if (settingsWindow && !settingsWindow.isDestroyed()) {
      settingsWindow.show();
      settingsWindow.focus();
      return;
    }

    creatingSettingsWindow = true;
    settingsWindow = new BrowserWindow({
      width: 660,
      height: 700,
      minWidth: 520,
      minHeight: 580,
      resizable: true,
      title: 'OSPOS Till',
      parent: mainWindow || undefined,
      modal: false,
      webPreferences: secureWebPreferences(path.join(appDir, 'settings-preload.js'))
    });
    creatingSettingsWindow = false;
    settingsWindow.on('closed', () => { settingsWindow = null; });
    void settingsWindow.loadFile(settingsPage).catch((error) => {
      dialog.showErrorBox('Could not open printer settings | تعذر فتح إعدادات الطابعة', error.message || String(error));
    });
  }

  function installMenu() {
    const menu = Menu.buildFromTemplate([
      {
        label: 'OSPOS Till',
        submenu: [
          { label: 'Printer settings | إعدادات الطابعة', click: openSettings },
          { type: 'separator' },
          { label: 'Reload | إعادة التحميل', click: () => reloadMainWindow() },
          {
            label: 'Zoom in | تكبير',
            accelerator: 'CmdOrCtrl+Plus',
            registerAccelerator: false,
            click: () => changeZoom(mainWindow?.webContents, 0.1)
          },
          {
            label: 'Zoom out | تصغير',
            accelerator: 'CmdOrCtrl+-',
            registerAccelerator: false,
            click: () => changeZoom(mainWindow?.webContents, -0.1)
          },
          {
            label: 'Reset zoom | الحجم الأصلي',
            accelerator: 'CmdOrCtrl+0',
            registerAccelerator: false,
            click: () => setZoom(mainWindow?.webContents, 1)
          },
          { label: 'Full screen | ملء الشاشة', click: () => toggleFullScreen() },
          { type: 'separator' },
          { label: 'Quit | خروج', click: () => app.quit() }
        ]
      }
    ]);
    Menu.setApplicationMenu(menu);
  }

  function setZoom(contents, value) {
    if (!contents || contents.isDestroyed()) return;
    contents.setZoomFactor(Math.min(2, Math.max(0.5, value)));
  }

  function changeZoom(contents, amount) {
    if (!contents || contents.isDestroyed()) return;
    setZoom(contents, nextZoom(contents.getZoomFactor(), amount));
  }

  function toggleFullScreen() {
    if (mainWindow && !mainWindow.isDestroyed()) {
      mainWindow.setFullScreen(!mainWindow.isFullScreen());
    }
  }

  function reloadMainWindow() {
    if (!mainWindow || mainWindow.isDestroyed() || closedMode) return;
    if (mainWindow.webContents.getURL() === waitingPageUrl) {
      void startShopCheck();
    } else {
      mainWindow.webContents.reload();
    }
  }

  async function showWaitingAndRetry() {
    if (!mainWindow || mainWindow.isDestroyed() || closedMode) return;
    retryGeneration++;
    checkingShop = false;
    clearTimeout(retryTimer);

    if (mainWindow.webContents.getURL() !== waitingPageUrl) {
      try {
        await mainWindow.loadFile(waitingPage);
      } catch {
        // Keep retrying even if the local waiting page could not load.
      }
    }

    scheduleShopCheck(RETRY_INTERVAL_MS, retryGeneration);
  }

  function scheduleShopCheck(delay, generation = retryGeneration) {
    clearTimeout(retryTimer);
    retryTimer = setTimeout(() => {
      if (generation === retryGeneration && !closedMode) void startShopCheck();
    }, delay);
  }

  /**
   * Asks the shop for its first page and returns the status and any redirect address.
   * Uses Chromium's network code because Node's fetch ignores certificates installed on the computer,
   * so a shop server with its own certificate would never open.
   */
  function requestShopPage(address) {
    return new Promise((resolve, reject) => {
      const request = net.request({
        url: address,
        session: session.fromPartition(SHOP_PARTITION),
        // Neither send nor store cookies, so this check never replaces the saved login.
        credentials: 'omit',
        redirect: 'manual'
      });
      const timer = setTimeout(() => finish(reject, new Error('The shop did not answer.')), 2500);
      const finish = (settle, value) => {
        clearTimeout(timer);
        settle(value);
        request.abort();
      };

      request.on('redirect', (status, _method, location) => finish(resolve, { status, location }));
      request.on('response', (response) => {
        response.on('error', () => {});
        finish(resolve, { status: response.statusCode, location: '' });
      });
      request.on('error', (error) => finish(reject, error));
      request.end();
    });
  }

  async function startShopCheck() {
    if (!mainWindow || mainWindow.isDestroyed() || closedMode || checkingShop) return;
    clearTimeout(retryTimer);
    checkingShop = true;
    const generation = ++retryGeneration;
    const address = shopSettings.shopAddress;
    const startedAt = Date.now();

    try {
      const { status, location } = await requestShopPage(address);

      if (generation !== retryGeneration || address !== shopSettings.shopAddress) return;
      if (status >= 500) throw new Error('The shop is still starting.');
      if (location && !sameOrigin(new URL(location, address).href, address)) {
        throw new Error('The shop redirected to a different address.');
      }
      startupClosedProgress = null;

      try {
        await mainWindow.loadURL(address);
      } catch {
        if (generation === retryGeneration) await showWaitingAndRetry();
      }

      if (generation === retryGeneration) checkingShop = false;
    } catch {
      if (generation !== retryGeneration) return;
      checkingShop = false;
      if (startupClosedProgress) {
        const progress = startupClosedProgress;
        startupClosedProgress = null;
        await showClosedPage('ar', progress.time);
        return;
      }
      const elapsed = Date.now() - startedAt;
      scheduleShopCheck(Math.max(0, RETRY_INTERVAL_MS - elapsed), generation);
    }
  }

  function registerIpc() {
    const { ipcMain } = require('electron');

    ipcMain.handle('settings:get', (event) => {
      requireSettingsFrame(event);
      return { ...shopSettings };
    });

    ipcMain.handle('settings:printers', async (event) => {
      requireSettingsFrame(event);
      return (await mainWindow.webContents.getPrintersAsync()).map(({ name, displayName }) => ({ name, displayName }));
    });

    ipcMain.handle('settings:save', async (event, settings) => {
      requireSettingsFrame(event);
      return saveSettings(settings);
    });

    ipcMain.on('settings:close', (event) => {
      requireSettingsFrame(event);
      BrowserWindow.fromWebContents(event.sender)?.close();
    });

    ipcMain.handle('posApp:print', async (event, kind) => {
      requireShopFrame(event);

      return print(event.sender, kind);
    });

    ipcMain.handle('posApp:canShutDownShop', async (event) => {
      requireMainShopFrame(event);
      return canShutDownShop();
    });

    ipcMain.handle('posApp:shutDownShop', async (event, language) => {
      requireMainShopFrame(event);
      if (!await canShutDownShop()) return false;

      const opened = await showClosedPage(language, Math.floor(Date.now() / 1000), await readShopProgress());
      if (!opened) return false;

      shopPowerLaunchFailed = !await runShopTask('run', 'close');
      return true;
    });

    ipcMain.handle('shop-power:state', (event) => {
      requireClosedFrame(event);
      return getClosedPageState();
    });

    ipcMain.handle('shop-power:open', async (event) => {
      requireClosedFrame(event);
      const current = await getClosedPageState();
      if (!['closed', 'failed', 'open-failed'].includes(current.state)) return false;
      shopPowerLaunchFailed = false;
      shopPowerBefore = await readShopProgress();
      shopPowerLast = null;
      shopPowerOpening = true;
      shopPowerPressedAt = Math.floor(Date.now() / 1000);
      shopPowerLaunchFailed = !await runShopTask('run', 'open');
      return !shopPowerLaunchFailed;
    });

    ipcMain.handle('shop-power:return', async (event) => {
      requireClosedFrame(event);
      const current = await getClosedPageState();
      if (!['refused', 'no-answer'].includes(current.state)) return false;
      await returnToShop(true);
      return true;
    });

    // Electron on Windows can leave text boxes dead after alert() or confirm(). Moving focus away and back fixes it.
    ipcMain.on('posApp:refocus', (event) => {
      const window = BrowserWindow.fromWebContents(event.sender);
      if (!window) return;
      window.blur();
      focusPage(event.sender);
    });
  }

  app.on('web-contents-created', (_event, contents) => {
    if (creatingClosedWindow) attachClosedWindow(contents);
    else if (creatingSettingsWindow) attachSettingsWindow(contents);
    else attachShopWindow(contents);
  });

  app.whenReady().then(async () => {
    if (runsWithoutSandbox(process.platform, app.commandLine.hasSwitch('no-sandbox'))) {
      throw new Error('This computer does not allow the browser sandbox that protects the till, so the app stays closed. See docs/desktop-app.md.\nلا يسمح هذا الحاسوب بالبيئة المعزولة التي تحمي نقطة البيع، لذلك لن يعمل التطبيق.');
    }

    const shopSession = session.fromPartition(SHOP_PARTITION);
    shopSession.setPermissionRequestHandler((_contents, _permission, callback) => callback(false));
    shopSession.setPermissionCheckHandler(() => false);

    const stored = await readSettings();
    shopSettings = stored.settings;
    startupClosedProgress = await findStartupClosedProgress();
    mainWindow = new BrowserWindow({
      width: 1365,
      height: 900,
      minWidth: 800,
      minHeight: 600,
      show: true,
      title: 'OSPOS Till',
      webPreferences: secureWebPreferences()
    });
    mainWindow.on('closed', () => {
      mainWindow = null;
      app.quit();
    });
    installMenu();
    registerIpc();

    await mainWindow.loadFile(waitingPage);
    void startShopCheck();

    // Ask on the first start, and again when a saved printer is gone from the computer.
    const printers = await mainWindow.webContents.getPrintersAsync().catch(() => []);
    const printerIsGone = [shopSettings.receiptPrinter, shopSettings.labelPrinter]
      .some((name) => name && !printers.some((printer) => printer.name === name));
    if (!stored.saved || printerIsGone) openSettings();

    if (secondLaunchPending && mainWindow && !mainWindow.isDestroyed()) {
      mainWindow.show();
      if (settingsWindow && !settingsWindow.isDestroyed()) settingsWindow.focus();
      else mainWindow.focus();
      secondLaunchPending = false;
    }
  }).catch(async (error) => {
    await dialog.showMessageBox({
      type: 'error',
      title: 'OSPOS Till',
      message: 'The app could not start. | تعذر تشغيل التطبيق.',
      detail: error.message || String(error),
      buttons: ['OK']
    });
    app.quit();
  });

  app.on('window-all-closed', () => app.quit());

  app.on('before-quit', () => {
    clearTimeout(retryTimer);
  });
}
