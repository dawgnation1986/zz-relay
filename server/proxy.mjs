import http from 'node:http';
import net from 'node:net';
import tls from 'node:tls';
import crypto from 'node:crypto';
import { spawn } from 'node:child_process';
import path from 'node:path';
import process from 'node:process';

const root = path.resolve(import.meta.dirname);
const publicDir = path.join(root, 'public');
const router = path.join(root, 'server.php');
const php = process.env.PHP_BIN || 'php';
const listenPort = Number(process.env.PORT || process.argv[2] || 8000);
const workerCount = Math.max(2, Number(process.env.PHP_WORKERS || 6));
const baseWorkerPort = Number(process.env.PHP_WORKER_PORT || 18081);
const realtimeSecret = process.env.REALTIME_PROXY_SECRET || 'zz-local-realtime';

const workers = [];
let rr = 0;
let shuttingDown = false;

function waitForPort(port, timeoutMs = 8000) {
    return new Promise((resolve, reject) => {
        const started = Date.now();
        const attempt = () => {
            const socket = net.connect({ host: '127.0.0.1', port });
            socket.once('connect', () => {
                socket.destroy();
                resolve();
            });
            socket.once('error', () => {
                socket.destroy();
                if (Date.now() - started > timeoutMs) {
                    reject(new Error(`PHP worker ${port} did not start`));
                } else {
                    setTimeout(attempt, 120);
                }
            });
        };
        attempt();
    });
}

function startWorker(index) {
    const port = baseWorkerPort + index;
    const child = spawn(php, [
        '-d', 'output_buffering=0',
        '-d', 'max_execution_time=0',
        '-d', 'display_errors=0',
        '-S', `127.0.0.1:${port}`,
        '-t', publicDir,
        router,
    ], {
        cwd: root,
        env: { ...process.env, PHP_CLI_SERVER_WORKERS: '1' },
        stdio: ['ignore', 'pipe', 'pipe'],
    });

    child.stdout.on('data', (chunk) => process.stdout.write(`[php:${port}] ${chunk}`));
    child.stderr.on('data', (chunk) => process.stderr.write(`[php:${port}] ${chunk}`));
    child.on('exit', (code) => {
        const worker = workers.find((item) => item.port === port);
        if (worker) worker.ready = false;
        if (!shuttingDown) {
            console.error(`[proxy] PHP worker ${port} exited (${code}); restarting`);
            setTimeout(() => {
                const index = workers.findIndex((item) => item.port === port);
                if (index >= 0) workers[index] = startWorker(index);
            }, 600);
        }
    });

    return { port, child, ready: false };
}

function readyWorkers() {
    return workers.filter((item) => item.ready);
}

function nextWorker() {
    const list = readyWorkers();
    if (!list.length) return null;
    const worker = list[rr % list.length];
    rr += 1;
    return worker;
}

function resolveRealtime(req) {
    return new Promise((resolve, reject) => {
        const worker = nextWorker();
        if (!worker) {
            reject(Object.assign(new Error('PHP workers are starting'), { status: 503 }));
            return;
        }

        const url = new URL(req.url, 'http://127.0.0.1');
        url.pathname = '/api/internal/realtime/resolve';

        const body = '{}';
        const headers = {
            ...req.headers,
            host: `127.0.0.1:${worker.port}`,
            'x-proxy-secret': realtimeSecret,
            'content-type': 'application/json',
            'content-length': Buffer.byteLength(body),
        };
        delete headers.connection;
        delete headers.upgrade;

        const request = http.request({
            host: '127.0.0.1',
            port: worker.port,
            method: 'POST',
            path: url.pathname + url.search,
            headers,
            timeout: 12000,
        }, (response) => {
            let raw = '';
            response.setEncoding('utf8');
            response.on('data', (chunk) => { raw += chunk; });
            response.on('end', () => {
                let parsed = null;
                try { parsed = JSON.parse(raw); } catch { /* ignore */ }
                if ((response.statusCode || 500) >= 400 || !parsed || !parsed.url) {
                    reject(Object.assign(new Error(parsed?.message || `resolve failed (${response.statusCode})`), { status: response.statusCode || 502 }));
                    return;
                }
                resolve(parsed);
            });
        });

        request.on('timeout', () => request.destroy(new Error('resolve timeout')));
        request.on('error', reject);
        request.end(body);
    });
}

