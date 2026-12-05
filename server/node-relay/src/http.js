import { once } from 'node:events';
import { HttpError } from './util.js';

const ALLOW_HEADERS = [
  'Authorization',
  'Content-Type',
  'Accept',
  'x-api-key',
  'anthropic-version',
  'anthropic-beta',
  'x-stainless-lang',
  'x-stainless-package-version',
  'x-stainless-os',
  'x-stainless-arch',
  'x-stainless-runtime',
  'x-stainless-runtime-version',
  'x-stainless-retry-count',
  'x-stainless-timeout',
  'openai-organization',
  'openai-project',
  'http-referer',
  'x-title',
  '*',
].join(', ');

export function applyCors(req, res) {
  const origin = req.headers.origin;
  const allowOrigin = origin && origin !== 'null' ? origin : '*';

  res.setHeader('Access-Control-Allow-Origin', allowOrigin);
  res.setHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS');
  res.setHeader('Access-Control-Allow-Headers', ALLOW_HEADERS);
  res.setHeader('Access-Control-Max-Age', '86400');
  res.setHeader('Access-Control-Expose-Headers', 'Content-Type, X-Request-Id, X-Quota-Cost, X-Quota-Remaining, X-Token-Quota-Used, X-Token-Quota-Remaining, X-Billing-Source, X-Billing-Priority');

  if (origin) {
    res.setHeader('Vary', 'Origin');
  }
}

export async function readBody(req, limitBytes) {
  const contentLength = Number(req.headers['content-length'] || 0);

  if (contentLength > limitBytes) {
    throw new HttpError(413, `请求体超过限制（${limitBytes} bytes）`, 'request_too_large');
  }

  const chunks = [];
  let total = 0;

  for await (const chunk of req) {
    total += chunk.length;

    if (total > limitBytes) {
      throw new HttpError(413, `请求体超过限制（${limitBytes} bytes）`, 'request_too_large');
    }

    chunks.push(chunk);
  }

  return Buffer.concat(chunks).toString('utf8');
}

export async function parseJsonBody(req, limitBytes) {
  const raw = await readBody(req, limitBytes);

  if (raw.trim() === '') {
    throw new HttpError(400, '请求体不能为空', 'invalid_request_error');
  }

  try {
    return JSON.parse(raw);
  } catch {
    throw new HttpError(400, '请求体必须是合法的 JSON', 'invalid_request_error');
  }
}

export function sendJson(res, status, payload, extraHeaders = {}) {
  if (res.headersSent) {
    return;
  }

  const body = JSON.stringify(payload);

  res.writeHead(status, {
    'Content-Type': 'application/json; charset=utf-8',
    'Content-Length': Buffer.byteLength(body),
    ...extraHeaders,
  });
  res.end(body);
}

export function sendError(res, status, message, type = 'invalid_request_error', extraHeaders = {}) {
  if (res.headersSent) {
    return;
  }

  sendJson(res, status, {
    error: {
      message,
      type,
      code: type,
    },
  }, extraHeaders);
}

export function openSse(res) {
  if (res.headersSent) {
    return;
  }

  res.writeHead(200, {
    'Content-Type': 'text/event-stream; charset=utf-8',
    'Cache-Control': 'no-cache, no-transform',
    Connection: 'keep-alive',
    'X-Accel-Buffering': 'no',
  });

  if (typeof res.flushHeaders === 'function') {
    res.flushHeaders();
  }
}

export async function writeRaw(res, text) {
  if (res.destroyed || res.writableEnded) {
    return false;
  }

  if (!res.write(text)) {
    try {
      await once(res, 'drain');
    } catch {
      return false;
    }
  }

  return true;
}

export async function writeSseData(res, payload) {
  const data = typeof payload === 'string' ? payload : JSON.stringify(payload);

  return writeRaw(res, `data: ${data}\n\n`);
}

export async function writeSseDone(res) {
  return writeRaw(res, 'data: [DONE]\n\n');
}

export async function writeSseError(res, message) {
  return writeSseData(res, {
    error: {
      message,
      type: 'upstream_error',
      code: 'upstream_error',
    },
  });
}

export function startHeartbeat(res, intervalMs = 15000) {
  const timer = setInterval(() => {
    if (!res.destroyed && !res.writableEnded) {
      res.write(': keep-alive\n\n');
    }
  }, intervalMs);

  timer.unref?.();

  return () => clearInterval(timer);
}
