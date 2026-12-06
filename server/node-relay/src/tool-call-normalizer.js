// 兼容 SiliconFlow Qwen3-VL 等模型：它们不会返回标准 message.tool_calls，
// 而是把 <tool_call>{"name":...,"arguments":...}</tool_call> 放进
// reasoning_content 或 content。这里把这种 legacy 形式规整为 OpenAI 标准结构。
//
// 只解析字符串字面量、括号、+ 和整数 *，不执行任意 JS。

function stripToolCallTags(text) {
  return String(text || '').replace(/<tool_call>[\s\S]*?<\/tool_call>/gi, '').trim();
}

function extractBalancedObject(text) {
  let depth = 0;
  let inString = false;
  let escaped = false;

  for (let i = 0; i < text.length; i += 1) {
    const char = text[i];

    if (inString) {
      if (escaped) escaped = false;
      else if (char === '\\') escaped = true;
      else if (char === '"') inString = false;
      continue;
    }

    if (char === '"') {
      inString = true;
      continue;
    }
    if (char === '{') {
      depth += 1;
      continue;
    }
    if (char === '}') {
      depth -= 1;
      if (depth === 0) return text.slice(0, i + 1);
    }
  }

  return null;
}

function extractQuotedString(text) {
  let escaped = false;

  for (let i = 1; i < text.length; i += 1) {
    const char = text[i];
    if (escaped) {
      escaped = false;
      continue;
    }
    if (char === '\\') {
      escaped = true;
      continue;
    }
    if (char === '"') return text.slice(0, i + 1);
  }

  return null;
}

function parseStringExpression(expression) {
  let index = 0;

  function skipWhitespace() {
    while (index < expression.length && /\s/.test(expression[index])) index += 1;
  }

  function parseStringLiteral() {
    const quote = expression[index];
    let value = '';
    index += 1;

    while (index < expression.length) {
      const char = expression[index];
      index += 1;

      if (char === quote) return value;
      if (char !== '\\') {
        value += char;
        continue;
      }
      if (index >= expression.length) return null;

      const escaped = expression[index];
      index += 1;
      const map = {
        n: '\n',
        r: '\r',
        t: '\t',
        b: '\b',
        f: '\f',
        v: '\v',
        '\\': '\\',
        '"': '"',
        "'": "'",
        '/': '/',
      };

      if (escaped === 'u') {
        const hex = expression.slice(index, index + 4);
        if (!/^[0-9a-fA-F]{4}$/.test(hex)) return null;
        index += 4;
        value += String.fromCharCode(parseInt(hex, 16));
      } else {
        value += Object.prototype.hasOwnProperty.call(map, escaped) ? map[escaped] : escaped;
      }
    }

    return null;
  }

  function parsePrimary() {
    skipWhitespace();
    const char = expression[index];

    if (char === '(') {
      index += 1;
      const value = parseExpression();
      skipWhitespace();
      if (value === null || expression[index] !== ')') return null;
      index += 1;
      return value;
    }

    if (char === '"' || char === "'") return parseStringLiteral();
    return null;
  }

  function parseTerm() {
    let value = parsePrimary();
    if (value === null) return null;

    while (true) {
      skipWhitespace();
      if (expression[index] !== '*') break;
      index += 1;
      skipWhitespace();

      const match = /^(\d{1,6})/.exec(expression.slice(index));
      if (!match) return null;
      index += match[1].length;
      const times = Number(match[1]);
      if (value.length * times > 200000) return null;
      value = value.repeat(times);
    }

    return value;
  }

  function parseExpression() {
    let value = parseTerm();
    if (value === null) return null;

    while (true) {
      skipWhitespace();
      if (expression[index] !== '+') break;
      index += 1;
      const right = parseTerm();
      if (right === null) return null;
      value += right;
      if (value.length > 200000) return null;
    }

    return value;
  }

  const value = parseExpression();
  skipWhitespace();
  if (value === null || index !== expression.length || value.length > 200000) return null;
  return value;
}

