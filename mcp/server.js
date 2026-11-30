#!/usr/bin/env node
// MCP server for REST in Sync. It talks to the *driving* site (usually the
// local one) through /wp-json/rest-in-sync/v1/control/*, so every tool runs
// the same code as the admin buttons. Configure with either
//   RIS_CONFIG=/path/to/site.json   ({"url", "username", "password"})
// or RIS_URL, RIS_USERNAME and RIS_APP_PASSWORD.
import { readFileSync } from 'node:fs';
import { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js';
import { StdioServerTransport } from '@modelcontextprotocol/sdk/server/stdio.js';
import { z } from 'zod';

function loadConfig() {
  let cfg = {};
  if (process.env.RIS_CONFIG) cfg = JSON.parse(readFileSync(process.env.RIS_CONFIG, 'utf8'));
  const url = process.env.RIS_URL || cfg.url;
  const username = process.env.RIS_USERNAME || cfg.username;
  const password = process.env.RIS_APP_PASSWORD || cfg.password;
  if (!url || !username || !password) {
    throw new Error('Set RIS_CONFIG, or RIS_URL + RIS_USERNAME + RIS_APP_PASSWORD.');
  }
  return { base: url.replace(/\/+$/, '') + '/wp-json/rest-in-sync/v1/control', auth: 'Basic ' + Buffer.from(`${username}:${password}`).toString('base64') };
}

const cfg = loadConfig();

async function call(method, path, { query, body } = {}) {
  const url = new URL(cfg.base + path);
  for (const [k, v] of Object.entries(query || {})) {
    if (v === undefined || v === null) continue;
    for (const item of [].concat(v)) url.searchParams.append(Array.isArray(v) ? `${k}[]` : k, String(item));
  }
  const res = await fetch(url, {
    method,
    headers: { Authorization: cfg.auth, Accept: 'application/json', ...(body ? { 'Content-Type': 'application/json' } : {}) },
    body: body ? JSON.stringify(body) : undefined,
    signal: AbortSignal.timeout(Number(process.env.RIS_TIMEOUT_MS || 300000)),
  });
  const text = await res.text();
  let data;
  try { data = JSON.parse(text); } catch { data = text; }
  if (!res.ok) {
    const msg = data && data.message ? data.message : String(text).slice(0, 500);
    return { content: [{ type: 'text', text: `HTTP ${res.status}: ${msg}` }], isError: true };
  }
  return { content: [{ type: 'text', text: JSON.stringify(data, null, 2) }] };
}

const server = new McpServer({ name: 'rest-in-sync', version: '0.1.0' });
const postId = z.number().int().positive().describe('Local post ID');
const fields = z.array(z.string()).min(1).describe('Field keys (title, content, excerpt, status) and/or meta keys, as listed by compare_post');
const ro = { readOnlyHint: true, openWorldHint: true };

server.registerTool('sync_status', {
  description: 'Configuration and health of the driving site: versions on both ends, whether this site is set as the remote server, connection settings (password only as set/unset), post counts by sync status, cron and diff-cache stats.',
  annotations: ro,
}, () => call('GET', '/status'));

server.registerTool('test_connection', {
  description: 'Runs the Settings page "Test Connection": authenticates against the remote site and lists its 10 most recently updated items.',
  annotations: ro,
}, () => call('POST', '/test-connection'));

server.registerTool('list_posts', {
  description: 'Lists syncable posts by sync status with their sync bookkeeping (remote ID, last checked, language).',
  inputSchema: {
    status: z.enum(['out_of_sync', 'in_sync', 'never_synced', 'unchecked', 'any']).default('out_of_sync'),
    search: z.string().optional().describe('Filter by title/content'),
    post_type: z.string().optional(),
    per_page: z.number().int().min(1).max(200).default(50),
    page: z.number().int().min(1).default(1),
  },
  annotations: ro,
}, (a) => call('GET', '/posts', { query: a }));

server.registerTool('get_post_sync', {
  description: 'A post\'s stored sync state and the diff recorded at its last check. Makes no remote request.',
  inputSchema: { post_id: postId },
  annotations: { readOnlyHint: true },
}, ({ post_id }) => call('GET', `/posts/${post_id}`));

server.registerTool('compare_post', {
  description: 'Live field-by-field comparison with the remote post (what the Details page shows). Read-only on both sites, except that the first match stamps a UUID meta on the remote post.',
  inputSchema: {
    post_id: postId,
    only_diff: z.boolean().default(true).describe('Leave out fields that are equal'),
    max_length: z.number().int().min(0).default(1500).describe('Truncate values longer than this; 0 = full values'),
  },
  annotations: ro,
}, ({ post_id, only_diff, max_length }) => call('GET', `/posts/${post_id}/compare`, { query: { only_diff: only_diff ? 1 : 0, max_length } }));

server.registerTool('check_post', {
  description: 'Re-runs the sync check for one post ("Check Now"): updates its status, remote ID and diff on the driving site.',
  inputSchema: { post_id: postId },
  annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: true },
}, ({ post_id }) => call('POST', `/posts/${post_id}/check`));

server.registerTool('run_batch', {
  description: 'Runs one cron batch now and returns the posts it checked.',
  annotations: { readOnlyHint: false, destructiveHint: false, openWorldHint: true },
}, () => call('POST', '/batch'));

server.registerTool('push_post', {
  description: 'WRITES TO THE REMOTE (LIVE) SITE: pushes the selected fields of a local post onto its remote counterpart, then re-checks it. Run compare_post first.',
  inputSchema: { post_id: postId, fields },
  annotations: { readOnlyHint: false, destructiveHint: true, openWorldHint: true },
}, ({ post_id, fields }) => call('POST', `/posts/${post_id}/push`, { body: { fields } }));

server.registerTool('pull_post', {
  description: 'Overwrites the selected fields of the LOCAL post with the remote values (creates a revision), then re-checks it.',
  inputSchema: { post_id: postId, fields },
  annotations: { readOnlyHint: false, destructiveHint: true, openWorldHint: true },
}, ({ post_id, fields }) => call('POST', `/posts/${post_id}/pull`, { body: { fields } }));

server.registerTool('ignore_post', {
  description: 'Hides a post from the out-of-sync list until its next check ("Ignore Until Next Sync").',
  inputSchema: { post_id: postId },
  annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true },
}, ({ post_id }) => call('POST', `/posts/${post_id}/ignore`));

server.registerTool('get_logs', {
  description: 'Newest REST in Sync log lines, newest first.',
  inputSchema: { limit: z.number().int().min(1).max(500).default(50) },
  annotations: { readOnlyHint: true },
}, ({ limit }) => call('GET', '/logs', { query: { limit } }));

await server.connect(new StdioServerTransport());
