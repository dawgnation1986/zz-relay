import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { createRelayApp } from '../src/index.js';
import { createDatabase } from '../src/db.js';
import { createDeadline } from '../src/upstream.js';

const APP_KEY = 'base64:MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';
const ENCRYPTED_CHANNEL_KEY = 'eyJpdiI6IjN4UFk5Z0ZRckZsWXZTNVUrYitvMnc9PSIsInZhbHVlIjoiTUJtSEtHRjVwQkliREFwbGUwdXh5d21JNzBRVEFyRDlIWTFSQmRlOE51UT0iLCJtYWMiOiJiMDdjODE1MDc4NTkwM2MwM2M1NTgzNGJmMmU3MzQxZmE0NDYxNDcxZWRhMmRmM2U2MDJlMjRkMTZiMDJkMWJmIiwidGFnIjoiIn0=';
const TOKEN_KEY = 'sk-node-relay-test-token';

let dbFile;
let relay;
let relayBase;
let mock;
let mockBase;
let mockBodies = [];
let mockCalls = 0;

function createSchemaSql() {
  return [
    `CREATE TABLE users (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      username TEXT, email TEXT, password TEXT, role TEXT DEFAULT 'user',
      quota INTEGER DEFAULT 0, points INTEGER DEFAULT 0, used_quota INTEGER DEFAULT 0, points_used INTEGER DEFAULT 0, status INTEGER DEFAULT 1,
      billing_priority TEXT DEFAULT 'balance', billing_order TEXT DEFAULT 'plan,balance,points', token_used INTEGER DEFAULT 0,
      created_at TEXT, updated_at TEXT
    )`,
    `CREATE TABLE tokens (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      user_id INTEGER NOT NULL, name TEXT, key TEXT NOT NULL UNIQUE,
      quota_limit INTEGER, used_quota INTEGER DEFAULT 0, unlimited INTEGER DEFAULT 1,
      allowed_models TEXT, allowed_ips TEXT, expires_at TEXT, status INTEGER DEFAULT 1,
      last_used_at TEXT, created_at TEXT, updated_at TEXT,
      rpm_limit INTEGER DEFAULT 0, tpm_limit INTEGER DEFAULT 0, concurrency_limit INTEGER DEFAULT 0
    )`,
    `CREATE TABLE channels (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      name TEXT, provider TEXT, type TEXT DEFAULT 'openai', base_url TEXT NOT NULL,
      api_key TEXT, models TEXT, model_mapping TEXT, weight INTEGER DEFAULT 1,
      priority INTEGER DEFAULT 0, status INTEGER DEFAULT 1, balance TEXT,
      created_at TEXT, updated_at TEXT
    )`,
    `CREATE TABLE model_prices (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      model TEXT NOT NULL UNIQUE, type TEXT DEFAULT 'chat',
      prompt_ratio REAL DEFAULT 1, completion_ratio REAL DEFAULT 1,
      fixed_quota INTEGER DEFAULT 0, enabled INTEGER DEFAULT 1, remark TEXT,
      context_window INTEGER DEFAULT 32768, max_output INTEGER DEFAULT 4096,
      supports_tools INTEGER DEFAULT 1, supports_vision INTEGER DEFAULT 1,
      supports_reasoning INTEGER DEFAULT 1, created_at TEXT, updated_at TEXT
    )`,
    `CREATE TABLE relay_logs (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      user_id INTEGER NOT NULL, token_id INTEGER, channel_id INTEGER, model TEXT,
      prompt_tokens INTEGER DEFAULT 0, context_tokens INTEGER DEFAULT 0,
      cached_tokens INTEGER DEFAULT 0, cache_creation_tokens INTEGER DEFAULT 0,
      completion_tokens INTEGER DEFAULT 0, total_tokens INTEGER DEFAULT 0,
      quota INTEGER DEFAULT 0, quota_charged INTEGER DEFAULT 0, token_quota INTEGER DEFAULT 0, points_charged INTEGER DEFAULT 0, billing_source TEXT DEFAULT 'none',
      amount NUMERIC DEFAULT 0,
      latency_ms INTEGER DEFAULT 0, is_stream INTEGER DEFAULT 0, is_estimated INTEGER DEFAULT 0,
      status INTEGER DEFAULT 200, error TEXT, ip TEXT, created_at TEXT
    )`,
    `CREATE TABLE point_transactions (
      id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, type TEXT DEFAULT 'admin',
      source TEXT, source_id INTEGER, amount INTEGER NOT NULL, balance_before INTEGER DEFAULT 0,
      balance_after INTEGER DEFAULT 0, remark TEXT, operator_id INTEGER, idempotency_key TEXT,
      metadata TEXT, created_at TEXT, updated_at TEXT
    )`,
    `CREATE TABLE wallet_transactions (
      id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, type TEXT NOT NULL,
      source TEXT, source_id INTEGER, amount INTEGER NOT NULL, balance_before INTEGER NOT NULL,
      balance_after INTEGER NOT NULL, currency TEXT DEFAULT 'CNY', remark TEXT, operator_id INTEGER,
      idempotency_key TEXT, metadata TEXT, created_at TEXT, updated_at TEXT,
      UNIQUE (user_id, idempotency_key)
    )`,
    `CREATE TABLE token_grants (
      id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, subscription_id INTEGER,
      source TEXT DEFAULT 'plan', source_id INTEGER, amount INTEGER DEFAULT 0, remaining INTEGER DEFAULT 0,
      starts_at TEXT, expires_at TEXT, created_at TEXT, updated_at TEXT
    )`,
    `CREATE TABLE user_subscriptions (
      id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, plan_id INTEGER, plan_name TEXT,
      status TEXT DEFAULT 'active', token_quota INTEGER DEFAULT 0, token_used INTEGER DEFAULT 0,
      created_at TEXT, updated_at TEXT
    )`,
    `CREATE TABLE settings (\`key\` TEXT PRIMARY KEY, value TEXT)`,
    `CREATE TABLE rate_limit_counters (\`key\` TEXT PRIMARY KEY, value INTEGER DEFAULT 0, expires_at TEXT)`,
  ];
}

