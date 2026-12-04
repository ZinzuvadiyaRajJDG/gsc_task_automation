// Captures real screenshots of the running LOCAL dev app (Step 43 evidence). No dependencies: Node >= 22 + Chrome/Edge.
//   node scripts/capture-screenshots.mjs http://localhost:8001 docs/screenshots
// Signs in with LOCAL_ADMIN_EMAIL / LOCAL_ADMIN_PASSWORD from .env (local development credentials only); never prints them.
import { spawn } from 'node:child_process';
import { readFileSync, mkdirSync, writeFileSync, existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const base = process.argv[2] ?? 'http://localhost:8001';
const out = process.argv[3] ?? 'docs/screenshots';
const env = Object.fromEntries(readFileSync('.env', 'utf8').split(/\r?\n/).filter((l) => /^[A-Z_]+=/.test(l)).map((l) => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1).replace(/^"|"$/g, '')]));
if (!/^https?:\/\/(localhost|127\.0\.0\.1)(:\d+)?$/.test(base)) { console.error('Refusing: only local development URLs are allowed.'); process.exit(1); }
if (!env.LOCAL_ADMIN_EMAIL || !env.LOCAL_ADMIN_PASSWORD) { console.error('LOCAL_ADMIN_* not set in .env'); process.exit(1); }

const chrome = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find(existsSync);
const port = 9333;
const proc = spawn(chrome, ['--headless=new', `--remote-debugging-port=${port}`, `--user-data-dir=${join(tmpdir(), 'seo-shot-profile')}`, '--hide-scrollbars', '--no-first-run', 'about:blank'], { stdio: 'ignore' });
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

let target;
for (let i = 0; i < 50 && !target; i++) {
    try { target = await (await fetch(`http://127.0.0.1:${port}/json/new?about:blank`, { method: 'PUT' })).json(); } catch { await sleep(200); }
}
if (!target) { console.error('Could not start the browser'); proc.kill(); process.exit(1); }

const ws = new WebSocket(target.webSocketDebuggerUrl);
await new Promise((r) => ws.addEventListener('open', r));
let id = 0; const pending = new Map(); const consoleErrors = [];
ws.addEventListener('message', (m) => {
    const d = JSON.parse(m.data);
    if (d.id && pending.has(d.id)) { pending.get(d.id)(d); pending.delete(d.id); }
    if (d.method === 'Runtime.exceptionThrown') consoleErrors.push(d.params.exceptionDetails.text);
    if (d.method === 'Log.entryAdded' && d.params.entry.level === 'error') consoleErrors.push(`${d.params.entry.text} ${d.params.entry.url ?? ''}`);
});
const send = (method, params = {}) => new Promise((res) => { const i = ++id; pending.set(i, res); ws.send(JSON.stringify({ id: i, method, params })); });
const evalJs = async (expr) => (await send('Runtime.evaluate', { expression: expr, returnByValue: true, awaitPromise: true })).result?.result?.value;
const go = async (url) => { await send('Page.navigate', { url }); await sleep(1200); for (let i = 0; i < 30 && (await evalJs('document.readyState')) !== 'complete'; i++) await sleep(200); };
await send('Page.enable'); await send('Runtime.enable'); await send('Log.enable');

mkdirSync(out, { recursive: true });
const shots = [];
async function shot(name, path, width, height = 900) {
    await send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: width < 500 });
    await go(base + path);
    const dims = await evalJs('JSON.stringify({h: Math.max(document.documentElement.scrollHeight, document.body.scrollHeight), sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth})');
    const { h, sw, cw } = JSON.parse(dims);
    const clipH = Math.min(h, 3200);
    const r = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true, clip: { x: 0, y: 0, width, height: clipH, scale: 1 } });
    const file = `${out}/${name}-${width}.png`;
    writeFileSync(file, Buffer.from(r.result.data, 'base64'));
    shots.push({ file, path, width, pageHeight: h, horizontalOverflow: sw > cw + 1 });
}

// 1) Login (signed out)
await shot('01-login', '/login', 1440);

// 2) Sign in
await send('Emulation.setDeviceMetricsOverride', { width: 1440, height: 900, deviceScaleFactor: 1, mobile: false });
await go(base + '/login');
await evalJs(`(() => { const f = document.querySelector('form'); f.querySelector('[name=email]').value = ${JSON.stringify(env.LOCAL_ADMIN_EMAIL)}; f.querySelector('[name=password]').value = ${JSON.stringify(env.LOCAL_ADMIN_PASSWORD)}; f.submit(); })()`);
await sleep(2500);
if (!(await evalJs('location.pathname')).includes('dashboard')) { console.error('Sign-in did not reach the dashboard'); proc.kill(); process.exit(1); }

const firstTask = await evalJs(`fetch('/tasks').then(r => r.text()).then(t => (t.match(/href="[^"]*\\/tasks\\/(\\d+)"/) || [])[1] || '')`);
const pages = [
    ['02-dashboard', '/dashboard'], ['03-clients', '/clients'], ['04-gsc-performance', '/gsc?client=2'], ['05-seo-opportunities', '/opportunities'], ['06-tasks', '/tasks'],
    ...(firstTask ? [['07-task-details', `/tasks/${firstTask}`]] : []),
    ['08-analysis-history', '/analysis'], ['09-reports', '/reports'], ['10-settings-general', '/settings/general'], ['11-automation-settings', '/settings/automation'], ['12-activity-logs', '/activity-logs'],
];
for (const [name, path] of pages) await shot(name, path, 1440);
for (const [name, path] of [['02-dashboard', '/dashboard'], ['11-automation-settings', '/settings/automation'], ['12-activity-logs', '/activity-logs'], ['06-tasks', '/tasks']]) {
    await shot(name, path, 375, 800);
    await shot(name, path, 768, 900);
}

writeFileSync(`${out}/manifest.json`, JSON.stringify({ capturedAt: new Date().toISOString(), base, note: 'Local dev app with the labelled FIXTURE client; Search Console and Gemini are not connected.', shots, consoleErrors }, null, 2));
console.log(`${shots.length} screenshots written to ${out}; overflow: ${shots.filter((s) => s.horizontalOverflow).length}; console errors: ${consoleErrors.length}`);
ws.close(); proc.kill();
