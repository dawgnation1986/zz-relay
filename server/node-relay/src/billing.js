import crypto from 'node:crypto';
import { asBool, asInt, nowDb, truncate } from './util.js';

function normalizeBillingOrder(value, legacy) {
  const allowed = ['plan', 'balance', 'points'];
  let list = Array.isArray(value) ? value : String(value || '').split(',');
  list = list.map((item) => String(item || '').trim()).filter((item) => allowed.includes(item));
  list = [...new Set(list)];

  if (!list.length) {
    list = legacy === 'points' ? ['points', 'plan', 'balance'] : ['plan', 'balance', 'points'];
  }

  for (const source of allowed) {
    if (!list.includes(source)) list.push(source);
  }

  return list.slice(0, 3);
}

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

  async availableTokens(userId) {
    if (!userId) {
      return 0;
    }

    const row = await this.db.get(
      `SELECT COALESCE(SUM(remaining), 0) AS total
       FROM token_grants
       WHERE user_id = ? AND remaining > 0
         AND (starts_at IS NULL OR starts_at <= ?)
         AND (expires_at IS NULL OR expires_at > ?)`,
      [userId, nowDb(this.config.timezone), nowDb(this.config.timezone)],
    );

    return asInt(row?.total, 0);
  }

  async preflightError(token, user) {
    if (!user) {
      return '账号不存在';
    }

    const tokenBalance = await this.availableTokens(user.id);

    if (Number(user.quota || 0) <= 0 && Number(user.points || 0) <= 0 && tokenBalance <= 0) {
      return '账户余额、套餐余额和额度均已用完，请先充值、转入或购买套餐';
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

  /**
   * 余额 / 套餐余额 / 额度三钱包扣费。1 额度 = 1 内部计量单位。
   * 余额优先：套餐余额 -> 账户余额 -> 额度；额度优先：额度 -> 套餐余额 -> 账户余额。
   *
   * @returns {Promise<{quota_cost:number,quota_charged:number,quota_remaining:number,points_charged:number,points_remaining:number,token_used:number,token_remaining:number,billing_source:string,billing_priority:string,billing_order:string[]}>}
   */
  async charge(token, user, cost, _totalTokens = 0, idempotencyKey = null) {
    const quotaCost = Math.max(0, asInt(cost, 0));

    if (quotaCost <= 0) {
      return {
        quota_cost: 0,
        quota_charged: 0,
        quota_remaining: Number(user?.quota || 0),
        points_charged: 0,
        points_remaining: Number(user?.points || 0),
        token_used: 0,
        token_remaining: await this.availableTokens(user?.id),
        billing_source: 'none',
        billing_priority: user?.billing_priority === 'points' ? 'points' : 'balance',
        billing_order: normalizeBillingOrder(user?.billing_order, user?.billing_priority),
      };
    }

    return this.db.transaction(async (tx) => {
      const now = nowDb(this.config.timezone);
      const lock = this.db.dialect === 'sqlite' ? '' : ' FOR UPDATE';
      const fresh = await tx.get(
        `SELECT id, quota, points, billing_priority, billing_order FROM users WHERE id = ? LIMIT 1${lock}`,
        [user.id],
      );

      if (!fresh) {
        throw new Error('账号不存在');
      }

      const order = normalizeBillingOrder(fresh.billing_order, fresh.billing_priority);
      const availableQuota = Math.max(0, asInt(fresh.quota, 0));
      const availablePoints = Math.max(0, asInt(fresh.points, 0));
      const grants = await tx.all(
        `SELECT id, subscription_id, remaining
         FROM token_grants
         WHERE user_id = ? AND remaining > 0
           AND (starts_at IS NULL OR starts_at <= ?)
           AND (expires_at IS NULL OR expires_at > ?)
         ORDER BY expires_at IS NULL, expires_at, id
         ${lock}`,
        [fresh.id, now, now],
      );
      const availablePlan = grants.reduce((sum, grant) => sum + asInt(grant.remaining, 0), 0);

      let remaining = quotaCost;
      let planUsed = 0;
      let quotaCharged = 0;
      let pointsCharged = 0;

      for (const source of order) {
        if (remaining <= 0) break;

        if (source === 'points') {
          const take = Math.min(availablePoints, remaining);
          pointsCharged += take;
          remaining -= take;
        } else if (source === 'plan') {
          const take = Math.min(availablePlan, remaining);
          planUsed += take;
          remaining -= take;
        } else {
          const take = Math.min(availableQuota, remaining);
          quotaCharged += take;
          remaining -= take;
        }
      }

      let left = planUsed;
      let actualPlanUsed = 0;
      const bySubscription = {};

      for (const grant of grants) {
        if (left <= 0) break;
        const take = Math.min(left, asInt(grant.remaining, 0));
        if (take <= 0) continue;

        const result = await tx.run(
          'UPDATE token_grants SET remaining = remaining - ?, updated_at = ? WHERE id = ? AND remaining >= ?',
          [take, now, grant.id, take],
        );
        if (!result?.changes) continue;

        left -= take;
        actualPlanUsed += take;
        if (grant.subscription_id) {
          bySubscription[grant.subscription_id] = (bySubscription[grant.subscription_id] || 0) + take;
        }
      }

      // 并发下套餐余额可能少扣；按用户顺序继续补扣套餐之后的来源。
      if (actualPlanUsed < planUsed) {
        let short = planUsed - actualPlanUsed;
        planUsed = actualPlanUsed;
        const planIndex = order.indexOf('plan');
        const afterPlan = planIndex >= 0 ? order.slice(planIndex + 1) : [];
        const fallback = planIndex >= 0 ? [...afterPlan, ...order.slice(0, planIndex)] : order;

        for (const source of fallback) {
          if (short <= 0) break;
          if (source === 'balance') {
            const add = Math.min(short, Math.max(0, availableQuota - quotaCharged));
            quotaCharged += add;
            short -= add;
          } else if (source === 'points') {
            const add = Math.min(short, Math.max(0, availablePoints - pointsCharged));
            pointsCharged += add;
            short -= add;
          }
        }
      }

      quotaCharged = Math.min(quotaCharged, availableQuota);
      pointsCharged = Math.min(pointsCharged, availablePoints);
      const ledgerKey = idempotencyKey || `api:${token.id}:${crypto.randomUUID()}`;

      await tx.run(
        `UPDATE users
         SET quota = ?, points = ?, used_quota = used_quota + ?, points_used = points_used + ?, token_used = token_used + ?, updated_at = ?
         WHERE id = ?`,
        [availableQuota - quotaCharged, availablePoints - pointsCharged, quotaCost, pointsCharged, planUsed, now, fresh.id],
      );
      await tx.run(
        'UPDATE tokens SET used_quota = used_quota + ?, updated_at = ? WHERE id = ?',
        [quotaCost, now, token.id],
      );

      for (const [subscriptionId, units] of Object.entries(bySubscription)) {
        await tx.run(
          'UPDATE user_subscriptions SET token_used = token_used + ? WHERE id = ?',
          [units, subscriptionId],
        );
      }

      if (quotaCharged > 0) {
        await tx.run(
          `INSERT INTO wallet_transactions
            (user_id, type, source, source_id, amount, balance_before, balance_after, currency,
             remark, idempotency_key, metadata, created_at, updated_at)
           VALUES (?, 'consume', 'api', ?, ?, ?, ?, 'CNY', ?, ?, ?, ?, ?)`,
          [
            fresh.id,
            token.id,
            -quotaCharged,
            availableQuota,
            availableQuota - quotaCharged,
            'API 调用扣费',
            `${ledgerKey}:balance`,
            JSON.stringify({ token_id: token.id, quota_cost: quotaCost }),
            now,
            now,
          ],
        );
      }

      if (pointsCharged > 0) {
        await tx.run(
          `INSERT INTO point_transactions
            (user_id, type, source, source_id, amount, balance_before, balance_after, remark,
             idempotency_key, metadata, created_at, updated_at)
           VALUES (?, 'consume', 'api', ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
          [
            fresh.id,
            token.id,
            -pointsCharged,
            availablePoints,
            availablePoints - pointsCharged,
            'API 调用扣费',
            `${ledgerKey}:points`,
            JSON.stringify({ token_id: token.id, quota_cost: quotaCost }),
            now,
            now,
          ],
        );
      }

      const sources = [];
      if (planUsed > 0) sources.push('plan_balance');
      if (quotaCharged > 0) sources.push('balance');
      if (pointsCharged > 0) sources.push('points');

      return {
        quota_cost: quotaCost,
        quota_charged: quotaCharged,
        quota_remaining: availableQuota - quotaCharged,
        points_charged: pointsCharged,
        points_remaining: availablePoints - pointsCharged,
        token_used: planUsed,
        token_remaining: Math.max(0, availablePlan - actualPlanUsed),
        billing_source: sources.length === 0 ? 'none' : (sources.length === 1 ? sources[0] : 'mixed'),
        billing_priority: order[0] === 'points' ? 'points' : 'balance',
        billing_order: order,
      };
    });
  }

  async log(data) {
    try {
      const quotaPerUsd = await this.quotaPerUsd();

      await this.db.run(
        `INSERT INTO relay_logs
          (user_id, token_id, channel_id, model, prompt_tokens, context_tokens, cached_tokens,
           cache_creation_tokens, completion_tokens, total_tokens, quota, quota_charged, token_quota, points_charged, billing_source,
           amount, latency_ms, is_stream, is_estimated, status, error, ip, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
        [
          data.user_id,
          data.token_id,
          data.channel_id ?? null,
          data.model,
          asInt(data.prompt_tokens, 0),
          asInt(data.context_tokens ?? data.prompt_tokens, 0),
          asInt(data.cached_tokens, 0),
          asInt(data.cache_creation_tokens, 0),
          asInt(data.completion_tokens, 0),
          asInt(data.total_tokens, 0),
          asInt(data.quota, 0),
          asInt(data.quota_charged, 0),
          asInt(data.token_quota, 0),
          asInt(data.points_charged, 0),
          data.billing_source || 'none',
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
      context_tokens: 0,
      cached_tokens: 0,
      cache_creation_tokens: 0,
      completion_tokens: 0,
      total_tokens: 0,
      quota: 0,
      token_quota: 0,
      points_charged: 0,
      billing_source: 'none',
      latency_ms: Math.max(0, Math.round(Date.now() - start)),
      is_stream: stream,
      is_estimated: false,
      status,
      error,
      ip,
    });
  }
}