async function insertBaseData(db) {
  await db.run(
    `INSERT INTO users (username, email, password, role, quota, used_quota, status)
     VALUES ('tester', 'tester@example.com', 'x', 'user', 100000, 0, 1)`,
  );
  await db.run(
    `INSERT INTO tokens (user_id, name, key, quota_limit, used_quota, unlimited, allowed_models, allowed_ips, status)
     VALUES (1, 'test', ?, NULL, 0, 1, '*', '', 1)`,
    [TOKEN_KEY],
  );
  await db.run(
    `INSERT INTO channels (name, provider, type, base_url, api_key, models, model_mapping, weight, priority, status)
     VALUES ('mock', 'mock', 'openai_compatible', ?, ?, 'test-model', '{}', 1, 0, 1)`,
    [mockBase, ENCRYPTED_CHANNEL_KEY],
  );
  await db.run(
    `INSERT INTO channels (name, provider, type, base_url, api_key, models, model_mapping, weight, priority, status)
     VALUES ('anthropic-mock', 'mock', 'anthropic', ?, ?, 'claude-test', '{}', 1, 0, 1)`,
    [`${mockBase}/anthropic`, ENCRYPTED_CHANNEL_KEY],
  );
  await db.run(
    `INSERT INTO channels (name, provider, type, base_url, api_key, models, model_mapping, weight, priority, status)
     VALUES ('gemini-mock', 'mock', 'gemini', ?, ?, 'gemini-test', '{}', 1, 0, 1)`,
    [`${mockBase}/gemini`, ENCRYPTED_CHANNEL_KEY],
  );
  await db.run(
    `INSERT INTO model_prices (model, type, prompt_ratio, completion_ratio, fixed_quota, enabled, context_window, max_output)
     VALUES ('test-model', 'chat', 1, 1, 0, 1, 32768, 100)`,
  );
  await db.run(
    `INSERT INTO model_prices (model, type, prompt_ratio, completion_ratio, fixed_quota, enabled, context_window, max_output)
     VALUES ('claude-test', 'chat', 1, 1, 0, 1, 32768, 100)`,
  );
  await db.run(
    `INSERT INTO model_prices (model, type, prompt_ratio, completion_ratio, fixed_quota, enabled, context_window, max_output)
     VALUES ('gemini-test', 'chat', 1, 1, 0, 1, 32768, 100)`,
  );
  await db.run("INSERT INTO settings (`key`, value) VALUES ('quota_per_usd', '500000')");
}

