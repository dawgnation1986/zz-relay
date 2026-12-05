import http from 'node:http';
import process from 'node:process';
import { pathToFileURL } from 'node:url';
import { authenticate } from './auth.js';
import { BillingService } from './billing.js';
import { loadConfig, publicConfig } from './config.js';
import { createDatabase } from './db.js';
import { applyCors, parseJsonBody, sendError, sendJson } from './http.js';
import { listModels } from './models.js';
import { RateLimiter } from './rate-limit.js';
import { Relay } from './relay.js';
import { createLogger, HttpError, randomId } from './util.js';

function normalizePath(url) {
  try {
    const parsed = new URL(url, 'http://127.0.0.1');
    const path = parsed.pathname.replace(/\/+$/, '');

    return path === '' ? '/' : path;
  } catch {
    return '/';
  }
}

export async function createRelayApp(overrides = {}) {
  const config = loadConfig(overrides);
  const logger = createLogger(config.logLevel);
  const db = await createDatabase(config);
  const billing = new BillingService(db, config);
  const rateLimiter = new RateLimiter(db, config);
  const relay = new Relay({ db, config, billing, rateLimiter, logger });

  const server = http.createServer(async (req, res) => {
    const requestId = randomId('req_');
    res.setHeader('X-Request-Id', requestId);
    applyCors(req, res);

    if (req.method === 'OPTIONS') {
      res.writeHead(204);
      res.end();
      return;
    }

    const path = normalizePath(req.url);

    try {
      if (req.method === 'GET' && (path === '/health' || path === '/__node_relay_health')) {
        let database = 'ok';

        try {
          await db.get('SELECT 1 AS ok');
        } catch {
          database = 'error';
        }

        sendJson(res, database === 'ok' ? 200 : 503, {
          ok: database === 'ok',
          service: 'zz-relay-node',
          database,
          app_key_configured: config.appKey !== '',
          time: new Date().toISOString(),
        });
        return;
      }

      if (!['/v1/chat/completions', '/v1/completions', '/v1/embeddings', '/v1/models'].includes(path)) {
        sendError(res, 404, `未知接口：${path}`, 'not_found');
        return;
      }

      const auth = await authenticate(req, db, config);
      const { token, user, ip } = auth;

      if (path === '/v1/models') {
        if (req.method !== 'GET') {
          sendError(res, 405, '该接口只支持 GET', 'method_not_allowed', { Allow: 'GET, OPTIONS' });
          return;
        }

        const data = await listModels(db);
        sendJson(res, 200, { object: 'list', data });
        return;
      }

      if (req.method !== 'POST') {
        sendError(res, 405, '该接口只支持 POST', 'method_not_allowed', { Allow: 'POST, OPTIONS' });
        return;
      }

      const payload = await parseJsonBody(req, config.bodyLimitBytes);

      if (!payload || typeof payload !== 'object' || Array.isArray(payload)) {
        sendError(res, 400, '请求体必须是 JSON 对象', 'invalid_request_error');
        return;
      }

      const endpoint = path === '/v1/chat/completions'
        ? 'chat'
        : path === '/v1/completions'
          ? 'completions'
          : 'embeddings';

      await relay.handle(req, res, { token, user, payload, endpoint, ip });
    } catch (error) {
      if (res.writableEnded) {
        return;
      }

      if (error instanceof HttpError) {
        sendError(res, error.status, error.message, error.type, error.extra);
        return;
      }

      logger.error(`[http] ${req.method} ${path}:`, error);
      sendError(res, 500, '内部服务错误', 'internal_error');
    }
  });

  server.on('clientError', (error, socket) => {
    if (socket.writable) {
      socket.end('HTTP/1.1 400 Bad Request\r\nConnection: close\r\n\r\n');
    } else {
      socket.destroy();
    }
  });

  const close = async () => {
    await new Promise((resolve) => {
      if (!server.listening) {
        resolve();
        return;
      }

      server.close(() => resolve());
      server.closeAllConnections?.();
    });
    await db.close();
  };

  return { server, db, config, logger, relay, close };
}

export async function startRelay(overrides = {}) {
  const app = await createRelayApp(overrides);
  const { config, server, logger } = app;

  await new Promise((resolve, reject) => {
    server.once('error', reject);
    server.listen(config.port, config.host, () => {
      server.removeListener('error', reject);
      resolve();
    });
  });

  logger.info('[node-relay] listening', {
    ...publicConfig(config),
    appKeyConfigured: config.appKey !== '',
  });

  const shutdown = async (signal) => {
    logger.info(`[node-relay] ${signal}, shutting down`);
    await app.close();
    process.exit(0);
  };

  process.once('SIGINT', () => shutdown('SIGINT'));
  process.once('SIGTERM', () => shutdown('SIGTERM'));

  return app;
}

const isDirect = process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href;

if (isDirect) {
  startRelay().catch((error) => {
    console.error('[node-relay] failed to start:', error);
    process.exit(1);
  });
}
