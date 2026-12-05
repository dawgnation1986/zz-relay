import crypto from 'node:crypto';

export class HttpError extends Error {
  constructor(status, message, type = 'invalid_request_error', extra = {}) {
    super(message);
    this.status = status;
    this.type = type;
    this.extra = extra;
  }
}

export function randomId(prefix = '') {
  return `${prefix}${crypto.randomBytes(8).toString('hex')}`;
}

export function nowDb(timezone = 'Asia/Shanghai') {
  const parts = new Intl.DateTimeFormat('sv-SE', {
    timeZone: timezone,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hour12: false,
  }).formatToParts(new Date());

  const get = (type) => parts.find((part) => part.type === type)?.value || '00';

  return `${get('year')}-${get('month')}-${get('day')} ${get('hour')}:${get('minute')}:${get('second')}`;
}

export function addSecondsDb(seconds, timezone = 'Asia/Shanghai') {
  return nowDbAt(new Date(Date.now() + Math.max(0, seconds) * 1000), timezone);
}

export function nowDbAt(date, timezone = 'Asia/Shanghai') {
  const parts = new Intl.DateTimeFormat('sv-SE', {
    timeZone: timezone,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hour12: false,
  }).formatToParts(date);

  const get = (type) => parts.find((part) => part.type === type)?.value || '00';

  return `${get('year')}-${get('month')}-${get('day')} ${get('hour')}:${get('minute')}:${get('second')}`;
}

export function toDbDate(value, timezone = 'Asia/Shanghai') {
  if (value === null || value === undefined || value === '') {
    return '';
  }

  if (value instanceof Date) {
    return nowDbAt(value, timezone);
  }

  return String(value).replace('T', ' ').replace(/(\.\d+)?Z?$/, '').slice(0, 19);
}

export function isPastDbDate(value, timezone = 'Asia/Shanghai') {
  const normalized = toDbDate(value, timezone);

  if (!normalized) {
    return false;
  }

  return normalized < nowDb(timezone);
}

export function asBool(value) {
  return value === true || value === 1 || value === '1' || value === 'true';
}

export function asInt(value, fallback = 0) {
  const parsed = Number(value);

  return Number.isFinite(parsed) ? Math.trunc(parsed) : fallback;
}

export function truncate(value, limit = 1000) {
  const text = String(value ?? '');

  return text.length > limit ? text.slice(0, limit) : text;
}

export function jsonStringify(value) {
  return JSON.stringify(value);
}

export function safeJsonParse(value, fallback = null) {
  if (typeof value !== 'string' || value.trim() === '') {
    return fallback;
  }

  try {
    return JSON.parse(value);
  } catch {
    return fallback;
  }
}

export function requestIp(req, trustProxy = false) {
  if (trustProxy) {
    const forwarded = String(req.headers['x-forwarded-for'] || '').split(',')[0].trim();

    if (forwarded) {
      return forwarded.replace(/^::ffff:/, '');
    }
  }

  const remote = String(req.socket?.remoteAddress || '').replace(/^::ffff:/, '');

  return remote === '::1' ? '127.0.0.1' : remote;
}

export function createLogger(level = 'info') {
  const levels = { debug: 10, info: 20, warn: 30, error: 40 };
  const threshold = levels[level] ?? levels.info;

  const write = (name, args) => {
    if ((levels[name] ?? 20) < threshold) {
      return;
    }

    const line = `[${new Date().toISOString()}] [${name}]`;
    const method = name === 'error' ? console.error : name === 'warn' ? console.warn : console.log;
    method(line, ...args);
  };

  return {
    debug: (...args) => write('debug', args),
    info: (...args) => write('info', args),
    warn: (...args) => write('warn', args),
    error: (...args) => write('error', args),
  };
}