function startMock() {
  return new Promise((resolve) => {
    mock = http.createServer(async (req, res) => {
      mockCalls += 1;
      const chunks = [];

      for await (const chunk of req) {
        chunks.push(chunk);
      }

      const raw = Buffer.concat(chunks).toString('utf8');
      let body = {};

      try {
        body = JSON.parse(raw);
      } catch {
        body = { raw };
      }

      mockBodies.push({ url: req.url, headers: req.headers, body });

      if (req.url?.includes('/v1/messages')) {
        if (body.stream) {
          res.writeHead(200, { 'Content-Type': 'text/event-stream' });
          res.write('event: message_start\n');
          res.write(`data: ${JSON.stringify({ type: 'message_start', message: { id: 'msg_test', usage: { input_tokens: 7 } } })}\n\n`);
          res.write('event: content_block_delta\n');
          res.write(`data: ${JSON.stringify({ type: 'content_block_delta', delta: { type: 'text_delta', text: 'hello ' } })}\n\n`);
          res.write(`data: ${JSON.stringify({ type: 'content_block_delta', delta: { type: 'text_delta', text: 'anthropic' } })}\n\n`);
          res.write('event: message_delta\n');
          res.write(`data: ${JSON.stringify({ type: 'message_delta', delta: { stop_reason: 'end_turn' }, usage: { output_tokens: 3 } })}\n\n`);
          res.write('event: message_stop\n');
          res.write(`data: ${JSON.stringify({ type: 'message_stop' })}\n\n`);
          res.end();
          return;
        }

        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({
          id: 'msg_test',
          type: 'message',
          role: 'assistant',
          content: [{ type: 'text', text: 'hello anthropic' }],
          stop_reason: 'end_turn',
          usage: { input_tokens: 7, output_tokens: 3 },
        }));
        return;
      }

      if (req.url?.includes('/v1beta/models/')) {
        const geminiPayload = {
          candidates: [{
            content: { parts: [{ text: 'hello gemini' }] },
            finishReason: 'STOP',
          }],
          usageMetadata: { promptTokenCount: 6, candidatesTokenCount: 2, totalTokenCount: 8 },
        };

        if (req.url.includes(':streamGenerateContent')) {
          res.writeHead(200, { 'Content-Type': 'text/event-stream' });
          res.write(`data: ${JSON.stringify(geminiPayload)}\n\n`);
          res.end();
          return;
        }

        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify(geminiPayload));
        return;
      }

      if (req.url?.includes('/v1/embeddings')) {
        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({
          object: 'list',
          data: [{ object: 'embedding', index: 0, embedding: [0.1, 0.2] }],
          model: 'test-model',
          usage: { prompt_tokens: 3, total_tokens: 3 },
        }));
        return;
      }

      if (req.url?.includes('/v1/completions')) {
        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({
          id: 'cmpl-test',
          object: 'text_completion',
          created: 1,
          model: 'test-model',
          choices: [{ text: 'hello completion', index: 0, finish_reason: 'stop' }],
          usage: { prompt_tokens: 8, completion_tokens: 4, total_tokens: 12 },
        }));
        return;
      }

      if (body.stream) {
        res.writeHead(200, { 'Content-Type': 'text/event-stream' });
        res.write(`data: ${JSON.stringify({ id: 'chatcmpl-test', object: 'chat.completion.chunk', created: 1, model: 'test-model', choices: [{ index: 0, delta: { role: 'assistant', content: 'hello ' }, finish_reason: null }] })}\n\n`);
        res.write(`data: ${JSON.stringify({ id: 'chatcmpl-test', object: 'chat.completion.chunk', created: 1, model: 'test-model', choices: [{ index: 0, delta: { content: 'stream' }, finish_reason: null }] })}\n\n`);
        res.write(`data: ${JSON.stringify({ id: 'chatcmpl-test', object: 'chat.completion.chunk', created: 1, model: 'test-model', choices: [{ index: 0, delta: {}, finish_reason: 'stop' }], usage: { prompt_tokens: 10, completion_tokens: 5, total_tokens: 15 } })}\n\n`);
        res.write('data: [DONE]\n\n');
        res.end();
        return;
      }

      res.writeHead(200, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({
        id: 'chatcmpl-test',
        object: 'chat.completion',
        created: 1,
        model: 'test-model',
        choices: [{ index: 0, message: { role: 'assistant', content: 'hello json' }, finish_reason: 'stop' }],
        usage: { prompt_tokens: 10, completion_tokens: 5, total_tokens: 15 },
      }));
    });

    mock.listen(0, '127.0.0.1', () => {
      mockBase = `http://127.0.0.1:${mock.address().port}`;
      resolve();
    });
  });
}