function proxyWebSocket(client, req, head, info) {
    const target = new URL(info.url);
    const secure = target.protocol === 'wss:';
    const port = Number(target.port || (secure ? 443 : 80));
    const pending = [];
    if (head && head.length) pending.push(head);

    let ready = false;
    let headerBuffer = Buffer.alloc(0);

    const upstream = secure
        ? tls.connect({ host: target.hostname, port, servername: target.hostname })
        : net.connect({ host: target.hostname, port });

    const fail = (message) => {
        if (!client.destroyed) {
            client.write(`HTTP/1.1 502 Bad Gateway\r\nContent-Type: text/plain; charset=utf-8\r\nConnection: close\r\n\r\n${message}`);
            client.destroy();
        }
        upstream.destroy();
    };

    upstream.setNoDelay(true);
    client.setNoDelay(true);

    upstream.on(secure ? 'secureConnect' : 'connect', () => {
        const headers = [
            `GET ${target.pathname}${target.search} HTTP/1.1`,
            `Host: ${target.host}`,
            'Upgrade: websocket',
            'Connection: Upgrade',
            `Sec-WebSocket-Key: ${req.headers['sec-websocket-key'] || crypto.randomBytes(16).toString('base64')}`,
            'Sec-WebSocket-Version: 13',
        ];

        if (req.headers['sec-websocket-protocol']) {
            headers.push(`Sec-WebSocket-Protocol: ${req.headers['sec-websocket-protocol']}`);
        }
        if (req.headers.origin) {
            headers.push(`Origin: ${req.headers.origin}`);
        }
        for (const line of info.headers || []) {
            if (typeof line === 'string' && line.includes(':')) headers.push(line);
        }

        upstream.write(headers.join('\r\n') + '\r\n\r\n');
    });

    upstream.on('data', (chunk) => {
        if (ready) {
            if (!client.destroyed) client.write(chunk);
            return;
        }

        headerBuffer = Buffer.concat([headerBuffer, chunk]);
        const marker = headerBuffer.indexOf('\r\n\r\n');
        if (marker === -1) return;

        const header = headerBuffer.subarray(0, marker + 4);
        const rest = headerBuffer.subarray(marker + 4);
        const statusLine = header.toString('utf8').split('\r\n')[0] || '';
        if (!/^HTTP\/1\.1 101/.test(statusLine)) {
            if (!client.destroyed) {
                client.write(header);
                if (rest.length) client.write(rest);
                client.end();
            }
            upstream.destroy();
            return;
        }

        ready = true;
        client.write(header);
        if (rest.length) client.write(rest);
        while (pending.length) {
            const item = pending.shift();
            if (item && item.length) upstream.write(item);
        }
    });

    client.on('data', (chunk) => {
        if (ready) upstream.write(chunk);
        else pending.push(chunk);
    });

    const close = () => {
        if (!client.destroyed) client.destroy();
        if (!upstream.destroyed) upstream.destroy();
    };

    client.on('error', close);
    upstream.on('error', (error) => fail('Realtime upstream error: ' + error.message));
    client.on('close', close);
    upstream.on('close', close);
}

