'use strict';

const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('posApp', Object.freeze({
  print: (kind) => ipcRenderer.invoke('posApp:print', kind)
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
