'use strict';

const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('closedShop', Object.freeze({
  state: () => ipcRenderer.invoke('shop-power:state'),
  open: () => ipcRenderer.invoke('shop-power:open'),
  back: () => ipcRenderer.invoke('shop-power:return')
}));
