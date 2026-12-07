# AR 手势与屏幕键盘

本功能为官网首页、模型广场、用户控制台和站点后台提供一套公共交互层。前端资源位于 `public/assets/interaction/`，手势模型位于 `public/vendor/mediapipe/`。

## 入口与开关

- 用户控制台：`/console/#/profile` →「交互偏好」，手势开关旁有「立即开启」按钮，可直接启动当前页面的手势
- 站点后台：`/_admin/#/settings` →「交互设置」
- 公开设置接口：`GET /api/auth/settings` 返回 `interaction`
- 用户偏好接口：`PUT /api/me/preferences`
- 后台设置接口：`GET/PUT /api/admin/settings`

用户没有单独设置时，跟随站点默认值。用户设置优先于站点默认。

- `virtual_keyboard_enabled`：屏幕键盘，站点默认关闭
- `gesture_enabled`：AR 手势开关，站点默认开启
- `gesture_cursor_speed`：光标跟随速度，1 最慢、10 最快，用户默认 6

## 屏幕键盘

输入框获得焦点后，页面底部弹出 QWERTY 键盘，支持字母、数字、符号、大小写、空格、退格、回车和收起。

- 支持 `text`、`search`、`email`、`password`、`url`、`tel`、`number` 和 `textarea`
- 不处理文件、日期时间、复选框、单选框等原生控件
- 回车会向输入框派发 Enter 事件；输入框在表单内时按浏览器原生行为提交
- 当前不包含中文拼音输入法，只提供拉丁字母、数字和符号
- 打开 AR 手势后会自动启用屏幕键盘，手势捏合输入框即可弹出；手势面板里有「屏幕键盘」开关，可以单独关闭
- 键盘弹出时手势面板自动隐藏，避免遮挡；收起键盘后恢复

## AR 手势

右下角「AR 手势」开关按需加载模型和摄像头，不预加载大文件。开关关闭时不请求摄像头，开启后不显示摄像头预览，而是在整个站点上叠加透明的手部骨架。

- 食指指尖移动页面光标
- 拇指与食指捏合点击；捏合时冻结点击位置，松开后可以再次点击
- 握拳暂停，张开手掌或直接捏合恢复
- 比耶向下滚动
- 手部骨架和关键点覆盖整个可视区域，摄像头画面只在后台用于识别，不展示
- 手势面板默认收起，只保留一行状态；点「展开」显示屏幕键盘和跟随速度，点「收起」只折叠面板，不会停止手势
- 停止手势请点右下角「AR 手势」总开关
- 手势面板和「交互偏好」都可以调整光标跟随速度，登录状态下会保存到账号

摄像头画面只在浏览器本地处理，不上传服务器。

## 部署要求

1. 摄像头只能在 HTTPS 或 `localhost` 下使用。
2. 必须随站点部署 `public/vendor/mediapipe/`，包含：
   - `vision_bundle.js`
   - `wasm/vision_wasm_internal.js`
   - `wasm/vision_wasm_internal.wasm`
   - `wasm/vision_wasm_module_internal.js`
   - `wasm/vision_wasm_module_internal.wasm`
   - `gesture_recognizer.task`
   - `LICENSE`
3. 每版站点新增约 38 MB 静态资源，主要是两个 WASM 变体和手势模型。页面优先从 jsDelivr 加载 `wasm/` 和 `gesture_recognizer.task`，失败会自动回退到本站 `public/vendor/mediapipe/`，因此本站目录必须保留作为兜底。CDN 地址固定在 `interaction.js` 的 `cdnBase`，升级模型时同步更新。
4. 必须保证 `.js` 返回 `application/javascript`、`.wasm` 返回 `application/wasm`。部分 nginx 默认把 `.mjs` 当成 `application/octet-stream`，会导致 `import()` 直接失败，所以模块入口统一使用 `vision_bundle.js`，不要改回 `.mjs`。
5. 执行数据库迁移：

```bash
php artisan migrate --force
```

如果 PHP CLI 没有启用 `pdo_sqlite`，先启用对应扩展，或临时使用：

```bash
php -d extension=pdo_sqlite artisan migrate --force
```


## 浏览器支持

- 桌面 Chrome / Edge：完整手势与屏幕键盘
- 安卓 Chrome：完整手势与屏幕键盘
- iOS Safari：手部骨架和键盘可用；手势识别受设备和浏览器限制
- 不支持 WebXR 真 AR，本功能是摄像头识别后在全站叠加手部骨架的交互层

## 验收清单

1. 官网、模型广场、控制台和站点后台右下角均出现「AR 手势」开关。
2. 点击输入框后屏幕键盘出现，字母、数字、符号、退格、回车和收起可用。
3. 个人中心关闭屏幕键盘后，当前用户不再弹出键盘；重新开启后恢复。
4. 后台关闭全站屏幕键盘后，未单独设置的用户不再弹出键盘。
5. 后台关闭手势交互后，全站右下角 AR 开关消失。
6. 打开 AR 开关并允许摄像头后，整个站点出现手部骨架、光标和状态文字，不显示摄像头预览；关闭开关后摄像头停止。
7. 手势面板默认收起，点「展开」显示设置；点「收起」只折叠面板，手势和摄像头继续运行。
8. 手势模式下捏合输入框会弹出屏幕键盘，手势面板里的「屏幕键盘」开关可以关闭；键盘弹出时面板隐藏，收起后恢复。
9. 手势面板和「交互偏好」可以调整跟随速度，刷新后仍保留。
10. 捏合点击可打开链接、按钮、菜单项和下拉选项，不会因为握拳暂停而失效。
11. 首次加载模型约 24 MB，后续使用浏览器缓存。
