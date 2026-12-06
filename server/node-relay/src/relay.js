import {
  buildUpstream,
  makeStreamTranslator,
  transformJson,
} from './adapters.js';
import { candidateChannels, channelKey, channelType } from './channels.js';
import { estimateMessages, estimatePrompt, estimateText, maxOutputTokens } from './estimate.js';
import {
  openSse,
  sendError,
  sendJson,
  startHeartbeat,
  writeSseData,
  writeSseDone,
  writeSseError,
} from './http.js';
import { fetchJson, openStream, readSseLines } from './upstream.js';
import { asInt } from './util.js';

export class Relay {
  constructor({ db, config, billing, rateLimiter, logger }) {
    this.db = db;
    this.config = config;
    this.billing = billing;
    this.rateLimiter = rateLimiter;
    this.logger = logger;
  }

  async handle(req, res, { token, user, payload, endpoint, ip }) {
    const start = Date.now();
    const model = String(payload?.model || '').trim();

    if (model === '') {
      sendError(res, 400, '缺少 model 参数', 'invalid_request_error');
      return;
    }

    if (!this.tokenAllowsModel(token, model)) {
      sendError(res, 403, `该 API Key 不允许使用模型 ${model}`, 'model_not_allowed');
      return;
    }

    const price = await this.db.get(
      'SELECT * FROM model_prices WHERE model = ? AND enabled = 1 LIMIT 1',
      [model],
    );

    if (!price) {
      sendError(res, 404, `模型 ${model} 未配置价格，请联系管理员在「模型价格」中添加`, 'model_not_found');
      return;
    }

    if (Array.isArray(payload?.tools) && payload.tools.length > 0 && !Number(price.supports_tools)) {
      sendError(res, 400, `模型 ${model} 未启用工具调用，请先在「模型价格」中开启工具能力`, 'tools_not_supported');
      return;
    }

    const prepared = this.preparePayload(payload, price, endpoint);

    if (endpoint !== 'chat' && Boolean(prepared.stream)) {
      sendError(res, 400, 'Completions 和 Embeddings 暂不支持流式返回，请去掉 stream 参数', 'invalid_request_error');
      return;
    }

    const preflight = await this.billing.preflightError(token, user);

    if (preflight) {
      sendError(res, 402, preflight, 'insufficient_quota');
      return;
    }

    const promptTokens = estimatePrompt(prepared);
    const maxOutput = maxOutputTokens(prepared);
    let lease = null;

    try {
      lease = await this.rateLimiter.acquire(token, promptTokens, maxOutput);
    } catch (error) {
      sendError(res, error.status || 429, error.message, error.type || 'rate_limit_error', {
        'Retry-After': String(error.retryAfter || 60),
      });
      return;
    }

    let released = false;
    const release = async () => {
      if (released) return;
      released = true;
      await this.rateLimiter.release(lease).catch(() => {});
    };

    let activeDeadline = null;
    const onClose = () => {
      if (!res.writableEnded) {
        activeDeadline?.abort?.();
        release();
      }
    };

    res.once('close', onClose);

    try {
      const channels = await candidateChannels(this.db, model, endpoint);

      if (channels.length === 0) {
        await this.billing.logFailure({
          token,
          user,
          model,
          error: `模型 ${model} 没有可用的上游渠道`,
          status: 503,
          start,
          stream: Boolean(prepared.stream),
          ip,
        });
        sendError(res, 503, `模型 ${model} 没有可用的上游渠道`, 'no_channel');
        return;
      }

      const stream = endpoint === 'chat' && Boolean(prepared.stream);

      if (stream) {
        await this.handleStream(req, res, {
          token,
          user,
          price,
          model,
          payload: prepared,
          channels,
          endpoint,
          ip,
          start,
          setDeadline: (deadline) => { activeDeadline = deadline; },
        });
      } else {
        await this.handleJson(req, res, {
          token,
          user,
          price,
          model,
          payload: prepared,
          channels,
          endpoint,
          ip,
          start,
        });
      }
    } finally {
      res.removeListener('close', onClose);
      await release();
    }
  }

