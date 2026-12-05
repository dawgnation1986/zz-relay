import { decryptChannelKey } from './crypto.js';
import { asBool, asInt, safeJsonParse } from './util.js';

const MODEL_SEPARATOR = /[\s,，]+/u;

export function channelModelList(channel) {
  return String(channel.models || '')
    .split(MODEL_SEPARATOR)
    .map((item) => item.trim())
    .filter(Boolean);
}

export function channelMapping(channel) {
  const parsed = safeJsonParse(channel.model_mapping, {});

  return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : {};
}

export function channelSupportsModel(channel, model) {
  const list = channelModelList(channel);

  return list.includes('*') || list.includes(model) || Object.hasOwn(channelMapping(channel), model);
}

export function upstreamModel(channel, model) {
  return channelMapping(channel)[model] || model;
}

export function channelType(channel) {
  return String(channel.type || 'openai').toLowerCase();
}

export function supportsEndpoint(channel, endpoint) {
  const type = channelType(channel);

  if (endpoint === 'chat') {
    return ['openai', 'azure', 'openai_compatible', 'anthropic', 'gemini'].includes(type);
  }

  if (['completions', 'embeddings'].includes(endpoint)) {
    return ['openai', 'azure', 'openai_compatible'].includes(type);
  }

  return false;
}

function weightedOrder(channels) {
  const groups = new Map();

  for (const channel of channels) {
    const priority = asInt(channel.priority, 0);

    if (!groups.has(priority)) {
      groups.set(priority, []);
    }

    groups.get(priority).push(channel);
  }

  const result = [];

  for (const priority of [...groups.keys()].sort((a, b) => b - a)) {
    const pool = [...groups.get(priority)];

    while (pool.length > 0) {
      const total = pool.reduce((sum, channel) => sum + Math.max(1, asInt(channel.weight, 1)), 0);
      let roll = Math.floor(Math.random() * Math.max(1, total));
      let picked = 0;

      for (let index = 0; index < pool.length; index += 1) {
        roll -= Math.max(1, asInt(pool[index].weight, 1));

        if (roll < 0) {
          picked = index;
          break;
        }
      }

      result.push(pool.splice(picked, 1)[0]);
    }
  }

  return result;
}

export async function candidateChannels(db, model, endpoint) {
  const rows = await db.all('SELECT * FROM channels WHERE status = 1');
  const candidates = rows.filter((channel) => {
    return asBool(channel.status)
      && supportsEndpoint(channel, endpoint)
      && channelSupportsModel(channel, model);
  });

  return weightedOrder(candidates);
}

export function channelKey(channel, appKey) {
  return decryptChannelKey(channel.api_key, appKey);
}
