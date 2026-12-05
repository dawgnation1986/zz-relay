const CJK = /[\u3040-\u30ff\u3400-\u4dbf\u4e00-\u9fff\uac00-\ud7af]/u;

export function estimateText(text) {
  const value = String(text ?? '');

  if (value === '') {
    return 0;
  }

  const chars = Array.from(value);
  const cjk = chars.filter((char) => CJK.test(char)).length;
  CJK.lastIndex = 0;

  return cjk + Math.ceil(Math.max(0, chars.length - cjk) / 4);
}

export function estimateMessages(messages) {
  let tokens = 3;

  if (!Array.isArray(messages)) {
    return tokens;
  }

  for (const message of messages) {
    tokens += 4;
    const content = message?.content;

    if (typeof content === 'string') {
      tokens += estimateText(content);
      continue;
    }

    if (!Array.isArray(content)) {
      continue;
    }

    for (const part of content) {
      if (typeof part === 'string') {
        tokens += estimateText(part);
      } else if (part && typeof part === 'object') {
        if (typeof part.text === 'string') {
          tokens += estimateText(part.text);
        } else if (part.type === 'image_url') {
          tokens += 85;
        }
      }
    }
  }

  return tokens;
}

export function estimatePrompt(payload) {
  if (Array.isArray(payload?.messages)) {
    return estimateMessages(payload.messages);
  }

  if (payload?.input !== undefined) {
    if (typeof payload.input === 'string') {
      return estimateText(payload.input);
    }

    if (Array.isArray(payload.input)) {
      return payload.input.reduce((sum, item) => {
        if (typeof item === 'string') return sum + estimateText(item);
        if (typeof item?.content === 'string') return sum + estimateText(item.content);
        return sum;
      }, 0);
    }
  }

  if (payload?.prompt !== undefined) {
    if (Array.isArray(payload.prompt)) {
      return payload.prompt.reduce((sum, item) => sum + (typeof item === 'string' ? estimateText(item) : 0), 0);
    }

    return estimateText(payload.prompt);
  }

  return 0;
}

export function maxOutputTokens(payload) {
  return Number(payload?.max_tokens ?? payload?.max_completion_tokens ?? payload?.max_output_tokens ?? 0) || 0;
}