  async handleJson(req, res, { token, user, price, model, payload, channels, endpoint, ip, start }) {
    let lastError = '所有渠道均不可用';
    let lastStatus = 502;
    const maxAttempts = Math.max(1, this.config.relay.maxRetry);

    for (let attempt = 0; attempt < Math.min(maxAttempts, channels.length); attempt += 1) {
      const channel = channels[attempt];

      try {
        const upstream = buildUpstream(channel, endpoint, payload, false, {
          anthropicVersion: req.headers['anthropic-version'],
        });
        upstream.headers['x-api-key'] = upstream.headers['x-api-key'] || '';
        upstream.headers.Authorization = upstream.headers.Authorization || '';

        // 渠道密钥是加密存储的，buildUpstream 不能直接拿数据库里的密文。
        const key = channelKey(channel, this.config.appKey);
        this.applyChannelKey(upstream, channel, key);

        const result = await fetchJson(upstream.url, upstream.headers, upstream.body, this.config);

        if (!result.ok) {
          lastError = result.error;
          lastStatus = result.status || 502;
          this.logger.warn(`[relay] ${channel.name || channel.id} json failed: ${result.status} ${result.error}`);
          continue;
        }

        const transformed = transformJson(result.json, upstream.adapter, endpoint, model, payload);

        const billing = await this.finishSuccess({ token, user, price, model, channel, usage: transformed.usage, estimated: transformed.estimated, stream: false, start, ip });

        sendJson(res, 200, this.attachBilling(transformed.body, transformed.usage, billing), this.billingHeaders(billing));
        return;
      } catch (error) {
        lastError = error.message || '上游返回异常';
        lastStatus = error.status || 502;
        this.logger.warn(`[relay] ${channel.name || channel.id} json exception: ${lastError}`);
      }
    }

    await this.billing.logFailure({ token, user, model, error: lastError, status: lastStatus, start, stream: false, ip });
    sendError(res, lastStatus >= 400 ? lastStatus : 502, lastError, 'upstream_error');
  }

  async handleStream(req, res, { token, user, price, model, payload, channels, endpoint, ip, start, setDeadline }) {
    let lastError = '所有渠道均不可用';
    let lastStatus = 502;
    const maxAttempts = Math.max(1, this.config.relay.maxRetry);

    for (let attempt = 0; attempt < Math.min(maxAttempts, channels.length); attempt += 1) {
      const channel = channels[attempt];
      let opening = null;

      try {
        const upstream = buildUpstream(channel, endpoint, payload, true, {
          anthropicVersion: req.headers['anthropic-version'],
        });
        const key = channelKey(channel, this.config.appKey);
        this.applyChannelKey(upstream, channel, key);

        opening = await openStream(upstream.url, upstream.headers, upstream.body, this.config);

        if (!opening.ok) {
          lastError = opening.error;
          lastStatus = opening.status || 502;
          this.logger.warn(`[relay] ${channel.name || channel.id} stream failed: ${opening.status} ${opening.error}`);
          continue;
        }

        const contentType = opening.contentType || '';
        const deadline = opening.deadline;
        setDeadline(deadline);

        if (contentType.includes('application/json')) {
          deadline.pauseIdle?.();
          const text = await opening.response.text();
          deadline.close();

          const parsed = safeJson(text);

          if (!parsed || parsed.error) {
            lastError = parsed?.error?.message || (parsed ? JSON.stringify(parsed.error) : '上游返回了非流式 JSON');
            lastStatus = 502;
            continue;
          }

          const transformed = transformJson(parsed, upstream.adapter, endpoint, model, payload);
          const usage = this.finalUsage({ usage: transformed.usage, text: '' }, payload);
          const billing = await this.finishSuccess({ token, user, price, model, channel, usage, estimated: transformed.estimated, stream: true, start, ip });

          openSse(res);
          await writeSseData(res, this.messageToChunk(transformed.body, model));
          await writeSseData(res, this.billingChunk({ model }, usage, billing));
          await writeSseDone(res);
          res.end();

          return;
        }

        openSse(res);
        const stopHeartbeat = startHeartbeat(res);
        const translator = makeStreamTranslator(upstream.adapter, endpoint, model);
        let upstreamDone = false;
        let sent = false;
        let eventType = '';

        try {
          await readSseLines(opening.response, deadline, async (line) => {
            if (res.destroyed) {
              deadline.abort?.();
              return;
            }

            if (line === '' || line.startsWith(':')) {
              return;
            }

            if (line.startsWith('event:')) {
              eventType = line.slice(6).trim();
              return;
            }

            if (!line.startsWith('data:')) {
              return;
            }

            const data = line.slice(5).trim();

            if (data === '') {
              return;
            }

            if (data === '[DONE]') {
              upstreamDone = true;
              return;
            }

            const event = safeJson(data);

            if (!event) {
              return;
            }

            if (eventType && !event.type) {
              event.type = eventType;
            }

            if (event.error) {
              throw new Error(event.error.message || '上游流式响应返回错误');
            }

            const chunks = translator.onEvent(event);
            sent = sent || chunks.length > 0;

            for (const chunk of chunks) {
              await writeSseData(res, chunk);
            }
          });
        } catch (error) {
          if (!res.headersSent) {
            lastError = error.message;
            lastStatus = 502;
            continue;
          }

          await writeSseError(res, error.message || '上游流式响应中断');
          await writeSseDone(res);
          res.end();
          await this.billing.logFailure({
            token,
            user,
            model,
            error: error.message || '上游流式响应中断',
            status: 502,
            start,
            stream: true,
            ip,
          });
          return;
        } finally {
          stopHeartbeat();
          deadline.close();
          setDeadline(null);
        }

        const finalChunks = translator.finalize();
        const usage = this.finalUsage(translator.ctx, payload);

        for (const chunk of finalChunks) {
          await writeSseData(res, chunk);
          sent = true;
        }

        if (!sent) {
          lastError = '上游没有返回任何数据';
          lastStatus = 502;
          await writeSseError(res, lastError);
          await writeSseDone(res);
          res.end();
          await this.billing.logFailure({ token, user, model, error: lastError, status: lastStatus, start, stream: true, ip });
          return;
        }

        const billing = await this.finishSuccess({ token, user, price, model, channel, usage, estimated: usage.estimated, stream: true, start, ip });

        await writeSseData(res, this.billingChunk(translator.ctx, usage, billing));
        await writeSseDone(res);
        res.end();
        return;
      } catch (error) {
        lastError = error.message || '上游返回异常';
        lastStatus = error.status || 502;
        this.logger.warn(`[relay] ${channel.name || channel.id} stream exception: ${lastError}`);
        opening?.deadline?.close?.();
        setDeadline(null);
      }
    }

    await this.billing.logFailure({ token, user, model, error: lastError, status: lastStatus, start, stream: true, ip });
    sendError(res, lastStatus >= 400 ? lastStatus : 502, lastError, 'upstream_error');
  }

