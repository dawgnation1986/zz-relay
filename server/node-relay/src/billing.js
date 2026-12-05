import { asBool, asInt, nowDb, truncate } from './util.js';

export class BillingService {
  constructor(db, config) {
    this.db = db;
    this.config = config;
    this.quotaPerUsdCache = null;
    this.quotaPerUsdAt = 0;
  }

  calculate(price, promptTokens, completionTokens) {
    const fixed = asInt(price.fixed_quota, 0);

    if (fixed > 0) {
      return fixed;
    }

    const cost = Number(promptTokens || 0) * Number(price.prompt_ratio || 0)
      + Number(completionTokens || 0) * Number(price.completion_ratio || 0);

    return Math.max(0, Math.round(cost));
  }

  async quotaPerUsd() {
    if (this.quotaPerUsdCache && Date.now() - this.quotaPerUsdAt < 30000) {
      return this.quotaPerUsdCache;
    }

    const row = await this.db.get("SELECT value FROM settings WHERE `key` = 'quota_per_usd' LIMIT 1");
    const value = asInt(row?.value, 0);
    this.quotaPerUsdCache = value > 0 ? value : this.config.relay.quotaPerUsdFallback;
    this.quotaPerUsdAt = Date.now();

    return this.quotaPerUsdCache;
  }

  amount(quota, quotaPerUsd) {
    return Math.round((Number(quota || 0) / Math.max(1, Number(quotaPerUsd || 1))) * 1000000) / 1000000;
  }

  preflightError(token, user) {
    if (!user) {
      return '账号不存在';
    }

    if (Number(user.quota || 0) <= 0) {
      return '账户额度不足，请先充值或兑换兑换码';
    }

    if (
      !asBool(token.unlimited)
      && token.quota_limit !== null
      && token.quota_limit !== undefined
      && Number(token.used_quota || 0) >= Number(token.quota_limit)
    ) {
      return '该 API Key 的额度已用完';
    }

    return null;
  }

  async charge(token, user, cost) {
    const quota = Math.max(0, asInt(cost, 0));

    if (quota <= 0) {
      return;
    }

    await this.db.transaction(async (tx) => {
      const now = nowDb(this.config.timezone);

      await tx.run(
        'UPDATE users SET quota = quota - ?, used_quota = used_quota + ?, updated_at = ? WHERE id = ?',
        [quota, quota, now, user.id],
      );
      await tx.run(
        'UPDATE tokens SET used_quota = used_quota + ?, updated_at = ? WHERE id = ?',
        [quota, now, token.id],
      );
    });
  }

  async log(data) {
    try {
      const quotaPerUsd = await this.quotaPerUsd();

      await this.db.run(
        `INSERT INTO relay_logs
          (user_id, token_id, channel_id, model, prompt_tokens, completion_tokens, total_tokens,
           quota, amount, latency_ms, is_stream, is_estimated, status, error, ip, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
        [
          data.user_id,
          data.token_id,
          data.channel_id ?? null,
          data.model,
          asInt(data.prompt_tokens, 0),
          asInt(data.completion_tokens, 0),
          asInt(data.total_tokens, 0),
          asInt(data.quota, 0),
          this.amount(asInt(data.quota, 0), quotaPerUsd),
          asInt(data.latency_ms, 0),
          data.is_stream ? 1 : 0,
          data.is_estimated ? 1 : 0,
          asInt(data.status, 200),
          data.error ? truncate(data.error, 1000) : null,
          data.ip || null,
          data.created_at || nowDb(this.config.timezone),
        ],
      );
    } catch (error) {
      console.error('[billing] failed to write relay log', error.message);
    }
  }

  async logFailure({ token, user, model, error, status, start, stream, ip }) {
    await this.log({
      user_id: user?.id ?? token.user_id,
      token_id: token.id,
      channel_id: null,
      model,
      prompt_tokens: 0,
      completion_tokens: 0,
      total_tokens: 0,
      quota: 0,
      latency_ms: Math.max(0, Math.round(Date.now() - start)),
      is_stream: stream,
      is_estimated: false,
      status,
      error,
      ip,
    });
  }
}
