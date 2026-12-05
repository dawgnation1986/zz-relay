import { extractError } from './adapters.js';

export function createDeadline(totalMs, idleMs, { idleFromStart = true } = {}) {
  const controller = new AbortController();
  let idleTimer = null;
  let totalTimer = null;
  let aborted = false;

  const abort = (reason) => {
    if (aborted) return;
    aborted = true;
    controller.abort(new Error(reason));
  };

  const touch = () => {
    if (idleMs <= 0) return;
    if (idleTimer) clearTimeout(idleTimer);
    idleTimer = setTimeout(() => abort('upstream idle timeout'), Math.max(1000, idleMs));
  };

  totalTimer = setTimeout(() => abort('upstream total timeout'), Math.max(1000, totalMs));
  if (idleFromStart) touch();

  return {
    signal: controller.signal,
    touch,
    abort: () => abort('client closed'),
    get aborted() {
      return aborted;
    },
    close() {
      if (idleTimer) clearTimeout(idleTimer);
      if (totalTimer) clearTimeout(totalTimer);
    },
    pauseIdle() {
      if (idleTimer) clearTimeout(idleTimer);
      idleTimer = null;
    },
  };
}

export async function fetchJson(url, headers, body, config) {
  // 非流式请求可能等上游完整生成后才返回，不能套用 SSE 的首包空闲超时；
  // 这里只受总超时 RELAY_TIMEOUT 约束。
  const deadline = createDeadline(config.relay.timeoutMs, 0);

  try {
    const response = await fetch(url, {
      method: 'POST',
      headers,
      body: JSON.stringify(body),
      signal: deadline.signal,
      redirect: 'follow',
    });
    const text = await response.text();

    if (!response.ok) {
      return {
        ok: false,
        status: response.status,
        error: extractError(text, response.status),
        text,
        headers: response.headers,
      };
    }

    try {
      return {
        ok: true,
        status: response.status,
        json: JSON.parse(text),
        text,
        headers: response.headers,
      };
    } catch {
      return {
        ok: false,
        status: 502,
        error: '上游返回了非 JSON 内容',
        text,
        headers: response.headers,
      };
    }
  } catch (error) {
    return {
      ok: false,
      status: 502,
      error: `上游连接失败：${error.message}`,
      text: '',
      headers: null,
    };
  } finally {
    deadline.close();
  }
}

export async function openStream(url, headers, body, config) {
  // SSE 的首包等待只受总超时约束；拿到响应头后才开始计算空闲超时，
  // 避免思考模型首 token 超过 90 秒时被误杀。
  const deadline = createDeadline(config.relay.timeoutMs, config.relay.idleTimeoutMs, {
    idleFromStart: false,
  });

  try {
    const response = await fetch(url, {
      method: 'POST',
      headers,
      body: JSON.stringify(body),
      signal: deadline.signal,
      redirect: 'follow',
    });

    deadline.touch();

    if (!response.ok) {
      const text = await response.text();
      deadline.close();

      return {
        ok: false,
        status: response.status,
        error: extractError(text, response.status),
        text,
        headers: response.headers,
      };
    }

    const contentType = String(response.headers.get('content-type') || '').toLowerCase();

    return {
      ok: true,
      status: response.status,
      contentType,
      response,
      deadline,
    };
  } catch (error) {
    deadline.close();

    return {
      ok: false,
      status: 502,
      error: `上游连接失败：${error.message}`,
      text: '',
      headers: null,
    };
  }
}

/**
 * Read an upstream stream line by line and call onLine for each complete line.
 * Handles CRLF, bare LF and a final line without a trailing newline.
 */
export async function readSseLines(response, deadline, onLine) {
  const reader = response.body?.getReader();

  if (!reader) {
    throw new Error('上游没有返回可读取的流');
  }

  const decoder = new TextDecoder('utf-8');
  let buffer = '';

  try {
    while (true) {
      const { done, value } = await reader.read();

      if (done) break;

      deadline.touch();
      buffer += decoder.decode(value, { stream: true });

      while (true) {
        const index = buffer.indexOf('\n');

        if (index === -1) break;

        const line = buffer.slice(0, index).replace(/\r$/, '');
        buffer = buffer.slice(index + 1);
        await onLine(line);
      }
    }

    buffer += decoder.decode();

    if (buffer.trim() !== '') {
      await onLine(buffer.replace(/\r$/, ''));
    }
  } finally {
    try {
      reader.releaseLock();
    } catch {
      // ignore
    }
  }
}
