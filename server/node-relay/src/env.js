import fs from 'node:fs';
import path from 'node:path';
import process from 'node:process';

function unquote(value) {
  const text = String(value ?? '').trim();

  if (text.length >= 2) {
    const first = text[0];
    const last = text[text.length - 1];

    if ((first === '"' && last === '"') || (first === "'" && last === "'")) {
      return text.slice(1, -1);
    }
  }

  return text;
}

function parseEnvFile(file) {
  const result = {};

  if (!fs.existsSync(file)) {
    return result;
  }

  const raw = fs.readFileSync(file, 'utf8').replace(/^\uFEFF/, '');

  for (const line of raw.split(/\r?\n/)) {
    const trimmed = line.trim();

    if (trimmed === '' || trimmed.startsWith('#')) {
      continue;
    }

    const match = trimmed.match(/^(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/);

    if (!match) {
      continue;
    }

    result[match[1]] = unquote(match[2]);
  }

  return result;
}

function expand(value, env) {
  return String(value ?? '').replace(/\$\{([A-Za-z_][A-Za-z0-9_]*)\}/g, (_, key) => {
    return env[key] ?? process.env[key] ?? '';
  });
}

/**
 * Load Laravel-style .env files without adding a dotenv dependency.
 * Priority: process.env > node-relay/.env > Laravel root .env > 上级目录 .env.
 */
export function loadEnv(appRoot) {
  const files = [
    path.resolve(appRoot, '..', '..', '.env'),
    path.resolve(appRoot, '..', '.env'),
    path.resolve(appRoot, '.env'),
  ];

  const merged = {};

  for (const file of files) {
    Object.assign(merged, parseEnvFile(file));
  }

  for (const [key, value] of Object.entries(merged)) {
    merged[key] = expand(value, merged);
  }

  for (const [key, value] of Object.entries(process.env)) {
    if (value !== undefined) {
      merged[key] = value;
    }
  }

  return merged;
}

export function boolEnv(value, fallback = false) {
  if (value === undefined || value === null || value === '') {
    return fallback;
  }

  return ['1', 'true', 'yes', 'on'].includes(String(value).trim().toLowerCase());
}

export function intEnv(value, fallback) {
  const parsed = Number.parseInt(String(value ?? ''), 10);

  return Number.isFinite(parsed) ? parsed : fallback;
}