function lookLikeStringExpression(value) {
  return /^\s*["']/.test(value) && /[*+]/.test(value);
}

function decodeArguments(raw, tool = '') {
  let text = String(raw ?? '').trim();
  if (text === '') return {};

  text = text.replace(/^```(?:json)?\s*/i, '').replace(/\s*```$/i, '');
  try {
    const decoded = JSON.parse(text);
    if (decoded && typeof decoded === 'object' && !Array.isArray(decoded)) {
      return unwrapArguments(decoded, tool);
    }
    if (typeof decoded === 'string' && decoded.trim() !== '') {
      const nested = JSON.parse(decoded);
      if (nested && typeof nested === 'object' && !Array.isArray(nested)) {
        return unwrapArguments(nested, tool);
      }
    }
  } catch {
    // fall through to loose parsing
  }

  return decodeLooseArguments(text, tool);
}

function decodeNestedString(raw, tool) {
  try {
    return decodeArguments(raw, tool);
  } catch {
    return {};
  }
}

function unwrapArguments(argumentsObject, tool) {
  const args = { ...argumentsObject };

  if (args.arguments && (typeof args.arguments === 'object' || typeof args.arguments === 'string')) {
    const nested = typeof args.arguments === 'object'
      ? args.arguments
      : decodeNestedString(args.arguments, tool);
    if (nested && Object.keys(nested).length > 0) return nested;
  }

  if (typeof args.raw === 'string' && Object.keys(args).length === 1) {
    const nested = decodeNestedString(args.raw, tool);
    if (nested && Object.keys(nested).length > 0) return nested;
  }

  if (tool === 'write_file' && typeof args.content === 'string' && lookLikeStringExpression(args.content)) {
    const evaluated = parseStringExpression(args.content);
    if (evaluated !== null) args.content = evaluated;
  }

  return args;
}

function stringField(raw, key) {
  const match = new RegExp(`"${key}"\\s*:\\s*("(?:\\\\.|[^"\\\\])*")`, 'u').exec(raw);
  if (!match) return null;

  try {
    const value = JSON.parse(match[1]);
    return typeof value === 'string' ? value : null;
  } catch {
    return null;
  }
}

function decodeLooseArguments(raw, tool) {
  const args = {};

  for (const key of ['path', 'from', 'to', 'query', 'city', 'timezone', 'max_chars', 'depth']) {
    const value = stringField(raw, key);
    if (value !== null) args[key] = value;
  }

  if (tool === 'write_file') {
    const match = /"content"\s*:\s*(.+?)(?=,\s*"(?:path|create_dirs|overwrite|recursive|from|to)"\s*:|\}\s*$)/su.exec(raw);
    if (match) {
      const expression = match[1].trim();
      let content = null;

      if (expression.startsWith('"') || expression.startsWith("'")) {
        content = parseStringExpression(expression);
      } else {
        try {
          const decoded = JSON.parse(expression);
          if (typeof decoded === 'string') content = decoded;
        } catch {
          // ignore
        }
      }

      if (content !== null) args.content = content;
    }
  }

  for (const key of ['create_dirs', 'overwrite', 'recursive']) {
    const match = new RegExp(`"${key}"\\s*:\\s*(true|false)`, 'i').exec(raw);
    if (match) args[key] = match[1].toLowerCase() === 'true';
  }

  if (Object.keys(args).length === 0 && raw.includes('"raw"')) {
    const rawValue = stringField(raw, 'raw');
    if (rawValue !== null) return decodeNestedString(rawValue, tool);
  }

  return args;
}

