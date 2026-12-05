import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { boolEnv, intEnv, loadEnv } from './env.js';

export const appRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
// 源码仓库里 Laravel 根目录是 server/；扁平发布包里 Laravel 根目录就是 node-relay 的上级。
export const laravelRoot = path.resolve(appRoot, '..');
export const repoRoot = laravelRoot;

function resolveSqlitePath(value) {
  const raw = String(value || '').trim();

  if (raw === '') {
    return path.join(appRoot, '..', 'database', 'relay.sqlite');
  }

  if (raw === ':memory:') {
    return raw;
  }

  // Laravel 的 DB_DATABASE 可能是 Windows 绝对路径，也可能相对项目根目录。
  return path.isAbsolute(raw) ? raw : path.resolve(repoRoot, raw);
}

export function loadConfig(overrides = {}) {
  const env = { ...loadEnv(appRoot), ...(overrides.env || {}) };
  const dbOverrides = overrides.db || {};

  const connection = String(dbOverrides.connection || env.DB_CONNECTION || 'sqlite').toLowerCase();
  const timezone = String(env.APP_TIMEZONE || 'Asia/Shanghai');

  const config = {
    appRoot,
    repoRoot,
    env,
    nodeEnv: String(env.NODE_ENV || 'production'),
    host: String(overrides.host || env.NODE_RELAY_HOST || '127.0.0.1'),
    port: Number(overrides.port ?? intEnv(env.NODE_RELAY_PORT, 8787)),
    trustProxy: overrides.trustProxy ?? boolEnv(env.NODE_RELAY_TRUST_PROXY, true),
    timezone,
    appKey: String(overrides.appKey || env.APP_KEY || ''),
    bodyLimitBytes: Number(overrides.bodyLimitBytes ?? intEnv(env.NODE_RELAY_MAX_BODY_BYTES, 64 * 1024 * 1024)),
    logLevel: String(overrides.logLevel || env.NODE_RELAY_LOG_LEVEL || 'info'),
    db: {
      connection,
      sqlitePath: dbOverrides.sqlitePath || resolveSqlitePath(env.DB_DATABASE),
      host: String(dbOverrides.host || env.DB_HOST || '127.0.0.1'),
      port: Number(dbOverrides.port ?? intEnv(env.DB_PORT, 3306)),
      database: String(dbOverrides.database || env.DB_DATABASE || ''),
      username: String(dbOverrides.username || env.DB_USERNAME || ''),
      password: String(dbOverrides.password || env.DB_PASSWORD || ''),
      poolSize: Number(dbOverrides.poolSize ?? intEnv(env.DB_POOL_SIZE, 10)),
    },
    relay: {
      timeoutMs: Number(overrides.timeoutMs ?? intEnv(env.RELAY_TIMEOUT, 300) * 1000),
      connectTimeoutMs: Number(overrides.connectTimeoutMs ?? intEnv(env.RELAY_CONNECT_TIMEOUT, 15) * 1000),
      idleTimeoutMs: Number(overrides.idleTimeoutMs ?? intEnv(env.NODE_RELAY_IDLE_TIMEOUT, 90) * 1000),
      maxRetry: Math.max(1, Number(overrides.maxRetry ?? intEnv(env.RELAY_MAX_RETRY, 3))),
      contextCompress: overrides.contextCompress ?? boolEnv(env.RELAY_CONTEXT_COMPRESS, true),
      contextKeepRecent: Math.max(2, Number(overrides.contextKeepRecent ?? intEnv(env.RELAY_CONTEXT_KEEP_RECENT, 8))),
      quotaPerUsdFallback: Math.max(1, Number(overrides.quotaPerUsdFallback ?? intEnv(env.RELAY_QUOTA_PER_USD, 500000))),
      basePricePerMillion: 2.0,
      maxBodyBytes: Number(overrides.bodyLimitBytes ?? intEnv(env.NODE_RELAY_MAX_BODY_BYTES, 64 * 1024 * 1024)),
    },
  };

  if (!Number.isFinite(config.port) || config.port < 0 || config.port > 65535) {
    throw new Error(`Invalid NODE_RELAY_PORT: ${config.port}`);
  }

  if (config.db.connection === 'sqlite' && !config.db.sqlitePath) {
    throw new Error('DB_DATABASE is required for sqlite');
  }

  if (['mysql', 'mariadb'].includes(config.db.connection) && !config.db.database) {
    throw new Error('DB_DATABASE is required for MySQL');
  }

  return config;
}

export function publicConfig(config) {
  return {
    host: config.host,
    port: config.port,
    db: {
      connection: config.db.connection,
      sqlitePath: config.db.connection === 'sqlite' ? config.db.sqlitePath : undefined,
      host: config.db.connection !== 'sqlite' ? config.db.host : undefined,
      port: config.db.connection !== 'sqlite' ? config.db.port : undefined,
      database: config.db.connection !== 'sqlite' ? config.db.database : undefined,
    },
    timeoutMs: config.relay.timeoutMs,
    idleTimeoutMs: config.relay.idleTimeoutMs,
    maxRetry: config.relay.maxRetry,
  };
}