  applyChannelKey(upstream, channel, key) {
    if (channelType(channel) === 'anthropic') {
      upstream.headers['x-api-key'] = key;
    } else if (channelType(channel) === 'gemini') {
      upstream.headers['x-goog-api-key'] = key;
    } else if (channelType(channel) === 'azure') {
      upstream.headers['api-key'] = key;
    } else {
      upstream.headers.Authorization = `Bearer ${key}`;
    }
  }

  finalUsage(ctx, payload) {
    const usage = {
      prompt_tokens: asInt(ctx.usage?.prompt_tokens, 0),
      context_tokens: asInt(ctx.usage?.context_tokens, 0),
      cached_tokens: asInt(ctx.usage?.cached_tokens, 0),
      cache_creation_tokens: asInt(ctx.usage?.cache_creation_tokens, 0),
      completion_tokens: asInt(ctx.usage?.completion_tokens, 0),
      total_tokens: asInt(ctx.usage?.total_tokens, 0),
    };
    let estimated = false;

    if (usage.prompt_tokens === 0) {
      usage.prompt_tokens = estimatePrompt(payload);
      estimated = true;
    }

    if (usage.context_tokens === 0) {
      usage.context_tokens = usage.prompt_tokens;
    }

    if (usage.completion_tokens === 0 && ctx.text !== '') {
      usage.completion_tokens = estimateText(ctx.text);
      estimated = true;
    }

    usage.total_tokens = usage.prompt_tokens + usage.completion_tokens;

    return { ...usage, estimated };
  }

