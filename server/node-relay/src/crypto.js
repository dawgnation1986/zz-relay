import crypto from 'node:crypto';

function decodeKey(appKey) {
  const raw = String(appKey || '').trim();

  if (raw === '') {
    throw new Error('APP_KEY is empty; channels.api_key cannot be decrypted');
  }

  const encoded = raw.startsWith('base64:') ? raw.slice(7) : raw;
  const key = Buffer.from(encoded, 'base64');

  if (![16, 24, 32].includes(key.length)) {
    throw new Error(`APP_KEY has invalid length: ${key.length}`);
  }

  return key;
}

function timingSafeEqualText(left, right) {
  const a = Buffer.from(String(left), 'utf8');
  const b = Buffer.from(String(right), 'utf8');

  if (a.length !== b.length) {
    return false;
  }

  return crypto.timingSafeEqual(a, b);
}

/**
 * Laravel's encrypted cast uses Crypt::encryptString(), which produces
 * base64(JSON{iv,value,mac,tag}) with AES-256-CBC by default.
 */
export function decryptLaravelString(payload, appKey) {
  const key = decodeKey(appKey);
  let envelope;

  try {
    envelope = JSON.parse(Buffer.from(String(payload), 'base64').toString('utf8'));
  } catch {
    return null;
  }

  if (!envelope || typeof envelope.iv !== 'string' || typeof envelope.value !== 'string') {
    return null;
  }

  const iv = Buffer.from(envelope.iv, 'base64');
  const value = Buffer.from(envelope.value, 'base64');
  const tag = typeof envelope.tag === 'string' ? envelope.tag : '';
  const mac = typeof envelope.mac === 'string' ? envelope.mac : '';

  if (tag !== '') {
    if (iv.length !== 12) {
      throw new Error('Invalid Laravel GCM iv');
    }

    const decipher = crypto.createDecipheriv('aes-256-gcm', key, iv);
    decipher.setAuthTag(Buffer.from(tag, 'base64'));

    return Buffer.concat([decipher.update(value), decipher.final()]).toString('utf8');
  }

  if (mac !== '') {
    const expected = crypto
      .createHmac('sha256', key)
      .update(Buffer.concat([Buffer.from(envelope.iv, 'utf8'), Buffer.from(envelope.value, 'utf8')]))
      .digest('hex');

    if (!timingSafeEqualText(mac, expected)) {
      throw new Error('Laravel encrypted payload MAC mismatch');
    }
  }

  if (iv.length !== 16) {
    throw new Error('Invalid Laravel CBC iv');
  }

  const decipher = crypto.createDecipheriv('aes-256-cbc', key, iv);

  return Buffer.concat([decipher.update(value), decipher.final()]).toString('utf8');
}

/**
 * Existing rows may be plaintext from an early installation. Accept plaintext
 * for migration, but always try Laravel's encrypted format first.
 */
export function decryptChannelKey(value, appKey) {
  const raw = String(value ?? '');

  if (raw === '') {
    return '';
  }

  if (!raw.startsWith('eyJ')) {
    return raw;
  }

  const decrypted = decryptLaravelString(raw, appKey);

  if (decrypted === null) {
    throw new Error('渠道密钥不是有效的 Laravel 加密数据');
  }

  return decrypted;
}

export function encryptLaravelString(plain, appKey) {
  const key = decodeKey(appKey);
  const iv = crypto.randomBytes(16);
  const cipher = crypto.createCipheriv('aes-256-cbc', key, iv);
  const value = Buffer.concat([cipher.update(String(plain), 'utf8'), cipher.final()]);
  const ivText = iv.toString('base64');
  const valueText = value.toString('base64');
  const mac = crypto
    .createHmac('sha256', key)
    .update(Buffer.from(ivText, 'utf8'))
    .update(Buffer.from(valueText, 'utf8'))
    .digest('hex');

  return Buffer.from(JSON.stringify({
    iv: ivText,
    value: valueText,
    mac,
    tag: '',
  }), 'utf8').toString('base64');
}