function parseLegacyBlock(block) {
  const text = String(block || '').trim();
  if (text === '') return null;

  const nameMatch = /"name"\s*:\s*("(?:\\.|[^"\\])*")/u.exec(text);
  if (!nameMatch) return null;

  let name = '';
  try {
    const decoded = JSON.parse(nameMatch[1]);
    if (typeof decoded === 'string') name = decoded;
  } catch {
    return null;
  }
  if (name === '') return null;

  let args = {};
  const argumentsMatch = /"arguments"\s*:\s*/u.exec(text);
  if (argumentsMatch) {
    const rest = text.slice(argumentsMatch.index + argumentsMatch[0].length).trimStart();

    if (rest.startsWith('{')) {
      const object = extractBalancedObject(rest);
      if (object !== null) args = decodeArguments(object, name);
    } else if (rest.startsWith('"')) {
      const string = extractQuotedString(rest);
      if (string !== null) {
        try {
          const inner = JSON.parse(string);
          if (typeof inner === 'string') args = decodeArguments(inner, name);
        } catch {
          // ignore
        }
      }
    }
  }

  return {
    id: `call_${Math.random().toString(36).slice(2, 14)}`,
    type: 'function',
    function: {
      name,
      arguments: JSON.stringify(args),
    },
  };
}

function extractLegacyCalls(message) {
  const texts = ['reasoning_content', 'content']
    .map((key) => message?.[key])
    .filter((value) => typeof value === 'string' && value.includes('<tool_call>'));

  for (const text of texts) {
    const calls = [];
    const re = /<tool_call>\s*([\s\S]*?)\s*<\/tool_call>/gi;
    let match;
    while ((match = re.exec(text)) !== null) {
      const call = parseLegacyBlock(match[1]);
      if (call) calls.push(call);
    }

    if (calls.length > 0) return calls;

    // 输出被 max_tokens 截断时可能没有闭合标签；参数对象完整时仍可执行。
    const position = text.toLowerCase().indexOf('<tool_call>');
    if (position !== -1) {
      const rest = text.slice(position + '<tool_call>'.length).trimStart();
      if (rest.startsWith('{')) {
        const object = extractBalancedObject(rest);
        if (object !== null) {
          const call = parseLegacyBlock(object);
          if (call) return [call];
        }
      }
    }
  }

  return [];
}

function normalizeStandardCalls(calls) {
  if (!Array.isArray(calls)) return [];

  return calls
    .filter((call) => call && typeof call === 'object')
    .map((call) => {
      const fn = call.function && typeof call.function === 'object' ? call.function : {};
      const name = String(fn.name || call.name || '').trim();
      if (name === '') return null;

      const rawArguments = fn.arguments ?? call.arguments ?? {};
      const args = rawArguments && typeof rawArguments === 'object' && !Array.isArray(rawArguments)
        ? rawArguments
        : decodeArguments(String(rawArguments || ''), name);

      return {
        id: String(call.id || `call_${Math.random().toString(36).slice(2, 14)}`),
        type: 'function',
        function: {
          name,
          arguments: JSON.stringify(args),
        },
      };
    })
    .filter(Boolean);
}

export function normalizeChatResponse(body) {
  if (!body || typeof body !== 'object' || !Array.isArray(body.choices)) return body;

  for (const choice of body.choices) {
    if (!choice || typeof choice !== 'object' || !choice.message || typeof choice.message !== 'object') {
      continue;
    }

    const message = choice.message;
    let calls = normalizeStandardCalls(message.tool_calls);

    if (calls.length === 0) calls = extractLegacyCalls(message);
    if (calls.length === 0) continue;

    message.tool_calls = calls;
    if (typeof message.content === 'string') message.content = stripToolCallTags(message.content);
    if (typeof message.reasoning_content === 'string') {
      message.reasoning_content = stripToolCallTags(message.reasoning_content);
    }
    choice.finish_reason = 'tool_calls';
  }

  // Qwen3-VL 还有另一种异常：最终回答写进 reasoning_content，content 为空。
  for (const choice of body.choices) {
    const message = choice?.message;
    if (!message || typeof message !== 'object') continue;

    const content = typeof message.content === 'string' ? message.content.trim() : '';
    const reasoning = typeof message.reasoning_content === 'string' ? message.reasoning_content.trim() : '';
    const hasCalls = Array.isArray(message.tool_calls) && message.tool_calls.length > 0;

    if (!hasCalls && content === '' && reasoning !== '' && !reasoning.includes('<tool_call>')) {
      message.content = reasoning;
      message.reasoning_content = '';
    }
  }

  return body;
}