async function request(pathname, options = {}) {
  const response = await fetch(`${relayBase}${pathname}`, options);
  const text = await response.text();

  return { response, text };
}

before(async () => {
  await startMock();

  dbFile = path.join('D:\\ZhongZhuan\\.runtime', `node-relay-test-${process.pid}-${Date.now()}.sqlite`);
  const db = await createDatabase({
    db: { connection: 'sqlite', sqlitePath: dbFile },
  });

  for (const sql of createSchemaSql()) {
    await db.run(sql);
  }

  await insertBaseData(db);
  await db.close();

  relay = await createRelayApp({
    db: { connection: 'sqlite', sqlitePath: dbFile },
    appKey: APP_KEY,
    host: '127.0.0.1',
    port: 0,
    trustProxy: false,
    logLevel: 'error',
    timeoutMs: 10000,
    idleTimeoutMs: 5000,
    maxRetry: 2,
  });

  await new Promise((resolve) => relay.server.listen(0, '127.0.0.1', resolve));
  relayBase = `http://127.0.0.1:${relay.server.address().port}`;
});

after(async () => {
  await relay?.close();
  await new Promise((resolve) => mock?.close(resolve));

  for (const suffix of ['', '-wal', '-shm']) {
    try {
      fs.unlinkSync(`${dbFile}${suffix}`);
    } catch {
      // ignore
    }
  }
});

test('health and CORS preflight are public', async () => {
  const health = await request('/health');
  assert.equal(health.response.status, 200);
  assert.equal(JSON.parse(health.text).ok, true);

  const preflight = await fetch(`${relayBase}/v1/chat/completions`, {
    method: 'OPTIONS',
    headers: {
      Origin: 'http://localhost:3000',
      'Access-Control-Request-Method': 'POST',
      'Access-Control-Request-Headers': 'authorization,content-type',
    },
  });

  assert.equal(preflight.status, 204);
  assert.equal(preflight.headers.get('access-control-allow-origin'), 'http://localhost:3000');
});

test('auth rejects missing and invalid keys, models requires auth', async () => {
  const missing = await request('/v1/chat/completions', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ model: 'test-model', messages: [{ role: 'user', content: 'hi' }] }),
  });

  assert.equal(missing.response.status, 401);

  const invalid = await request('/v1/models', {
    headers: { Authorization: 'Bearer sk-invalid' },
  });

  assert.equal(invalid.response.status, 401);

  const models = await request('/v1/models', {
    headers: { Authorization: `Bearer ${TOKEN_KEY}` },
  });

  assert.equal(models.response.status, 200);
  const modelIds = JSON.parse(models.text).data.map((item) => item.id);
  assert.ok(modelIds.includes('test-model'));
  assert.ok(modelIds.includes('claude-test'));
});

test('non-streaming chat is proxied, charged and logged', async () => {
  await relay.db.run('DELETE FROM relay_logs');
  await relay.db.run('UPDATE users SET quota = 100000, used_quota = 0 WHERE id = 1');
  await relay.db.run('UPDATE tokens SET used_quota = 0 WHERE id = 1');

  const result = await request('/v1/chat/completions', {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${TOKEN_KEY}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({
      model: 'test-model',
      messages: [{ role: 'user', content: 'hello' }],
      max_tokens: 20,
    }),
  });

  assert.equal(result.response.status, 200, result.text);
  const body = JSON.parse(result.text);
  assert.equal(body.choices[0].message.content, 'hello json');
  assert.equal(body.usage.total_tokens, 15);

  const user = await relay.db.get('SELECT quota, used_quota FROM users WHERE id = 1');
  assert.equal(Number(user.used_quota), 15);
  assert.equal(Number(user.quota), 99985);

  const log = await relay.db.get('SELECT * FROM relay_logs ORDER BY id DESC LIMIT 1');
  assert.equal(log.status, 200);
  assert.equal(Number(log.total_tokens), 15);
  assert.equal(Number(log.quota), 15);
  assert.equal(Number(log.quota_charged), 15);

  const wallet = await relay.db.get('SELECT * FROM wallet_transactions WHERE user_id = 1 ORDER BY id DESC LIMIT 1');
  assert.equal(wallet.type, 'consume');
  assert.equal(wallet.source, 'api');
  assert.equal(Number(wallet.amount), -15);
  assert.equal(Number(wallet.balance_before), 100000);
  assert.equal(Number(wallet.balance_after), 99985);
  assert.ok(wallet.idempotency_key);

  const upstream = mockBodies[mockBodies.length - 1];
  assert.equal(upstream.headers.authorization, 'Bearer test-channel-key');
  assert.equal(upstream.body.model, 'test-model');
});

