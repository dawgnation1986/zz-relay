import crypto from 'node:crypto';
import { channelType, upstreamModel } from './channels.js';
import { estimatePrompt, estimateText } from './estimate.js';
import { normalizeChatResponse } from './tool-call-normalizer.js';
import { truncate } from './util.js';

const ANTHROPIC_VERSION = '2023-06-01';

function randomToken(prefix) {
  return `${prefix}${crypto.randomBytes(8).toString('hex')}`;
}

function asObject(value) {
  return value && typeof value === 'object' && !Array.isArray(value) ? value : {};
}

function stripBase(value) {
  return String(value || '').replace(/\/+$/, '');
}

export function extractError(text, status = 502) {
  try {
    const parsed = JSON.parse(text);
    const message = parsed?.error?.message
      || parsed?.message
      || parsed?.error?.error?.message
      || parsed?.error?.msg;

    if (typeof message === 'string' && message !== '') {
      return message;
    }
  } catch {
    // fall through to text
  }

  const plain = String(text || '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();

  return plain ? truncate(plain, 300) : `上游返回 HTTP ${status}`;
}

export function joinUrl(base, path) {
  const normalized = stripBase(base);

  for (const suffix of ['/chat/completions', '/completions', '/embeddings', '/images/generations', '/messages']) {
    if (normalized.endsWith(suffix)) {
      return normalized;
    }
  }

  if (normalized.endsWith('/v1') && path.startsWith('/v1/')) {
    return `${normalized}${path.slice(3)}`;
  }

  return `${normalized}${path}`;
}

function openAiUrl(channel, base, model, endpoint) {
  const path = endpoint === 'completions'
    ? '/v1/completions'
    : endpoint === 'embeddings'
      ? '/v1/embeddings'
      : '/v1/chat/completions';

  if (channelType(channel) === 'azure') {
    if (base.includes('/deployments/')) {
      return `${base}${path}`;
    }

    let apiBase = base;
    let version = '2024-06-01';

    if (apiBase.includes('?')) {
      const [before, query] = apiBase.split('?', 2);
      apiBase = before;
      version = query;
    }

    return `${stripBase(apiBase)}/openai/deployments/${encodeURIComponent(model)}${path}?api-version=${version}`;
  }

  return joinUrl(base, path);
}

function geminiUrl(base, model, stream) {
  const normalized = stripBase(base);
  const action = stream ? ':streamGenerateContent?alt=sse' : ':generateContent';

  if (normalized.endsWith('/v1beta') || normalized.endsWith('/v1')) {
    return `${normalized}/models/${encodeURIComponent(model)}${action}`;
  }

  return `${normalized}/v1beta/models/${encodeURIComponent(model)}${action}`;
}

export function buildUpstream(channel, endpoint, payload, stream, options = {}) {
  const type = channelType(channel);
  const adapter = type === 'anthropic' ? 'anthropic' : type === 'gemini' ? 'gemini' : 'openai';
  const model = String(payload.model || '');
  const upstream = upstreamModel(channel, model);
  const base = stripBase(channel.base_url);
  const body = JSON.parse(JSON.stringify(payload));

  if (adapter === 'anthropic' && endpoint === 'chat') {
    return {
      adapter,
      url: joinUrl(base, '/v1/messages'),
      headers: {
        'Content-Type': 'application/json',
        'x-api-key': String(channel.api_key || ''),
        'anthropic-version': String(options.anthropicVersion || ANTHROPIC_VERSION),
        Accept: stream ? 'text/event-stream' : 'application/json',
      },
      body: anthropicBuildBody(payload, upstream, stream),
    };
  }

  if (adapter === 'gemini' && endpoint === 'chat') {
    return {
      adapter,
      url: geminiUrl(base, upstream, stream),
      headers: {
        'Content-Type': 'application/json',
        'x-goog-api-key': String(channel.api_key || ''),
        Accept: stream ? 'text/event-stream' : 'application/json',
      },
      body: geminiBuildBody(payload, upstream),
    };
  }

  body.model = upstream;

  if (stream && !body.stream_options) {
    body.stream_options = { include_usage: true };
  }

  const headers = {
    'Content-Type': 'application/json',
    Accept: stream ? 'text/event-stream' : 'application/json',
  };

  if (type === 'azure') {
    headers['api-key'] = String(channel.api_key || '');
  } else {
    headers.Authorization = `Bearer ${String(channel.api_key || '')}`;
  }

  return {
    adapter,
    url: openAiUrl(channel, base, upstream, endpoint),
    headers,
    body,
  };
}

export function transformJson(body, adapter, endpoint, clientModel, payload) {
  if (!body || typeof body !== 'object') {
    throw new Error('上游返回了非 JSON 内容');
  }

  if (body.error) {
    throw new Error(extractError(JSON.stringify(body)));
  }

  if (endpoint === 'chat' && adapter === 'anthropic') {
    return {
      body: anthropicToOpenAi(body, clientModel),
      usage: anthropicUsage(body),
      estimated: false,
    };
  }

  if (endpoint === 'chat' && adapter === 'gemini') {
    return {
      body: geminiToOpenAi(body, clientModel),
      usage: geminiUsage(body.usageMetadata || {}),
      estimated: false,
    };
  }

  const result = endpoint === 'chat'
    ? normalizeChatResponse({ ...body, model: clientModel })
    : { ...body, model: clientModel };
  let usage = {
    prompt_tokens: Number(body.usage?.prompt_tokens || 0),
    context_tokens: Number(body.usage?.context_tokens || body.usage?.prompt_tokens || 0),
    cached_tokens: Number(body.usage?.prompt_tokens_details?.cached_tokens || body.usage?.cached_tokens || 0),
    cache_creation_tokens: Number(body.usage?.cache_creation_input_tokens || 0),
    completion_tokens: Number(body.usage?.completion_tokens || 0),
    total_tokens: Number(body.usage?.total_tokens || 0),
  };
  let estimated = false;

  if (usage.prompt_tokens === 0) {
    usage.prompt_tokens = estimatePrompt(payload);
    usage.context_tokens = usage.prompt_tokens;
    estimated = true;
  }

  if (usage.completion_tokens === 0 && endpoint === 'chat') {
    let text = '';

    for (const choice of body.choices || []) {
      if (typeof choice?.message?.content === 'string') {
        text += choice.message.content;
      }
    }

    if (text !== '') {
      usage.completion_tokens = estimateText(text);
      estimated = true;
    }
  }

  usage.total_tokens = Number(usage.prompt_tokens || 0) + Number(usage.completion_tokens || 0);

  return { body: result, usage, estimated };
}

export function makeStreamTranslator(adapter, endpoint, model) {
  const ctx = {
    id: randomToken('chatcmpl-'),
    created: Math.floor(Date.now() / 1000),
    model,
    usage: { prompt_tokens: 0, context_tokens: 0, cached_tokens: 0, cache_creation_tokens: 0, completion_tokens: 0, total_tokens: 0 },
    text: '',
    reasoning: '',
    finish: null,
    started: false,
    done: false,
  };

  return {
    ctx,
    onEvent(event) {
      if (!event || typeof event !== 'object') {
        return [];
      }

      if (endpoint === 'chat' && adapter === 'anthropic') {
        return anthropicStreamEvent(event, ctx);
      }

      if (endpoint === 'chat' && adapter === 'gemini') {
        return geminiStreamEvent(event, ctx);
      }

      if (event.usage && typeof event.usage === 'object') {
        const prompt = Number(event.usage.prompt_tokens || 0);
        ctx.usage = {
          prompt_tokens: prompt,
          context_tokens: prompt,
          cached_tokens: Number(event.usage.prompt_tokens_details?.cached_tokens || event.usage.cached_tokens || 0),
          cache_creation_tokens: Number(event.usage.cache_creation_input_tokens || 0),
          completion_tokens: Number(event.usage.completion_tokens || 0),
          total_tokens: Number(event.usage.total_tokens || 0),
        };
      }

      const choice = event.choices?.[0];
      const delta = choice?.delta || {};

      if (typeof delta.content === 'string') {
        ctx.text += delta.content;
      }

      if (typeof delta.reasoning_content === 'string') {
        ctx.reasoning += delta.reasoning_content;
      }

      if (choice?.finish_reason) {
        ctx.finish = choice.finish_reason;
      }

      ctx.started = true;

      return [event];
    },
    finalize() {
      if (endpoint !== 'chat') {
        return [];
      }

      if (adapter === 'anthropic') {
        if (ctx.done) {
          return [];
        }

        ctx.done = true;

        return [openAiChunk(ctx, [], ctx.finish || 'stop', true)];
      }

      if (adapter === 'gemini') {
        if (ctx.done) {
          return [];
        }

        ctx.done = true;

        return [geminiFinalChunk(ctx)];
      }

      return [];
    },
  };
}

export function openAiUsageFromBody(body) {
  return {
    prompt_tokens: Number(body?.usage?.prompt_tokens || 0),
    completion_tokens: Number(body?.usage?.completion_tokens || 0),
    total_tokens: Number(body?.usage?.total_tokens || 0),
  };
}

/* -------------------------------------------------------------------------- */
/* OpenAI / OpenAI-compatible                                                 */
/* -------------------------------------------------------------------------- */

export function openAiChunk(ctx, delta, finish, withUsage = false) {
  const chunk = {
    id: ctx.id || randomToken('chatcmpl-'),
    object: 'chat.completion.chunk',
    created: ctx.created || Math.floor(Date.now() / 1000),
    model: ctx.model || '',
    choices: [{
      index: 0,
      delta,
      finish_reason: finish ?? null,
    }],
  };

  if (withUsage) {
    chunk.usage = {
      prompt_tokens: Number(ctx.usage?.prompt_tokens || 0),
      context_tokens: Number(ctx.usage?.context_tokens || ctx.usage?.prompt_tokens || 0),
      cached_tokens: Number(ctx.usage?.cached_tokens || 0),
      cache_creation_tokens: Number(ctx.usage?.cache_creation_tokens || 0),
      completion_tokens: Number(ctx.usage?.completion_tokens || 0),
      total_tokens: Number(ctx.usage?.total_tokens || 0),
    };
  }

  return chunk;
}

/* -------------------------------------------------------------------------- */
/* Anthropic                                                                  */
/* -------------------------------------------------------------------------- */

export function anthropicBuildBody(payload, model, stream) {
  const messages = [];
  let system = '';

  for (const message of payload.messages || []) {
    const role = message?.role || 'user';
    const content = message?.content ?? '';

    if (role === 'system' || role === 'developer') {
      const text = flattenContent(content);
      system += `${system === '' ? '' : '\n\n'}${text}`;
      continue;
    }

    if (role === 'tool') {
      const block = {
        type: 'tool_result',
        tool_use_id: String(message.tool_call_id || ''),
        content: flattenContent(content),
      };

      if (messages.length > 0 && messages[messages.length - 1].role === 'user') {
        messages[messages.length - 1].content.push(block);
      } else {
        messages.push({ role: 'user', content: [block] });
      }

      continue;
    }

    const normalizedRole = role === 'assistant' ? 'assistant' : 'user';
    const blocks = anthropicContentBlocks(content);

    if (normalizedRole === 'assistant' && Array.isArray(message.tool_calls)) {
      for (const call of message.tool_calls) {
        const fn = call?.function || {};
        const args = typeof fn.arguments === 'string' ? safeJson(fn.arguments, {}) : fn.arguments;
        blocks.push({
          type: 'tool_use',
          id: String(call?.id || randomToken('toolu_')),
          name: String(fn.name || ''),
          input: asObject(args),
        });
      }
    }

    if (blocks.length === 0) {
      blocks.push({ type: 'text', text: '' });
    }

    if (messages.length > 0 && messages[messages.length - 1].role === normalizedRole) {
      messages[messages.length - 1].content.push(...blocks);
    } else {
      messages.push({ role: normalizedRole, content: blocks });
    }
  }

  if (messages.length === 0) {
    messages.push({ role: 'user', content: [{ type: 'text', text: '你好' }] });
  }

  if (messages[0].role !== 'user') {
    messages.unshift({ role: 'user', content: [{ type: 'text', text: '继续' }] });
  }

  const maxTokens = Number(payload.max_tokens ?? payload.max_completion_tokens ?? 4096) || 4096;
  const body = {
    model,
    messages,
    max_tokens: maxTokens,
    stream: Boolean(stream),
  };

  if (system !== '') body.system = system;

  for (const key of ['temperature', 'top_p']) {
    if (payload[key] !== undefined) body[key] = payload[key];
  }

  if (payload.stop) {
    body.stop_sequences = Array.isArray(payload.stop) ? payload.stop : [payload.stop];
  }

  if (Array.isArray(payload.tools) && payload.tools.length > 0) {
    const tools = [];

    for (const tool of payload.tools) {
      const fn = tool?.function || tool;

      if (!fn || !fn.name) continue;

      tools.push({
        name: String(fn.name),
        description: String(fn.description || ''),
        input_schema: fn.parameters || { type: 'object', properties: {} },
      });
    }

    if (tools.length > 0) body.tools = tools;
  }

  if (payload.tool_choice !== undefined) {
    if (payload.tool_choice === 'required') {
      body.tool_choice = { type: 'any' };
    } else if (payload.tool_choice === 'auto') {
      body.tool_choice = { type: 'auto' };
    } else if (payload.tool_choice?.function?.name) {
      body.tool_choice = { type: 'tool', name: String(payload.tool_choice.function.name) };
    }
  }

  if (payload.thinking && typeof payload.thinking === 'object') {
    body.thinking = payload.thinking;
  } else if (payload.reasoning_effort !== undefined) {
    const budget = ['low', 'minimal'].includes(String(payload.reasoning_effort))
      ? 1024
      : String(payload.reasoning_effort) === 'high'
        ? 8192
        : 4096;

    body.thinking = { type: 'enabled', budget_tokens: budget };
    body.max_tokens = Math.max(Number(body.max_tokens), budget + 1024);
  }

  return body;
}

function safeJson(value, fallback) {
  try {
    return JSON.parse(value);
  } catch {
    return fallback;
  }
}

function anthropicContentBlocks(content) {
  if (typeof content === 'string' || typeof content === 'number') {
    return [{ type: 'text', text: String(content) }];
  }

  if (!Array.isArray(content)) {
    return [];
  }

  const blocks = [];

  for (const part of content) {
    if (typeof part === 'string') {
      blocks.push({ type: 'text', text: part });
      continue;
    }

    if (!part || typeof part !== 'object') continue;

    if (part.type === 'text' && part.text !== undefined) {
      blocks.push({ type: 'text', text: String(part.text) });
      continue;
    }

    if (part.type === 'image_url') {
      const url = part.image_url?.url || part.url || '';

      if (typeof url !== 'string' || url === '') continue;

      const match = url.match(/^data:([^;]+);base64,(.+)$/s);

      if (match) {
        blocks.push({
          type: 'image',
          source: { type: 'base64', media_type: match[1], data: match[2] },
        });
      } else {
        blocks.push({ type: 'image', source: { type: 'url', url } });
      }
    }
  }

  return blocks;
}

function flattenContent(content) {
  if (typeof content === 'string' || typeof content === 'number') {
    return String(content);
  }

  if (!Array.isArray(content)) {
    return '';
  }

  const texts = [];

  for (const part of content) {
    if (typeof part === 'string') {
      texts.push(part);
    } else if (part && typeof part === 'object') {
      if (typeof part.text === 'string') {
        texts.push(part.text);
      } else if (part.type === 'image_url') {
        texts.push('[图片]');
      }
    }
  }

  return texts.join('\n');
}

function anthropicUsage(response) {
  const cacheRead = Number(response?.usage?.cache_read_input_tokens || 0);
  const cacheCreation = Number(response?.usage?.cache_creation_input_tokens || 0);
  const prompt = Number(response?.usage?.input_tokens || 0) + cacheCreation + cacheRead;
  const completion = Number(response?.usage?.output_tokens || 0);

  return {
    prompt_tokens: prompt,
    context_tokens: prompt,
    cached_tokens: cacheRead,
    cache_creation_tokens: cacheCreation,
    completion_tokens: completion,
    total_tokens: prompt + completion,
  };
}

function anthropicFinishReason(reason) {
  return ({
    max_tokens: 'length',
    tool_use: 'tool_calls',
    refusal: 'content_filter',
  })[reason] || 'stop';
}

function anthropicToOpenAi(response, model) {
  let text = '';
  let reasoning = '';
  const toolCalls = [];

  for (const block of response.content || []) {
    if (block?.type === 'text') {
      text += block.text || '';
    } else if (block?.type === 'thinking') {
      reasoning += block.thinking || '';
    } else if (block?.type === 'tool_use') {
      toolCalls.push({
        id: block.id || randomToken('call_'),
        type: 'function',
        function: {
          name: block.name || '',
          arguments: JSON.stringify(block.input || {}),
        },
      });
    }
  }

  const usage = anthropicUsage(response);
  const message = { role: 'assistant', content: text };

  if (toolCalls.length > 0) message.tool_calls = toolCalls;
  if (reasoning !== '') message.reasoning_content = reasoning;

  return {
    id: response.id || randomToken('chatcmpl-'),
    object: 'chat.completion',
    created: Math.floor(Date.now() / 1000),
    model,
    choices: [{
      index: 0,
      message,
      finish_reason: anthropicFinishReason(response.stop_reason || 'end_turn'),
    }],
    usage,
  };
}

function anthropicStreamEvent(event, ctx) {
  const type = event.type || '';
  const chunks = [];

  if (type === 'message_start') {
    const message = event.message || {};
    const cacheRead = Number(message.usage?.cache_read_input_tokens || 0);
    const cacheCreation = Number(message.usage?.cache_creation_input_tokens || 0);
    ctx.id = message.id || ctx.id;
    ctx.usage.prompt_tokens = Number(message.usage?.input_tokens || 0) + cacheCreation + cacheRead;
    ctx.usage.context_tokens = ctx.usage.prompt_tokens;
    ctx.usage.cached_tokens = cacheRead;
    ctx.usage.cache_creation_tokens = cacheCreation;
    ctx.started = true;
    chunks.push(openAiChunk(ctx, { role: 'assistant', content: '' }, null));
  } else if (type === 'content_block_delta') {
    const delta = event.delta || {};

    if (delta.type === 'text_delta') {
      const text = String(delta.text || '');
      ctx.text += text;
      chunks.push(openAiChunk(ctx, { content: text }, null));
    } else if (delta.type === 'thinking_delta') {
      const thinking = String(delta.thinking || '');
      ctx.reasoning += thinking;
      chunks.push(openAiChunk(ctx, { reasoning_content: thinking }, null));
    }
  } else if (type === 'message_delta') {
    ctx.usage.completion_tokens = Number(event.usage?.output_tokens || ctx.usage.completion_tokens || 0);
    ctx.finish = anthropicFinishReason(event.delta?.stop_reason);
  } else if (type === 'message_stop') {
    ctx.usage.total_tokens = Number(ctx.usage.prompt_tokens || 0) + Number(ctx.usage.completion_tokens || 0);
    ctx.done = true;
    chunks.push(openAiChunk(ctx, {}, ctx.finish || 'stop', true));
  }

  return chunks;
}

/* -------------------------------------------------------------------------- */
/* Gemini                                                                     */
/* -------------------------------------------------------------------------- */

export function geminiBuildBody(payload, model) {
  const contents = [];
  const toolNames = new Map();
  let systemText = '';

  for (const message of payload.messages || []) {
    const role = message?.role || 'user';
    const content = message?.content ?? '';

    if (role === 'system' || role === 'developer') {
      systemText += `${systemText === '' ? '' : '\n\n'}${flattenContent(content)}`;
      continue;
    }

    if (role === 'tool') {
      const name = String(message.name || toolNames.get(String(message.tool_call_id || '')) || 'tool');
      const part = {
        functionResponse: {
          name,
          response: { result: flattenContent(content) },
        },
      };

      if (contents.length > 0 && contents[contents.length - 1].role === 'user') {
        contents[contents.length - 1].parts.push(part);
      } else {
        contents.push({ role: 'user', parts: [part] });
      }

      continue;
    }

    const normalizedRole = role === 'assistant' ? 'model' : 'user';
    const parts = geminiContentParts(content);

    if (normalizedRole === 'model' && Array.isArray(message.tool_calls)) {
      for (const call of message.tool_calls) {
        const fn = call?.function || {};
        const args = typeof fn.arguments === 'string' ? safeJson(fn.arguments, {}) : fn.arguments;
        const name = String(fn.name || '');
        toolNames.set(String(call?.id || ''), name);
        parts.push({
          functionCall: {
            name,
            args: asObject(args),
          },
        });
      }
    }

    if (parts.length === 0) parts.push({ text: '' });

    if (contents.length > 0 && contents[contents.length - 1].role === normalizedRole) {
      contents[contents.length - 1].parts.push(...parts);
    } else {
      contents.push({ role: normalizedRole, parts });
    }
  }

  if (contents.length === 0) {
    contents.push({ role: 'user', parts: [{ text: '你好' }] });
  }

  if (contents[0].role !== 'user') {
    contents.unshift({ role: 'user', parts: [{ text: '继续' }] });
  }

  const body = { contents };

  if (systemText !== '') {
    body.systemInstruction = { parts: [{ text: systemText }] };
  }

  const config = {};

  for (const [from, to] of [
    ['temperature', 'temperature'],
    ['top_p', 'topP'],
    ['max_tokens', 'maxOutputTokens'],
    ['max_completion_tokens', 'maxOutputTokens'],
  ]) {
    if (payload[from] !== undefined && config[to] === undefined) {
      config[to] = payload[from];
    }
  }

  if (payload.top_k !== undefined) config.topK = payload.top_k;

  if (payload.stop) {
    config.stopSequences = Array.isArray(payload.stop) ? payload.stop : [payload.stop];
  }

  if (payload.thinking_level !== undefined) {
    config.thinkingConfig = { thinkingLevel: String(payload.thinking_level) };
  } else if (payload.reasoning_effort !== undefined) {
    const level = ['low', 'minimal'].includes(String(payload.reasoning_effort))
      ? 'LOW'
      : String(payload.reasoning_effort) === 'high'
        ? 'HIGH'
        : 'MEDIUM';
    config.thinkingConfig = { thinkingLevel: level };
  } else if (payload.thinking_budget !== undefined) {
    config.thinkingConfig = { thinkingBudget: Number(payload.thinking_budget) };
  }

  if (Object.keys(config).length > 0) body.generationConfig = config;

  if (Array.isArray(payload.tools) && payload.tools.length > 0) {
    const declarations = [];

    for (const tool of payload.tools) {
      const fn = tool?.function || tool;

      if (!fn || !fn.name) continue;

      declarations.push({
        name: String(fn.name),
        description: String(fn.description || ''),
        parameters: fn.parameters || { type: 'object', properties: {} },
      });
    }

    if (declarations.length > 0) {
      body.tools = [{ functionDeclarations: declarations }];
    }
  }

  if (payload.tool_choice !== undefined) {
    let mode = 'AUTO';

    if (payload.tool_choice === 'required') mode = 'ANY';
    else if (payload.tool_choice === 'none') mode = 'NONE';

    body.toolConfig = { functionCallingConfig: { mode } };
  }

  return body;
}

function geminiContentParts(content) {
  if (typeof content === 'string' || typeof content === 'number') {
    return [{ text: String(content) }];
  }

  if (!Array.isArray(content)) {
    return [];
  }

  const parts = [];

  for (const part of content) {
    if (typeof part === 'string') {
      parts.push({ text: part });
      continue;
    }

    if (!part || typeof part !== 'object') continue;

    if (part.type === 'text' && part.text !== undefined) {
      parts.push({ text: String(part.text) });
      continue;
    }

    if (part.type === 'image_url') {
      const url = part.image_url?.url || part.url || '';

      if (typeof url !== 'string' || url === '') continue;

      const match = url.match(/^data:([^;]+);base64,(.+)$/s);

      if (match) {
        parts.push({ inlineData: { mimeType: match[1], data: match[2] } });
      } else {
        const ext = url.match(/\.(png|jpe?g|webp|gif)(?:\?|$)/i);
        const mime = ext ? `image/${ext[1].toLowerCase() === 'jpg' || ext[1].toLowerCase() === 'jpeg' ? 'jpeg' : ext[1].toLowerCase()}` : 'image/jpeg';
        parts.push({ fileData: { mimeType: mime, fileUri: url } });
      }
    }
  }

  return parts;
}

function geminiUsage(metadata) {
  const prompt = Number(metadata?.promptTokenCount || 0);
  const completion = Number(metadata?.candidatesTokenCount || 0);
  const cached = Number(metadata?.cachedContentTokenCount || 0);

  return {
    prompt_tokens: prompt,
    context_tokens: prompt,
    cached_tokens: cached,
    cache_creation_tokens: 0,
    completion_tokens: completion,
    total_tokens: Number(metadata?.totalTokenCount || (prompt + completion)),
  };
}

function geminiFinishReason(reason) {
  return ({
    MAX_TOKENS: 'length',
    SAFETY: 'content_filter',
    RECITATION: 'content_filter',
    BLOCKLIST: 'content_filter',
    PROHIBITED_CONTENT: 'content_filter',
  })[reason] || 'stop';
}

function geminiToOpenAi(response, model) {
  const candidate = response.candidates?.[0] || {};
  const parts = candidate.content?.parts || [];
  let text = '';
  let reasoning = '';
  const toolCalls = [];

  for (const part of parts) {
    if (part?.text !== undefined) {
      if (part.thought) reasoning += part.text;
      else text += part.text;
    }

    if (part?.functionCall) {
      toolCalls.push({
        id: randomToken('call_'),
        type: 'function',
        function: {
          name: String(part.functionCall.name || ''),
          arguments: JSON.stringify(part.functionCall.args || {}),
        },
      });
    }
  }

  const message = { role: 'assistant', content: text };

  if (toolCalls.length > 0) message.tool_calls = toolCalls;
  if (reasoning !== '') message.reasoning_content = reasoning;

  return {
    id: randomToken('chatcmpl-'),
    object: 'chat.completion',
    created: Math.floor(Date.now() / 1000),
    model,
    choices: [{
      index: 0,
      message,
      finish_reason: toolCalls.length > 0 ? 'tool_calls' : geminiFinishReason(candidate.finishReason || 'STOP'),
    }],
    usage: geminiUsage(response.usageMetadata || {}),
  };
}

function geminiStreamEvent(event, ctx) {
  const candidate = event.candidates?.[0];
  const chunks = [];
  let text = '';

  if (candidate) {
    for (const part of candidate.content?.parts || []) {
      if (part?.text !== undefined) {
        if (part.thought) {
          ctx.reasoning += part.text;
          chunks.push(openAiChunk(ctx, { reasoning_content: part.text }, null));
        } else {
          text += part.text;
        }
      }

      if (part?.functionCall) {
        ctx.finish = 'tool_calls';
        chunks.push(openAiChunk(ctx, {
          tool_calls: [{
            index: 0,
            id: randomToken('call_'),
            type: 'function',
            function: {
              name: String(part.functionCall.name || ''),
              arguments: JSON.stringify(part.functionCall.args || {}),
            },
          }],
        }, null));
      }
    }

    if (candidate.finishReason && ctx.finish !== 'tool_calls') {
      ctx.finish = geminiFinishReason(candidate.finishReason);
    }
  }

  if (event.usageMetadata) {
    ctx.usage = geminiUsage(event.usageMetadata);
  }

  if (text !== '') {
    ctx.text += text;
    chunks.push(openAiChunk(ctx, { content: text }, null));
  }

  ctx.started = true;

  return chunks;
}

function geminiFinalChunk(ctx) {
  ctx.usage.total_tokens = Number(ctx.usage.prompt_tokens || 0) + Number(ctx.usage.completion_tokens || 0);

  return openAiChunk(ctx, {}, ctx.finish || 'stop', true);
}
