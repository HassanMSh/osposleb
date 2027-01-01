'use strict';

const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('posApp', Object.freeze({
  print: (kind) => ipcRenderer.invoke('posApp:print', kind),
  canShutDownShop: () => ipcRenderer.invoke('posApp:canShutDownShop'),
  shutDownShop: (language) => ipcRenderer.invoke('posApp:shutDownShop', language)
}));

contextBridge.executeInMainWorld({
  func: (refocus) => {
    for (const name of ['alert', 'confirm']) {
      const original = window[name].bind(window);
      window[name] = (message) => {
        const answer = original(message);
        refocus();
        return answer;
      };
    }
  },
  args: [() => ipcRenderer.send('posApp:refocus')]
});

/** Puts the cursor back in the scan box after a right-click on plain page text, so the next scan is not lost. */
function focusItemAfterMenuClosed() {
  if (document.activeElement && document.activeElement !== document.body) return;

  const item = document.getElementById('item');
  if (item && item.getClientRects().length > 0) item.focus();
}

ipcRenderer.on('posApp:menuClosed', focusItemAfterMenuClosed);