test('completions and embeddings only use OpenAI-compatible channels', async () => {
  await relay.db.run('DELETE FROM relay_logs');
  await relay.db.run('UPDATE users SET quota = 100000, used_quota = 0 WHERE id = 1');
  await relay.db.run('UPDATE tokens SET used_quota = 0, allowed_models = ? WHERE id = 1', ['*']);

  const completion = await request('/v1/completions', {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${TOKEN_KEY}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({ model: 'test-model', prompt: 'hello', max_tokens: 20 }),
  });

  assert.equal(completion.response.status, 200, completion.text);
  assert.equal(JSON.parse(completion.text).choices[0].text, 'hello completion');
  const completionUpstream = mockBodies[mockBodies.length - 1];
  assert.match(completionUpstream.url, /\/v1\/completions$/);

  const embedding = await request('/v1/embeddings', {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${TOKEN_KEY}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({ model: 'test-model', input: 'hello' }),
  });

  assert.equal(embedding.response.status, 200, embedding.text);
  assert.deepEqual(JSON.parse(embedding.text).data[0].embedding, [0.1, 0.2]);
  const embeddingUpstream = mockBodies[mockBodies.length - 1];
  assert.match(embeddingUpstream.url, /\/v1\/embeddings$/);

  const user = await relay.db.get('SELECT used_quota FROM users WHERE id = 1');
  assert.equal(Number(user.used_quota), 15);
});

test('streaming chat forwards SSE and bills final usage once', async () => {
  await relay.db.run('DELETE FROM relay_logs');
  await relay.db.run('UPDATE users SET quota = 100000, used_quota = 0 WHERE id = 1');
  await relay.db.run('UPDATE tokens SET used_quota = 0 WHERE id = 1');

  const result = await request('/v1/chat/completions', {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${TOKEN_KEY}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({
      model: 'test-model',
      messages: [{ role: 'user', content: 'stream' }],
      stream: true,
    }),
  });

  assert.equal(result.response.status, 200);
  assert.match(result.text, /"content":"hello "/);
  assert.match(result.text, /"content":"stream"/);
  assert.match(result.text, /data: \[DONE\]/);

  const user = await relay.db.get('SELECT quota, used_quota FROM users WHERE id = 1');
  assert.equal(Number(user.used_quota), 15);

  const log = await relay.db.get('SELECT * FROM relay_logs ORDER BY id DESC LIMIT 1');
  assert.equal(Number(log.total_tokens), 15);
  assert.equal(Number(log.is_stream), 1);
});

