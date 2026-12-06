import assert from 'node:assert/strict';
import test from 'node:test';
import { normalizeChatResponse } from '../src/tool-call-normalizer.js';

test('legacy Qwen tool_call in reasoning_content becomes standard tool_calls', () => {
    const body = {
        choices: [{
            message: {
                role: 'assistant',
                content: '',
                reasoning_content: '<tool_call>{"name":"write_file","arguments":{"path":"a.txt","content":"hi"}}</tool_call>',
            },
        }],
    };

    const result = normalizeChatResponse(body);
    const message = result.choices[0].message;

    assert.equal(message.content, '');
    assert.equal(message.reasoning_content, '');
    assert.equal(result.choices[0].finish_reason, 'tool_calls');
    assert.equal(message.tool_calls[0].function.name, 'write_file');
    assert.deepEqual(JSON.parse(message.tool_calls[0].function.arguments), { path: 'a.txt', content: 'hi' });
});

test('raw wrapped arguments and Python string expressions are decoded', () => {
    const body = {
        choices: [{
            message: {
                role: 'assistant',
                content: '<tool_call>{"name":"write_file","arguments":{"raw":"{\\"path\\":\\"a.txt\\",\\"content\\":\\"h\\" * 3}"}}</tool_call>',
            },
        }],
    };

    const result = normalizeChatResponse(body);
    const args = JSON.parse(result.choices[0].message.tool_calls[0].function.arguments);

    assert.deepEqual(args, { path: 'a.txt', content: 'hhh' });
});

test('final answer in reasoning_content is promoted when content is empty', () => {
    const body = {
        choices: [{
            message: {
                role: 'assistant',
                content: '',
                reasoning_content: '文件已经写入完成。',
            },
        }],
    };

    const result = normalizeChatResponse(body);

    assert.equal(result.choices[0].message.content, '文件已经写入完成。');
    assert.equal(result.choices[0].message.reasoning_content, '');
});
