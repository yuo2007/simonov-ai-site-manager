// Smoke test: real WordPress (Playground) + the plugin, driven through the MCP endpoint
// the way Claude/ChatGPT would. Usage: node tests/smoke/run.mjs --wp=latest --php=8.3
// Exit code 0 = all checks passed.
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import fs from 'node:fs';
import os from 'node:os';

const args = Object.fromEntries(process.argv.slice(2).map(a => a.replace(/^--/, '').split('=')));
const WP = args.wp || 'latest';
const PHP = args.php || '8.3';
const PORT = Number(args.port || 9400);
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const TOKEN = 'wpmcp_smoke_test_token';
const BASE = `http://127.0.0.1:${PORT}`;
const ENDPOINT = `${BASE}/?rest_route=/wp-mcp/v1/mcp`;

// Two editions share this test: wordpress.org (simonov-ai-site-manager.php) and GitHub (wp-mcp-control.php).
const SLUG = fs.existsSync(path.join(ROOT, 'wp-mcp-control.php')) ? 'wp-mcp-control' : 'simonov-ai-site-manager';
const blueprint = JSON.parse(fs.readFileSync(path.join(ROOT, 'tests/smoke/blueprint.json'), 'utf8'));
for (const step of blueprint.steps) if (step.step === 'activatePlugin') step.pluginPath = `${SLUG}/${SLUG}.php`;
const BLUEPRINT = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'wpmcp-smoke-')), 'blueprint.json');
fs.writeFileSync(BLUEPRINT, JSON.stringify(blueprint));

// Between WordPress releases there is no beta/RC and Playground refuses --wp=beta: skip, do not fail.
if (WP === 'beta') {
  const offers = await fetch('https://api.wordpress.org/core/version-check/1.7/?channel=beta')
    .then(r => r.json()).then(d => d.offers || []).catch(() => null);
  if (offers && !offers.some(o => /beta|rc/i.test(o.version))) {
    console.log('SKIP  no WordPress beta or RC is offered right now (between releases)');
    process.exit(0);
  }
}

const results = [];
const check = (name, ok, detail = '') => { results.push({ name, ok, detail }); console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${detail ? '  — ' + detail : ''}`); };

const server = spawn('npx', ['-y', '@wp-playground/cli@latest', 'server',
  `--wp=${WP}`, `--php=${PHP}`, `--port=${PORT}`,
  `--mount=${ROOT}:/wordpress/wp-content/plugins/${SLUG}`,
  `--blueprint=${BLUEPRINT}`,
], { shell: true, stdio: ['ignore', 'pipe', 'pipe'] });
let log = '';
server.stdout.on('data', d => { log += d; });
server.stderr.on('data', d => { log += d; });

async function waitReady(ms = 240000) {
  const end = Date.now() + ms;
  while (Date.now() < end) {
    try { const r = await fetch(`${BASE}/?rest_route=/`); if (r.ok) return true; } catch {}
    await new Promise(r => setTimeout(r, 2000));
  }
  return false;
}

let id = 0;
async function rpc(method, params, { token = TOKEN, session } = {}) {
  const headers = { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream' };
  if (token) headers.Authorization = `Bearer ${token}`;
  if (session) headers['Mcp-Session-Id'] = session;
  const res = await fetch(ENDPOINT, { method: 'POST', headers, body: JSON.stringify({ jsonrpc: '2.0', id: ++id, method, params }) });
  const text = await res.text();
  let body = null;
  try { body = JSON.parse(text); } catch { const m = text.match(/data:\s*(\{.*\})/); if (m) body = JSON.parse(m[1]); }
  return { status: res.status, headers: res.headers, body, text };
}
const toolJson = r => { try { return JSON.parse(r.body.result.content[0].text); } catch { return null; } };

async function main() {
  if (!(await waitReady())) { check('playground starts', false, log.slice(-800)); return; }
  const env = await (await fetch(`${BASE}/?rest_route=/`)).json().catch(() => ({}));
  check('playground starts', true, `WP ${WP} / PHP ${PHP} / ${SLUG}`);

  const unauth = await rpc('initialize', {}, { token: null });
  check('rejects request without token (401)', unauth.status === 401, `got ${unauth.status}`);

  const init = await rpc('initialize', { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'smoke', version: '1' } });
  check('initialize', init.status === 200 && !!init.body?.result?.protocolVersion, `status ${init.status}`);
  const session = init.headers.get('mcp-session-id') || undefined;

  const list = await rpc('tools/list', {}, { session });
  const tools = list.body?.result?.tools || [];
  check('tools/list returns tools', tools.length > 10, `${tools.length} tools`);
  const names = new Set(tools.map(t => t.name));
  for (const t of ['list_posts', 'get_post', 'create_post', 'update_post', 'get_site_info']) check(`tool present: ${t}`, names.has(t));

  const info = await rpc('tools/call', { name: 'get_site_info', arguments: {} }, { session });
  check('get_site_info', info.status === 200 && !info.body?.result?.isError, info.text.slice(0, 160));

  const created = await rpc('tools/call', { name: 'create_post', arguments: { title: 'Smoke test', content: '<!-- wp:paragraph --><p>Back\\slash stays</p><!-- /wp:paragraph -->', status: 'draft' } }, { session });
  const cj = toolJson(created);
  const postId = cj?.id || cj?.post?.id || cj?.ID;
  check('create_post (draft)', created.status === 200 && !created.body?.result?.isError && !!postId, created.text.slice(0, 200));

  if (postId) {
    const upd = await rpc('tools/call', { name: 'update_post', arguments: { id: postId, title: 'Smoke test updated' } }, { session });
    check('update_post', upd.status === 200 && !upd.body?.result?.isError, upd.text.slice(0, 160));
    const got = await rpc('tools/call', { name: 'get_post', arguments: { id: postId } }, { session });
    check('get_post sees update', got.text.includes('Smoke test updated'), got.text.slice(0, 160));
    const gj = toolJson(got);
    const body = String(gj?.content ?? JSON.stringify(gj));
    check('backslash preserved', body.includes('Back\\slash') && !body.includes('Back\\\\slash'), (body.match(/Back.{0,4}slash/) || ['no match'])[0]);
  }

  const lp = await rpc('tools/call', { name: 'list_posts', arguments: { status: 'draft' } }, { session });
  check('list_posts', lp.status === 200 && !lp.body?.result?.isError, lp.text.slice(0, 120));

  const bad = await rpc('tools/call', { name: 'no_such_tool', arguments: {} }, { session });
  check('unknown tool returns an error, not a crash', bad.status < 500, `status ${bad.status}`);
}

let failed = 1;
try { await main(); failed = results.filter(r => !r.ok).length; }
catch (e) { check('runner', false, String(e)); failed = 1; }
finally {
  if (/PHP (Fatal|Warning|Deprecated|Notice)/i.test(log)) check('no PHP errors in server log', false, (log.match(/PHP (Fatal|Warning|Deprecated|Notice)[^\n]*/gi) || []).slice(0, 5).join(' | '));
  console.log(`\n${results.length - failed}/${results.length} passed  (WP ${WP}, PHP ${PHP})`);
  server.kill();
  if (process.platform === 'win32' && server.pid) spawn('taskkill', ['/pid', String(server.pid), '/T', '/F']);
  process.exit(failed ? 1 : 0);
}
