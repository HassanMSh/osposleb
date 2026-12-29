// Takes screenshots with a headless browser. Usage: node shots.mjs out.png width height url [cookie] [script]   (several sets of six may follow)
import { spawn } from 'node:child_process'; import { writeFileSync, mkdtempSync } from 'node:fs'; import { tmpdir } from 'node:os';
const a = process.argv.slice(2), dir = mkdtempSync(tmpdir() + '/shots-'), c = spawn('google-chrome-stable', ['--headless=new', '--remote-debugging-port=9377', '--user-data-dir=' + dir, '--no-first-run', '--hide-scrollbars', 'about:blank'], { stdio: 'ignore' });
const wait = ms => new Promise(r => setTimeout(r, ms)); let t; for (let i = 0; i < 40 && !t; i++) { await wait(250); try { t = (await (await fetch('http://127.0.0.1:9377/json')).json()).find(x => x.type === 'page') } catch {} }
const ws = new WebSocket(t.webSocketDebuggerUrl); await new Promise(r => ws.onopen = r); let n = 0; const p = {}; ws.onmessage = m => { const d = JSON.parse(m.data); if (d.id) p[d.id](d.result) };
const call = (method, params = {}) => new Promise(r => { p[++n] = r; ws.send(JSON.stringify({ id: n, method, params })) }); await call('Page.enable'); await call('Network.enable');
for (let i = 0; i < a.length; i += 6) { const [out, w, h, url, cookie, js] = a.slice(i, i + 6); await call('Emulation.setDeviceMetricsOverride', { width: +w, height: +h, deviceScaleFactor: 1, mobile: +w < 500 });
  for (const x of (cookie || '').split('; ').filter(Boolean)) { const k = x.indexOf('='); await call('Network.setCookie', { name: x.slice(0, k), value: x.slice(k + 1), url }) }
  await call('Page.navigate', { url }); await wait(3000); if (js) { const r = await call('Runtime.evaluate', { expression: js, awaitPromise: true, returnByValue: true }); console.log(out, JSON.stringify(r.result?.value)?.slice(0, 600)); await wait(2500) }
  writeFileSync(out, Buffer.from((await call('Page.captureScreenshot', { format: 'png' })).data, 'base64')) }
ws.close(); c.kill();
