import { asBool } from './util.js';
import { channelSupportsModel } from './channels.js';

export async function listModels(db) {
  const channels = (await db.all('SELECT * FROM channels WHERE status = 1'))
    .filter((channel) => asBool(channel.status));

  const prices = await db.all('SELECT * FROM model_prices WHERE enabled = 1 ORDER BY model ASC');
  const fallbackCreated = Math.floor(Date.now() / 1000);

  return prices
    .filter((price) => channels.some((channel) => channelSupportsModel(channel, price.model)))
    .map((price) => {
      const parsed = Date.parse(String(price.created_at || '').replace(' ', 'T'));

      return {
        id: price.model,
        object: 'model',
        created: Number.isFinite(parsed) ? Math.floor(parsed / 1000) : fallbackCreated,
        owned_by: 'zz-relay',
      };
    });
}
