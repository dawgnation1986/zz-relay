import { asBool, isPastDbDate, nowDb, requestIp, HttpError } from './util.js';

const MODEL_SEPARATOR = /[\s,，]+/u;

export function parseList(value) {
  return String(value || '')
    .split(MODEL_SEPARATOR)
    .map((item) => item.trim())
    .filter(Boolean);
}

export function tokenAllowsModel(token, model) {
  const list = parseList(token.allowed_models);

  return list.length === 0 || list.includes('*') || list.includes(model);
}

export function tokenAllowsIp(token, ip) {
  const list = parseList(token.allowed_ips);

  return list.length === 0 || list.includes(ip);
}

export function extractApiKey(req) {
  const authorization = String(req.headers.authorization || '');

  if (authorization.toLowerCase().startsWith('bearer ')) {
    return authorization.slice(7).trim();
  }

  const direct = req.headers['x-api-key'] || req.headers['x-goog-api-key'];

  if (direct) {
    return String(direct).trim();
  }

  try {
    const url = new URL(req.url, 'http://127.0.0.1');

    return String(url.searchParams.get('key') || '').trim();
  } catch {
    return '';
  }
}

export async function authenticate(req, db, config) {
  const plain = extractApiKey(req);

  if (!plain || !plain.startsWith('sk-')) {
    throw new HttpError(401, '缺少有效的 API Key，请在 Authorization: Bearer sk-xxx 中传入', 'invalid_api_key');
  }

  const token = await db.get(
    `SELECT t.*, u.id AS account_id, u.status AS account_status, u.quota AS account_quota,
            u.used_quota AS account_used_quota, u.points AS account_points, u.points_used AS account_points_used,
            u.billing_priority AS account_billing_priority, u.billing_order AS account_billing_order, u.token_used AS account_token_used
     FROM tokens t
     INNER JOIN users u ON u.id = t.user_id
     WHERE t.key = ?
     LIMIT 1`,
    [plain],
  );

  if (!token) {
    throw new HttpError(401, 'API Key 不存在', 'invalid_api_key');
  }

  if (!asBool(token.status)) {
    throw new HttpError(403, '该 API Key 已被禁用', 'api_key_disabled');
  }

  if (token.expires_at && isPastDbDate(token.expires_at, config.timezone)) {
    throw new HttpError(403, '该 API Key 已过期', 'api_key_expired');
  }

  if (!asBool(token.account_status)) {
    throw new HttpError(403, '账号已被禁用', 'user_disabled');
  }

  const ip = requestIp(req, config.trustProxy);

  if (!tokenAllowsIp(token, ip)) {
    throw new HttpError(403, '当前 IP 不在该 API Key 的白名单内', 'ip_not_allowed');
  }

  const dbNow = nowDb(config.timezone);

  await db.run('UPDATE tokens SET last_used_at = ?, updated_at = ? WHERE id = ?', [dbNow, dbNow, token.id]);

  return {
    token,
    user: {
      id: token.user_id,
      status: asBool(token.account_status),
      quota: Number(token.account_quota || 0),
      points: Number(token.account_points || 0),
      used_quota: Number(token.account_used_quota || 0),
      points_used: Number(token.account_points_used || 0),
      token_used: Number(token.account_token_used || 0),
      billing_priority: token.account_billing_priority === 'points' ? 'points' : 'balance',
      billing_order: token.account_billing_order || '',
    },
    ip,
  };
}