test('Anthropic channel is translated to OpenAI JSON and SSE', async () => {
  await relay.db.run('DELETE FROM relay_logs');
  await relay.db.run('UPDATE users SET quota = 100000, used_quota = 0 WHERE id = 1');
  await relay.db.run('UPDATE tokens SET used_quota = 0, allowed_models = ? WHERE id = 1', ['*']);

  const json = await request('/v1/chat/completions', {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${TOKEN_KEY}`,
      'Content-Type': 'application/json',
      'anthropic-version': '2023-06-01',
    },
    body: JSON.stringify({
      model: 'claude-test',
      messages: [{ role: 'user', content: 'hello' }],
    }),
  });

  assert.equal(json.response.status, 200, json.text);
  const jsonBody = JSON.parse(json.text);
  assert.equal(jsonBody.choices[0].message.content, 'hello anthropic');
  assert.equal(jsonBody.usage.total_tokens, 10);

  const upstream = mockBodies[mockBodies.length - 1];
  assert.equal(upstream.headers['x-api-key'], 'test-channel-key');
  assert.equal(upstream.body.messages[0].content[0].text, 'hello');

  const stream = await request('/v1/chat/completions', {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${TOKEN_KEY}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({
      model: 'claude-test',
      messages: [{ role: 'user', content: 'hello' }],
      stream: true,
    }),
  });

  assert.equal(stream.response.status, 200, stream.text);
  assert.match(stream.text, /"content":"hello "/);
  assert.match(stream.text, /"content":"anthropic"/);
  assert.match(stream.text, /data: \[DONE\]/);
});

test('Gemini channel is translated to OpenAI JSON and SSE', async () => {
  await relay.db.run('DELETE FROM relay_logs');
  await relay.db.run('UPDATE users SET quota = 100000, used_quota = 0 WHERE id = 1');
  await relay.db.run('UPDATE tokens SET used_quota = 0, allowed_models = ? WHERE id = 1', ['*']);

  const json = await request('/v1/chat/completions', {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${TOKEN_KEY}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({
      model: 'gemini-test',
      messages: [{ role: 'user', content: 'hello' }],
    }),
  });

  assert.equal(json.response.status, 200, json.text);
  assert.equal(JSON.parse(json.text).choices[0].message.content, 'hello gemini');
  assert.equal(JSON.parse(json.text).usage.total_tokens, 8);

  const upstream = mockBodies[mockBodies.length - 1];
  assert.equal(upstream.headers['x-goog-api-key'], 'test-channel-key');
  assert.match(upstream.url, /gemini-test:generateContent/);

  const stream = await request('/v1/chat/completions', {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${TOKEN_KEY}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({
      model: 'gemini-test',
      messages: [{ role: 'user', content: 'hello' }],
      stream: true,
    }),
  });

  assert.equal(stream.response.status, 200, stream.text);
  assert.match(stream.text, /"content":"hello gemini"/);
  assert.match(stream.text, /data: \[DONE\]/);
});

test('upstream failure returns a useful error and writes a failure log', async () => {
  await relay.db.run('DELETE FROM relay_logs');
  await relay.db.run("UPDATE channels SET base_url = 'http://127.0.0.1:1' WHERE name = 'mock'");

  const result = await request('/v1/chat/completions', {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${TOKEN_KEY}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({ model: 'test-model', messages: [{ role: 'user', content: 'fail' }] }),
  });

  assert.equal(result.response.status, 502);
  assert.match(result.text, /upstream_error/);

  const log = await relay.db.get('SELECT * FROM relay_logs ORDER BY id DESC LIMIT 1');
  assert.equal(Number(log.status), 502);
  assert.ok(log.error);

  await relay.db.run('UPDATE channels SET base_url = ? WHERE name = ?', [mockBase, 'mock']);
});

test('model restrictions and quota preflight are enforced', async () => {
  await relay.db.run('UPDATE tokens SET allowed_models = ? WHERE id = 1', ['other-model']);

  const denied = await request('/v1/chat/completions', {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${TOKEN_KEY}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({ model: 'test-model', messages: [{ role: 'user', content: 'hi' }] }),
  });

  assert.equal(denied.response.status, 403);

  await relay.db.run('UPDATE tokens SET allowed_models = ? WHERE id = 1', ['*']);
  await relay.db.run('UPDATE users SET quota = 0 WHERE id = 1');

  const noQuota = await request('/v1/chat/completions', {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${TOKEN_KEY}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({ model: 'test-model', messages: [{ role: 'user', content: 'hi' }] }),
  });

  assert.equal(noQuota.response.status, 402);

  await relay.db.run('UPDATE users SET quota = 100000 WHERE id = 1');
});

test('tools are rejected when model capability is off', async () => {
  await relay.db.run(
    `INSERT INTO model_prices (model, type, prompt_ratio, completion_ratio, fixed_quota, enabled, context_window, max_output, supports_tools)
     VALUES ('no-tools-model', 'chat', 1, 1, 0, 1, 32768, 4096, 0)`,
  );
  await relay.db.run("UPDATE channels SET models = 'test-model,no-tools-model' WHERE name = 'mock'");

  const before = mockCalls;
  try {
    const response = await request('/v1/chat/completions', {
      method: 'POST',
      headers: {
        Authorization: `Bearer ${TOKEN_KEY}`,
        'Content-Type': 'application/json',
      },
      body: JSON.stringify({
        model: 'no-tools-model',
        messages: [{ role: 'user', content: 'hi' }],
        tools: [{ type: 'function', function: { name: 'lookup', parameters: { type: 'object', properties: {} } } }],
      }),
    });

    assert.equal(response.response.status, 400);
    assert.equal(JSON.parse(response.text).error.type, 'tools_not_supported');
    assert.equal(mockCalls, before, 'unsupported tools must not reach upstream');
  } finally {
    await relay.db.run("DELETE FROM model_prices WHERE model = 'no-tools-model'");
    await relay.db.run("UPDATE channels SET models = 'test-model' WHERE name = 'mock'");
  }
});

test('points-first billing deducts points and writes a point transaction', async () => {
  await relay.db.run('DELETE FROM wallet_transactions');
  await relay.db.run("UPDATE users SET quota = 100000, points = 50000, billing_priority = 'points', billing_order = 'points,plan,balance' WHERE id = 1");

  const response = await request('/v1/chat/completions', {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${TOKEN_KEY}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({ model: 'test-model', messages: [{ role: 'user', content: 'points' }] }),
  });

  assert.equal(response.response.status, 200);

  const user = await relay.db.get('SELECT quota, points, points_used FROM users WHERE id = 1');
  assert.ok(Number(user.points) < 50000, 'points should be deducted first');
  assert.ok(Number(user.points_used) > 0);
  assert.equal(Number(user.quota), 100000);

  const transaction = await relay.db.get("SELECT type, amount, balance_before, balance_after, idempotency_key FROM point_transactions WHERE user_id = 1 ORDER BY id DESC LIMIT 1");
  assert.equal(transaction.type, 'consume');
  assert.ok(Number(transaction.amount) < 0);
  assert.equal(Number(transaction.balance_before), 50000);
  assert.equal(Number(transaction.balance_after), Number(user.points));
  assert.ok(transaction.idempotency_key);

  await relay.db.run("UPDATE users SET points = 0, points_used = 0, quota = 100000, billing_priority = 'balance', billing_order = 'plan,balance,points' WHERE id = 1");
  await relay.db.run('DELETE FROM point_transactions');
});

test('custom billing order uses plan first then falls back to balance', async () => {
  await relay.db.run('DELETE FROM token_grants');
  await relay.db.run("UPDATE users SET quota = 100000, points = 0, billing_priority = 'balance', billing_order = 'plan,balance,points' WHERE id = 1");
  await relay.db.run(
    `INSERT INTO token_grants (user_id, source, amount, remaining, starts_at, expires_at, created_at, updated_at)
     VALUES (1, 'plan', 10, 10, NULL, NULL, datetime('now'), datetime('now'))`,
  );

  const response = await request('/v1/chat/completions', {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${TOKEN_KEY}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({ model: 'test-model', messages: [{ role: 'user', content: 'plan-first' }] }),
  });

  assert.equal(response.response.status, 200, response.text);
  const body = JSON.parse(response.text);
  assert.equal(body.usage.token_quota_used, 10);
  assert.equal(body.usage.quota_charged, 5);
  assert.equal(body.billing.order.join(','), 'plan,balance,points');

  const user = await relay.db.get('SELECT quota, token_used FROM users WHERE id = 1');
  assert.equal(Number(user.quota), 99995);
  assert.equal(Number(user.token_used), 10);

  await relay.db.run('DELETE FROM token_grants');
  await relay.db.run("UPDATE users SET quota = 100000, token_used = 0, billing_order = 'plan,balance,points' WHERE id = 1");
});

test('idle timeout starts after the upstream response headers', async () => {
  const deadline = createDeadline(3000, 30, { idleFromStart: false });

  await new Promise((resolve) => setTimeout(resolve, 200));
  assert.equal(deadline.aborted, false);

  deadline.touch();
  await new Promise((resolve) => setTimeout(resolve, 1200));
  assert.equal(deadline.aborted, true);

  deadline.close();
});

test('rate limit returns 429 with Retry-After', async () => {
  await relay.db.run('DELETE FROM rate_limit_counters');
  await relay.db.run('UPDATE tokens SET rpm_limit = 1 WHERE id = 1');

  const first = await request('/v1/chat/completions', {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${TOKEN_KEY}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({ model: 'test-model', messages: [{ role: 'user', content: 'one' }] }),
  });

  assert.equal(first.response.status, 200);

  const second = await request('/v1/chat/completions', {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${TOKEN_KEY}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({ model: 'test-model', messages: [{ role: 'user', content: 'two' }] }),
  });

  assert.equal(second.response.status, 429);
  assert.equal(second.response.headers.get('retry-after'), '60');

  await relay.db.run('UPDATE tokens SET rpm_limit = 0 WHERE id = 1');
});
