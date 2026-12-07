# AR 手势与屏幕键盘

本功能为官网首页、模型广场、用户控制台和站点后台提供一套公共交互层。前端资源位于 `public/assets/interaction/`，手势模型位于 `public/vendor/mediapipe/`。

## 入口与开关

- 用户控制台：`/console/#/profile` →「交互偏好」
- 站点后台：`/_admin/#/settings` →「交互设置」
- 公开设置接口：`GET /api/auth/settings` 返回 `interaction`
- 用户偏好接口：`PUT /api/me/preferences`
- 后台设置接口：`GET/PUT /api/admin/settings`

用户没有单独设置时，跟随站点默认值。用户设置优先于站点默认。

- `virtual_keyboard_enabled`：屏幕键盘，站点默认关闭
- `gesture_enabled`：AR 手势按钮，站点默认开启

## 屏幕键盘

输入框获得焦点后，页面底部弹出 QWERTY 键盘，支持字母、数字、符号、大小写、空格、退格、回车和收起。

- 支持 `text`、`search`、`email`、`password`、`url`、`tel`、`number` 和 `textarea`
- 不处理文件、日期时间、复选框、单选框等原生控件
- 回车会向输入框派发 Enter 事件；输入框在表单内时按浏览器原生行为提交
- 当前不包含中文拼音输入法，只提供拉丁字母、数字和符号

## AR 手势

右下角「AR 手势」按钮按需加载模型和摄像头，不预加载大文件。

- 食指指尖移动页面光标
- 拇指与食指捏合点击
- 握拳暂停
- 张开手掌恢复
- 比耶向下滚动

摄像头画面只在浏览器本地处理，不上传服务器。

## 部署要求

1. 摄像头只能在 HTTPS 或 `localhost` 下使用。
2. 必须随站点部署 `public/vendor/mediapipe/`，包含：
   - `vision_bundle.mjs`
   - `wasm/vision_wasm_internal.js`
   - `wasm/vision_wasm_internal.wasm`
   - `wasm/vision_wasm_module_internal.js`
   - `wasm/vision_wasm_module_internal.wasm`
   - `gesture_recognizer.task`
   - `LICENSE`
3. 每版站点新增约 38 MB 静态资源，主要是两个 WASM 变体和手势模型。不要把这批文件放进 CDN 的自动压缩或改写流程之外的处理链；需要保证 `.wasm` 以 `application/wasm` 返回。
4. 执行数据库迁移：

```bash
php artisan migrate --force
```

如果 PHP CLI 没有启用 `pdo_sqlite`，先启用对应扩展，或临时使用：

```bash
php -d extension=pdo_sqlite artisan migrate --force
```

5. 不需要配置 Google CDN，模型、WASM 和 JS 均从本站加载。

## 浏览器支持

- 桌面 Chrome / Edge：完整手势与屏幕键盘
- 安卓 Chrome：完整手势与屏幕键盘
- iOS Safari：摄像头预览和键盘可用；手势识别受设备和浏览器限制
- 不支持 WebXR 真 AR，本功能是摄像头画面叠加手部骨架的交互层

## 验收清单

1. 官网、模型广场、控制台和站点后台右下角均出现「AR 手势」。
2. 点击输入框后屏幕键盘出现，字母、数字、符号、退格、回车和收起可用。
3. 个人中心关闭屏幕键盘后，当前用户不再弹出键盘；重新开启后恢复。
4. 后台关闭全站屏幕键盘后，未单独设置的用户不再弹出键盘。
5. 后台关闭手势交互后，全站右下角 AR 按钮消失。
6. 点击 AR 按钮并允许摄像头后，出现摄像头画面、手部骨架和状态文字。
7. 首次加载模型约 24 MB，后续使用浏览器缓存。
