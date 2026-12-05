# ZZ Relay Node 中继

这是混合部署中的 Node.js 中转层，只处理：

- `POST /v1/chat/completions`
- `POST /v1/completions`
- `POST /v1/embeddings`
- `GET /v1/models`

Laravel 仍然负责站点、控制台、后台、令牌、充值、支付、发票、安装器，以及 `messages`、`responses`、图片、音频、files、batches 等接口。两边共用同一个数据库。

## 本地运行

在仓库根目录：

```powershell
cd server\node-relay
npm install
node src\index.js
```

默认监听 `127.0.0.1:8787`，自动读取上级 `server\.env`。

## 测试

需要 Node.js 22+：

```powershell
npm test
```

测试使用临时 SQLite 数据库和本地 mock 上游，不会写入现有 `server\database\relay.sqlite`。

## 部署

生产环境使用 MySQL、Nginx 和 systemd，完整说明见仓库根目录：

- `docs\NODE_RELAY.md`
- `deploy\nginx-node-relay.conf.example`
- `deploy\zz-relay-node.service.example`

不要把 Node 端口直接暴露到公网。Nginx 只把四个精确路径反代到 Node，其余 `/v1/*` 继续交给 PHP。
