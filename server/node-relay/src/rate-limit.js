import { addSecondsDb, asInt, nowDb } from './util.js';

export class RateLimiter {
  constructor(db, config) {
    this.db = db;
    this.config = config;
  }

  async acquire(token, promptTokens = 0, maxOutput = 0) {
    const minute = Math.floor(Date.now() / 60000);
    const rpm = asInt(token.rpm_limit, 0);
    const tpm = asInt(token.tpm_limit, 0);
    const concurrency = asInt(token.concurrency_limit, 0);
    const timezone = this.config.timezone;

    if (rpm > 0) {
      const count = await this.hit(`rpm:${token.id}:${minute}`, 70, 1, timezone);

      if (count > rpm) {
        const error = new Error(`该 API Key 每分钟最多 ${rpm} 次请求`);
        error.status = 429;
        error.type = 'rate_limit_error';
        error.retryAfter = 60;
        error.limitType = 'rpm';
        throw error;
      }
    }

    if (tpm > 0) {
      const estimate = Math.max(1, promptTokens) + Math.max(0, maxOutput);

      if (estimate > tpm) {
        const error = new Error(`本次请求预计 ${estimate} tokens，超过该 Key 每分钟 ${tpm} tokens 的限制`);
        error.status = 429;
        error.type = 'rate_limit_error';
        error.retryAfter = 60;
        error.limitType = 'tpm';
        throw error;
      }

      const count = await this.hit(`tpm:${token.id}:${minute}`, 70, estimate, timezone);

      if (count > tpm) {
        const error = new Error(`该 API Key 每分钟最多 ${tpm} tokens`);
        error.status = 429;
        error.type = 'rate_limit_error';
        error.retryAfter = 60;
        error.limitType = 'tpm';
        throw error;
      }
    }

    let concurrencyKey = null;

    if (concurrency > 0) {
      concurrencyKey = `concurrent:${token.id}`;
      const active = await this.hit(concurrencyKey, 300, 1, timezone);

      if (active > concurrency) {
        await this.decrement(concurrencyKey);
        const error = new Error(`该 API Key 最多同时 ${concurrency} 个请求`);
        error.status = 429;
        error.type = 'rate_limit_error';
        error.retryAfter = 5;
        error.limitType = 'concurrency';
        throw error;
      }
    }

    await this.cleanup();

    return {
      token_id: token.id,
      concurrency_key: concurrencyKey,
    };
  }

  async release(lease) {
    if (!lease?.concurrency_key) {
      return;
    }

    await this.decrement(lease.concurrency_key);
  }

  async hit(key, ttlSeconds, amount, timezone) {
    const now = nowDb(timezone);
    const expires = addSecondsDb(ttlSeconds, timezone);

    if (this.db.dialect === 'mysql') {
      await this.db.run(
        `INSERT INTO rate_limit_counters (\`key\`, value, expires_at) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE
           value = IF(expires_at <= ?, ?, value + ?),
           expires_at = IF(expires_at <= ?, ?, expires_at)`,
        [key, amount, expires, now, amount, amount, now, expires],
      );
    } else {
      await this.db.run(
        `INSERT INTO rate_limit_counters (\`key\`, value, expires_at) VALUES (?, ?, ?)
         ON CONFLICT(\`key\`) DO UPDATE SET
           value = CASE WHEN expires_at <= ? THEN ? ELSE value + ? END,
           expires_at = CASE WHEN expires_at <= ? THEN ? ELSE expires_at END`,
        [key, amount, expires, now, amount, amount, now, expires],
      );
    }

    const row = await this.db.get('SELECT value FROM rate_limit_counters WHERE `key` = ?', [key]);

    return asInt(row?.value, 0);
  }

  async decrement(key) {
    await this.db.run(
      'UPDATE rate_limit_counters SET value = CASE WHEN value > 0 THEN value - 1 ELSE 0 END WHERE `key` = ?',
      [key],
    );
    await this.db.run('DELETE FROM rate_limit_counters WHERE `key` = ? AND value <= 0', [key]);
  }

  async cleanup() {
    if (Math.floor(Math.random() * 200) !== 0) {
      return;
    }

    const cutoff = addSecondsDb(-60, this.config.timezone);
    await this.db.run('DELETE FROM rate_limit_counters WHERE expires_at < ?', [cutoff]);
  }
}