  async finishSuccess({ token, user, price, model, channel, usage, estimated, stream, start, ip }) {
    const normalized = {
      prompt_tokens: asInt(usage.prompt_tokens, 0),
      context_tokens: asInt(usage.context_tokens ?? usage.prompt_tokens, 0),
      cached_tokens: asInt(usage.cached_tokens, 0),
      cache_creation_tokens: asInt(usage.cache_creation_tokens, 0),
      completion_tokens: asInt(usage.completion_tokens, 0),
      total_tokens: asInt(usage.total_tokens, 0),
    };

    if (normalized.total_tokens === 0) {
      normalized.total_tokens = normalized.prompt_tokens + normalized.completion_tokens;
    }

    const cost = this.billing.calculate(price, normalized.prompt_tokens, normalized.completion_tokens);
    let billing = {
      quota_cost: cost,
      quota_charged: 0,
      quota_remaining: Number(user.quota || 0),
      points_charged: 0,
      points_remaining: Number(user.points || 0),
      token_used: 0,
      token_remaining: await this.billing.availableTokens(user.id),
      billing_source: 'none',
      billing_priority: user.billing_priority === 'points' ? 'points' : 'balance',
      billing_order: String(user.billing_order || 'plan,balance,points').split(','),
    };

    if (cost > 0) {
      try {
        billing = await this.billing.charge(token, user, cost, normalized.total_tokens);
      } catch (error) {
        this.logger.error(`[billing] charge failed for token ${token.id}: ${error.message}`);
      }
    }

    await this.billing.log({
      user_id: user.id,
      token_id: token.id,
      channel_id: channel.id,
      model,
      prompt_tokens: normalized.prompt_tokens,
      context_tokens: normalized.context_tokens,
      cached_tokens: normalized.cached_tokens,
      cache_creation_tokens: normalized.cache_creation_tokens,
      completion_tokens: normalized.completion_tokens,
      total_tokens: normalized.total_tokens,
      quota: cost,
      quota_charged: billing.quota_charged || 0,
      token_quota: billing.token_used || 0,
      points_charged: billing.points_charged || 0,
      billing_source: billing.billing_source || 'none',
      latency_ms: Math.max(0, Date.now() - start),
      is_stream: stream,
      is_estimated: estimated,
      status: 200,
      error: null,
      ip,
    });

    return billing;
  }

  attachBilling(body, usage, billing) {
    if (!body || typeof body !== 'object' || Array.isArray(body)) {
      return body;
    }

    const contextTokens = asInt(usage?.context_tokens ?? usage?.prompt_tokens, 0);
    const cachedTokens = asInt(usage?.cached_tokens, 0);

    if (!body.usage || typeof body.usage !== 'object' || Array.isArray(body.usage)) {
      body.usage = {};
    }

    Object.assign(body.usage, {
      context_tokens: contextTokens,
      cached_tokens: cachedTokens,
      cache_creation_tokens: asInt(usage?.cache_creation_tokens, 0),
      quota_cost: asInt(billing.quota_cost, 0),
      quota_charged: asInt(billing.quota_charged, 0),
      quota_remaining: asInt(billing.quota_remaining, 0),
      points_charged: asInt(billing.points_charged, 0),
      points_remaining: asInt(billing.points_remaining, 0),
      token_quota_used: asInt(billing.token_used, 0),
      token_quota_remaining: asInt(billing.token_remaining, 0),
      billing_source: billing.billing_source || 'none',
      billing_priority: billing.billing_priority || 'balance',
      billing_order: billing.billing_order || String(user.billing_order || 'plan,balance,points').split(','),
    });

    if (cachedTokens > 0) {
      body.usage.prompt_tokens_details = {
        ...(body.usage.prompt_tokens_details || {}),
        cached_tokens: cachedTokens,
      };
    }

    body.billing = {
      quota_cost: asInt(billing.quota_cost, 0),
      quota_charged: asInt(billing.quota_charged, 0),
      quota_remaining: asInt(billing.quota_remaining, 0),
      points_charged: asInt(billing.points_charged, 0),
      points_remaining: asInt(billing.points_remaining, 0),
      token_quota_used: asInt(billing.token_used, 0),
      token_quota_remaining: asInt(billing.token_remaining, 0),
      source: billing.billing_source || 'none',
      priority: billing.billing_priority || 'balance',
      order: billing.billing_order || String(user.billing_order || 'plan,balance,points').split(','),
    };

    return body;
  }

  billingHeaders(billing) {
    return {
      'X-Quota-Cost': String(asInt(billing.quota_cost, 0)),
      'X-Quota-Remaining': String(asInt(billing.quota_remaining, 0)),
      'X-Token-Quota-Used': String(asInt(billing.token_used, 0)),
      'X-Token-Quota-Remaining': String(asInt(billing.token_remaining, 0)),
      'X-Points-Charged': String(asInt(billing.points_charged, 0)),
      'X-Points-Remaining': String(asInt(billing.points_remaining, 0)),
      'X-Billing-Source': billing.billing_source || 'none',
      'X-Billing-Priority': billing.billing_priority || 'balance',
      'X-Billing-Order': (billing.billing_order || []).join ? billing.billing_order.join(',') : 'plan,balance,points',
    };
  }

