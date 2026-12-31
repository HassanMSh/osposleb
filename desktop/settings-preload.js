'use strict';

const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('settingsApi', Object.freeze({
  get: () => ipcRenderer.invoke('settings:get'),
  printers: () => ipcRenderer.invoke('settings:printers'),
  save: (settings) => ipcRenderer.invoke('settings:save', settings),
  close: () => ipcRenderer.send('settings:close')
}));