function startProxy() {
    const server = http.createServer((req, res) => {
        if (req.url === '/__proxy_health') {
            res.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8' });
            res.end(JSON.stringify({
                ok: true,
                workers: workers.map((item) => ({ port: item.port, ready: item.ready })),
            }));
            return;
        }

        const worker = nextWorker();
        if (!worker) {
            res.writeHead(503, { 'Content-Type': 'application/json; charset=utf-8' });
            res.end(JSON.stringify({ error: { message: 'PHP workers are starting, retry shortly', type: 'proxy_unavailable' } }));
            return;
        }

        const headers = { ...req.headers };
        // 保留浏览器的 Host，Laravel 的 url()/route() 才能生成外部可访问地址。
        headers.host = req.headers.host || `127.0.0.1:${listenPort}`;
        delete headers.connection;
        headers['x-forwarded-for'] = req.socket.remoteAddress || '';
        headers['x-forwarded-proto'] = 'http';

        const upstream = http.request({
            host: '127.0.0.1',
            port: worker.port,
            method: req.method,
            path: req.url,
            headers,
            timeout: 0,
        }, (upstreamRes) => {
            res.writeHead(upstreamRes.statusCode || 502, upstreamRes.headers);
            upstreamRes.pipe(res);
        });

        upstream.on('error', (error) => {
            if (!res.headersSent) {
                res.writeHead(502, { 'Content-Type': 'application/json; charset=utf-8' });
                res.end(JSON.stringify({ error: { message: 'Upstream PHP worker error: ' + error.message, type: 'proxy_error' } }));
            } else {
                res.destroy();
            }
        });

        req.on('aborted', () => upstream.destroy());
        req.pipe(upstream);
    });

    server.on('upgrade', (req, socket, head) => {
        if (!req.url || !req.url.startsWith('/v1/realtime')) {
            socket.write('HTTP/1.1 404 Not Found\r\nConnection: close\r\n\r\n');
            socket.destroy();
            return;
        }

        resolveRealtime(req)
            .then((info) => proxyWebSocket(socket, req, head, info))
            .catch((error) => {
                const status = error.status || 502;
                const message = error.message || 'Realtime 代理不可用';
                if (!socket.destroyed) {
                    socket.write(`HTTP/1.1 ${status} Bad Gateway\r\nContent-Type: application/json; charset=utf-8\r\nConnection: close\r\n\r\n` + JSON.stringify({ error: { message, type: 'realtime_proxy_error' } }));
                    socket.destroy();
                }
            });
    });

    server.requestTimeout = 0;
    server.headersTimeout = 0;
    server.keepAliveTimeout = 65000;
    server.listen(listenPort, '0.0.0.0', () => {
        console.log(`[proxy] listening on http://127.0.0.1:${listenPort}`);
        console.log(`[proxy] ${workerCount} PHP workers on ports ${baseWorkerPort}-${baseWorkerPort + workerCount - 1}`);
    });
    return server;
}

async function main() {
    for (let i = 0; i < workerCount; i += 1) {
        workers.push(startWorker(i));
    }

    await Promise.all(workers.map((worker) => waitForPort(worker.port)));
    workers.forEach((worker) => { worker.ready = true; });

    const proxy = startProxy();

    const healthTimer = setInterval(() => {
        const child = spawn(php, ['artisan', 'channels:health'], {
            cwd: root,
            env: { ...process.env },
            stdio: ['ignore', 'pipe', 'pipe'],
        });
        child.stdout.on('data', (chunk) => process.stdout.write(`[health] ${chunk}`));
        child.stderr.on('data', (chunk) => process.stderr.write(`[health] ${chunk}`));
        child.on('error', (error) => console.error('[health] failed:', error.message));
    }, 10 * 60 * 1000);
    healthTimer.unref();

    const shutdown = () => {
        if (shuttingDown) return;
        shuttingDown = true;
        clearInterval(healthTimer);
        console.log('\n[proxy] shutting down PHP workers...');
        proxy.close();
        workers.forEach((worker) => {
            if (!worker.child.killed) worker.child.kill();
        });
        setTimeout(() => process.exit(0), 300);
    };

    process.on('SIGINT', shutdown);
    process.on('SIGTERM', shutdown);
}

main().catch((error) => {
    console.error('[proxy] failed:', error.message);
    workers.forEach((worker) => worker.child.kill());
    process.exit(1);
});