  billingChunk(ctx, usage, billing) {
    return {
      id: ctx.id || `chatcmpl-${Date.now()}`,
      object: 'chat.completion.chunk',
      created: ctx.created || Math.floor(Date.now() / 1000),
      model: ctx.model || '',
      choices: [],
      usage: {
        prompt_tokens: asInt(usage.prompt_tokens, 0),
        context_tokens: asInt(usage.context_tokens ?? usage.prompt_tokens, 0),
        cached_tokens: asInt(usage.cached_tokens, 0),
        cache_creation_tokens: asInt(usage.cache_creation_tokens, 0),
        completion_tokens: asInt(usage.completion_tokens, 0),
        total_tokens: asInt(usage.total_tokens, 0),
        quota_cost: asInt(billing.quota_cost, 0),
        quota_charged: asInt(billing.quota_charged, 0),
        quota_remaining: asInt(billing.quota_remaining, 0),
        points_charged: asInt(billing.points_charged, 0),
        points_remaining: asInt(billing.points_remaining, 0),
        token_quota_used: asInt(billing.token_used, 0),
        token_quota_remaining: asInt(billing.token_remaining, 0),
        billing_source: billing.billing_source || 'none',
        billing_priority: billing.billing_priority || 'balance',
        billing_order: billing.billing_order || [],
      },
      billing: {
        quota_cost: asInt(billing.quota_cost, 0),
        quota_charged: asInt(billing.quota_charged, 0),
        quota_remaining: asInt(billing.quota_remaining, 0),
        points_charged: asInt(billing.points_charged, 0),
        points_remaining: asInt(billing.points_remaining, 0),
        token_quota_used: asInt(billing.token_used, 0),
        token_quota_remaining: asInt(billing.token_remaining, 0),
        source: billing.billing_source || 'none',
        priority: billing.billing_priority || 'balance',
        order: billing.billing_order || [],
      },
    };
  }

  preparePayload(payload, price, endpoint) {
    const result = JSON.parse(JSON.stringify(payload));

    if (endpoint !== 'chat' || !Array.isArray(result.messages)) {
      return result;
    }

    const maxOutput = asInt(price.max_output, 0);

    if (result.max_tokens === undefined && result.max_completion_tokens === undefined && maxOutput > 0) {
      result.max_tokens = maxOutput;
    }

    if (!this.config.relay.contextCompress || asInt(price.context_window, 0) <= 0) {
      return result;
    }

    const contextWindow = asInt(price.context_window, 0);
    const budget = Math.max(2048, contextWindow - maxOutput);
    const messages = result.messages;

    if (estimateMessages(messages) <= budget) {
      return result;
    }

    const systems = messages.filter((message) => ['system', 'developer'].includes(message?.role));
    const rest = messages.filter((message) => !['system', 'developer'].includes(message?.role));
    let removed = 0;

    while (rest.length > this.config.relay.contextKeepRecent && estimateMessages([...systems, ...rest]) > budget) {
      rest.shift();
      removed += 1;
    }

    if (removed > 0) {
      result.messages = [
        ...systems,
        { role: 'system', content: `较早的 ${removed} 条对话因超出上下文窗口已被压缩省略，请基于剩余上下文继续回答。` },
        ...rest,
      ];
    }

    return result;
  }

  messageToChunk(body, model) {
    const choice = body.choices?.[0] || {};
    const message = choice.message || { role: 'assistant', content: '' };

    return {
      id: body.id || `chatcmpl-${Date.now()}`,
      object: 'chat.completion.chunk',
      created: body.created || Math.floor(Date.now() / 1000),
      model,
      choices: [{
        index: 0,
        delta: message,
        finish_reason: choice.finish_reason || 'stop',
      }],
      usage: body.usage || { prompt_tokens: 0, completion_tokens: 0, total_tokens: 0 },
    };
  }

  tokenAllowsModel(token, model) {
    const list = String(token.allowed_models || '')
      .split(/[\s,，]+/u)
      .map((item) => item.trim())
      .filter(Boolean);

    return list.length === 0 || list.includes('*') || list.includes(model);
  }
}

function safeJson(text) {
  try {
    return JSON.parse(text);
  } catch {
    return null;
  }
}
