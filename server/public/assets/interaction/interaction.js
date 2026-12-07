(function () {
    'use strict';

    const API = '/api';
    const CACHE_KEY = 'zz_interaction_defaults_v1';
    const DEFAULT_SPEED = 6;

    const state = {
        defaults: { keyboard: false, gesture: true },
        user: { keyboard: null, gesture: null, speed: null },
        ready: false,
    };

    function asPreference(value) {
        if (value === true || value === 1 || value === '1') return true;
        if (value === false || value === 0 || value === '0') return false;
        return null;
    }

    function clampSpeed(value) {
        const speed = Math.round(Number(value));
        if (!Number.isFinite(speed)) return DEFAULT_SPEED;
        return Math.min(10, Math.max(1, speed));
    }

    function effectiveSpeed() {
        return state.user.speed === null ? DEFAULT_SPEED : clampSpeed(state.user.speed);
    }

    function effective(key) {
        const own = state.user[key];
        if (own === true || own === false) return own;
        return !!state.defaults[key];
    }

    function readCache() {
        try {
            const raw = localStorage.getItem(CACHE_KEY);
            if (!raw) return;
            const data = JSON.parse(raw);
            if (data && typeof data === 'object') {
                state.defaults.keyboard = asPreference(data.keyboard) === true;
                state.defaults.gesture = asPreference(data.gesture) !== false;
            }
        } catch (error) {
            /* localStorage 不可用时使用默认值 */
        }
    }

    function writeCache() {
        try {
            localStorage.setItem(CACHE_KEY, JSON.stringify({
                keyboard: state.defaults.keyboard,
                gesture: state.defaults.gesture,
            }));
        } catch (error) {
            /* 忽略隐私模式下的存储失败 */
        }
    }

    function apply() {
        const keyboardOn = gesture.keyboardSession === null ? effective('keyboard') : gesture.keyboardSession;
        keyboard.setEnabled(keyboardOn);
        gesture.setCursorSpeed(effectiveSpeed());
        gesture.setEnabled(effective('gesture'));
        document.dispatchEvent(new CustomEvent('zz:interaction-changed', {
            detail: {
                keyboard: keyboardOn,
                gesture: effective('gesture'),
                speed: effectiveSpeed(),
            },
        }));
    }

    class ScreenKeyboard {
        constructor() {
            this.enabled = false;
            this.target = null;
            this.shift = false;
            this.layer = 'letters';
            this.root = null;
            this.body = null;
            this.targetLabel = null;
        }

        setEnabled(value) {
            this.enabled = !!value;
            if (!this.enabled) {
                this.close();
                return;
            }
            if (this.isEditable(document.activeElement)) this.open(document.activeElement);
        }

        mount() {
            if (this.root) return;
            const root = document.createElement('section');
            root.className = 'zz-keyboard';
            root.setAttribute('role', 'group');
            root.setAttribute('aria-label', '屏幕键盘');
            root.hidden = true;
            root.innerHTML = [
                '<div class="zz-kb-head">',
                '<span class="zz-kb-title">屏幕键盘</span>',
                '<span class="zz-kb-target"></span>',
                '<span class="zz-kb-head-spacer"></span>',
                '<button type="button" class="zz-kb-close" data-action="close">收起</button>',
                '</div>',
                '<div class="zz-kb-body"></div>',
            ].join('');
            document.body.appendChild(root);
            this.root = root;
            this.body = root.querySelector('.zz-kb-body');
            this.targetLabel = root.querySelector('.zz-kb-target');

            root.addEventListener('pointerdown', (event) => {
                // 保持当前输入框焦点，避免点击键盘时先触发 blur。
                event.preventDefault();
            });
            root.addEventListener('click', (event) => {
                const key = event.target.closest('button[data-action]');
                if (!key) return;
                event.preventDefault();
                this.press(key.dataset);
            });

            document.addEventListener('focusin', (event) => {
                if (!this.enabled) return;
                if (this.root && this.root.contains(event.target)) return;
                if (this.isEditable(event.target)) this.open(event.target);
            }, true);

            document.addEventListener('pointerdown', (event) => {
                if (!this.enabled || !this.root || this.root.hidden) {
                    if (this.enabled && this.isEditable(event.target) && this.root && this.root.hidden) this.open(event.target);
                    return;
                }
                if (this.root.contains(event.target)) return;
                if (this.isEditable(event.target)) {
                    if (this.root.hidden) this.open(event.target);
                    return;
                }
                this.close();
            }, true);

            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape' && this.root && !this.root.hidden) this.close();
            });

            window.addEventListener('resize', () => this.measure());
        }

        isEditable(element) {
            if (!element || element.nodeType !== 1) return false;
            if (element.disabled || element.readOnly) return false;
            if (element.isContentEditable) return true;
            if (element.tagName === 'TEXTAREA') return true;
            if (element.tagName !== 'INPUT') return false;
            const type = String(element.type || 'text').toLowerCase();
            return ['text', 'search', 'email', 'password', 'url', 'tel', 'number'].includes(type);
        }

        isNumeric() {
            return !!(this.target && String(this.target.type || '').toLowerCase() === 'number');
        }

        open(target) {
            if (!this.enabled || !this.isEditable(target)) return;
            this.mount();
            this.target = target;
            this.targetLabel.textContent = target.getAttribute('placeholder')
                || target.getAttribute('aria-label')
                || target.getAttribute('name')
                || (target.tagName === 'TEXTAREA' ? '文本输入' : '输入框');
            this.root.hidden = false;
            document.body.classList.add('zz-keyboard-open');
            this.render();
            requestAnimationFrame(() => this.measure());
        }

        close() {
            if (!this.root) return;
            this.root.hidden = true;
            this.target = null;
            this.shift = false;
            document.body.classList.remove('zz-keyboard-open');
            document.documentElement.style.setProperty('--zz-kb-height', '0px');
        }

        measure() {
            if (!this.root || this.root.hidden) return;
            const height = Math.max(0, this.root.getBoundingClientRect().height);
            document.documentElement.style.setProperty('--zz-kb-height', Math.ceil(height) + 'px');
        }

        key(label, options) {
            const item = options || {};
            const classes = ['zz-kb-key'];
            if (item.className) classes.push(item.className);
            const action = item.action || 'char';
            const value = item.value == null ? '' : String(item.value);
            return '<button type="button" class="' + classes.join(' ') + '" data-action="' + action + '"'
                + (value ? ' data-value="' + this.escape(value) + '"' : '')
                + ' aria-label="' + this.escape(item.aria || label) + '">' + this.escape(label) + '</button>';
        }

        escape(value) {
            return String(value)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        }

        render() {
            if (!this.body) return;
            const rows = this.isNumeric() ? this.numericRows() : this.layer === 'symbols' ? this.symbolRows() : this.letterRows();
            this.body.innerHTML = rows.map((row) => '<div class="zz-kb-row">' + row.join('') + '</div>').join('');
        }

        letterRows() {
            const letter = (value) => this.key(this.shift ? value.toUpperCase() : value, { value: this.shift ? value.toUpperCase() : value });
            const digits = '1234567890'.split('').map((value) => this.key(value, { value }));
            const row1 = 'qwertyuiop'.split('').map(letter);
            const row2 = 'asdfghjkl'.split('').map(letter);
            const row3 = [
                this.key(this.shift ? '大写开' : '大写', { action: 'shift', className: 'is-action is-wide', aria: '切换大写' }),
                ...'zxcvbnm'.split('').map(letter),
                this.key('退格', { action: 'backspace', className: 'is-action is-wide', aria: '退格' }),
            ];
            const row4 = [
                this.key('符号', { action: 'layer', className: 'is-action is-layer', aria: '切换到符号键盘' }),
                this.key(',', { value: ',' }),
                this.key('空格', { action: 'space', className: 'is-space', aria: '空格' }),
                this.key('.', { value: '.' }),
                this.key('回车', { action: 'enter', className: 'is-enter', aria: '回车' }),
            ];
            return [digits, row1, row2, row3, row4];
        }

        symbolRows() {
            const row1 = '!@#$%^&*()'.split('').map((value) => this.key(value, { value }));
            const row2 = '-_=+[]{}'.split('').map((value) => this.key(value, { value }));
            const row3 = [
                this.key('字母', { action: 'layer', className: 'is-action is-layer', aria: '切换到字母键盘' }),
                ...';:\'",./?'.split('').map((value) => this.key(value, { value })),
                this.key('退格', { action: 'backspace', className: 'is-action is-wide', aria: '退格' }),
            ];
            const row4 = [
                this.key('空格', { action: 'space', className: 'is-space', aria: '空格' }),
                this.key('回车', { action: 'enter', className: 'is-enter', aria: '回车' }),
            ];
            return [row1, row2, row3, row4];
        }

        numericRows() {
            return [
                '1234567890'.split('').map((value) => this.key(value, { value })),
                ['-', '.', '/', ':'].map((value) => this.key(value, { value })),
                [
                    this.key('退格', { action: 'backspace', className: 'is-action is-wide', aria: '退格' }),
                    this.key('回车', { action: 'enter', className: 'is-enter', aria: '回车' }),
                ],
            ];
        }

        press(dataset) {
            if (!this.target) return;
            const action = dataset.action || 'char';
            if (action === 'close') {
                this.close();
                return;
            }
            if (action === 'shift') {
                this.shift = !this.shift;
                this.render();
                return;
            }
            if (action === 'layer') {
                this.layer = this.layer === 'letters' ? 'symbols' : 'letters';
                this.shift = false;
                this.render();
                return;
            }
            if (action === 'backspace') {
                this.backspace();
                return;
            }
            if (action === 'space') {
                this.insert(' ');
                return;
            }
            if (action === 'enter') {
                this.enter();
                return;
            }
            if (action === 'char') {
                this.insert(dataset.value || '');
                if (this.shift) {
                    this.shift = false;
                    this.render();
                }
            }
        }

        insert(text) {
            const element = this.target;
            if (!element || !text) return;
            const start = typeof element.selectionStart === 'number' ? element.selectionStart : element.value.length;
            const end = typeof element.selectionEnd === 'number' ? element.selectionEnd : element.value.length;
            try {
                element.setRangeText(text, start, end, 'end');
            } catch (error) {
                element.value = element.value.slice(0, start) + text + element.value.slice(end);
                try {
                    element.setSelectionRange(start + text.length, start + text.length);
                } catch (ignored) {
                    /* number 输入框不支持选区 */
                }
            }
            element.dispatchEvent(new Event('input', { bubbles: true }));
        }

        backspace() {
            const element = this.target;
            if (!element) return;
            const start = typeof element.selectionStart === 'number' ? element.selectionStart : element.value.length;
            const end = typeof element.selectionEnd === 'number' ? element.selectionEnd : element.value.length;
            if (start !== end) {
                try {
                    element.setRangeText('', start, end, 'end');
                } catch (error) {
                    element.value = element.value.slice(0, start) + element.value.slice(end);
                }
            } else if (start > 0) {
                try {
                    element.setRangeText('', start - 1, start, 'end');
                } catch (error) {
                    element.value = element.value.slice(0, start - 1) + element.value.slice(start);
                }
            }
            element.dispatchEvent(new Event('input', { bubbles: true }));
        }

        enter() {
            const element = this.target;
            if (!element) return;
            if (element.tagName === 'TEXTAREA') {
                this.insert('\n');
                return;
            }
            const allowed = element.dispatchEvent(new KeyboardEvent('keydown', {
                key: 'Enter',
                code: 'Enter',
                keyCode: 13,
                which: 13,
                bubbles: true,
                cancelable: true,
            }));
            if (allowed && element.form) {
                try {
                    element.form.requestSubmit();
                } catch (error) {
                    /* 旧浏览器不支持 requestSubmit */
                }
            }
            this.close();
        }
    }

    const HAND_CONNECTIONS = [
        [0, 1], [1, 2], [2, 3], [3, 4],
        [0, 5], [5, 6], [6, 7], [7, 8],
        [5, 9], [9, 10], [10, 11], [11, 12],
        [9, 13], [13, 14], [14, 15], [15, 16],
        [13, 17], [17, 18], [18, 19], [19, 20],
        [0, 17],
    ];

    const GESTURE_LABELS = {
        None: '未识别',
        Closed_Fist: '握拳',
        Open_Palm: '张开手掌',
        Pointing_Up: '食指指向',
        Thumb_Down: '拇指向下',
        Thumb_Up: '拇指向上',
        Victory: '比耶',
        ILoveYou: '手势',
    };

    class GestureMode {
        constructor() {
            this.enabled = false;
            this.active = false;
            this.loading = false;
            this.session = 0;
            this.launcher = null;
            this.layer = null;
            this.panel = null;
            this.headState = null;
            this.collapseButton = null;
            this.video = null;
            this.canvas = null;
            this.context = null;
            this.cursor = null;
            this.status = null;
            this.recognizer = null;
            this.stream = null;
            this.frame = 0;
            this.lastVideoTime = -1;
            this.smoothX = window.innerWidth / 2;
            this.smoothY = window.innerHeight / 2;
            this.cursorSpeed = DEFAULT_SPEED;
            this.follow = this.followFor(DEFAULT_SPEED);
            this.pinching = false;
            this.pinchFrames = 0;
            this.pinchX = 0;
            this.pinchY = 0;
            this.paused = false;
            this.lastClick = 0;
            this.lastScroll = 0;
            this.currentGesture = '';
            this.keyboardToggle = null;
            this.speedInput = null;
            this.speedOutput = null;
            this.keyboardSession = null;
            this.keyboardWasEnabled = null;
        }

        followFor(speed) {
            return 0.12 + ((clampSpeed(speed) - 1) / 9) * 0.68;
        }

        setCursorSpeed(value) {
            this.cursorSpeed = clampSpeed(value);
            this.follow = this.followFor(this.cursorSpeed);
            if (this.speedInput) this.speedInput.value = String(this.cursorSpeed);
            if (this.speedOutput) this.speedOutput.textContent = String(this.cursorSpeed);
        }

        syncKeyboardToggle() {
            if (!this.keyboardToggle) return;
            const on = this.keyboardSession === true;
            this.keyboardToggle.classList.toggle('is-active', on);
            this.keyboardToggle.setAttribute('aria-checked', on ? 'true' : 'false');
        }

        restoreKeyboard() {
            if (this.keyboardSession === null) return;
            const previous = this.keyboardWasEnabled === true;
            this.keyboardSession = null;
            this.keyboardWasEnabled = null;
            keyboard.setEnabled(previous);
            this.syncKeyboardToggle();
        }

        setEnabled(value) {
            this.enabled = !!value;
            if (this.enabled) {
                this.ensureLauncher();
            } else {
                this.stop();
                if (this.launcher) {
                    this.launcher.remove();
                    this.launcher = null;
                }
            }
        }

        ensureLauncher() {
            if (this.launcher) return;
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'zz-gesture-launcher';
            button.setAttribute('role', 'switch');
            button.setAttribute('aria-checked', 'false');
            button.setAttribute('aria-label', '开启 AR 手势交互');
            button.innerHTML = [
                '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">',
                '<path d="M8 11V5.5a1.5 1.5 0 0 1 3 0V11"/>',
                '<path d="M11 10V4.5a1.5 1.5 0 0 1 3 0V11"/>',
                '<path d="M14 10V6.5a1.5 1.5 0 0 1 3 0V12"/>',
                '<path d="M17 11V9a1.5 1.5 0 0 1 3 0v5.5a6.5 6.5 0 0 1-6.5 6.5H12a6 6 0 0 1-4.24-1.76L4 15.5a1.7 1.7 0 0 1 2.4-2.4L8 14.7"/>',
                '</svg>',
                '<span class="zz-gesture-launcher-label">AR 手势</span>',
                '<span class="zz-gesture-switch" aria-hidden="true"></span>',
            ].join('');
            button.addEventListener('click', () => {
                if (this.active || this.loading) this.stop();
                else this.start();
            });
            document.body.appendChild(button);
            this.launcher = button;
            this.setLauncherState(false);
        }

        setLauncherState(active) {
            if (!this.launcher) return;
            const on = !!active;
            this.launcher.classList.toggle('is-active', on);
            this.launcher.setAttribute('aria-checked', on ? 'true' : 'false');
            this.launcher.setAttribute('aria-label', on ? '关闭 AR 手势交互' : '开启 AR 手势交互');
        }

        ensureLayer() {
            if (this.layer) return;
            const layer = document.createElement('div');
            layer.className = 'zz-gesture-layer';
            layer.hidden = true;
            layer.innerHTML = [
                '<section class="zz-gesture-panel is-collapsed" role="dialog" aria-modal="false" aria-label="AR 手势交互">',
                '<div class="zz-gesture-head">',
                '<div class="zz-gesture-title"><span class="zz-gesture-dot"></span><span>AR 手势</span></div>',
                '<span class="zz-gesture-head-state">正在启动</span>',
                '<button type="button" class="zz-gesture-collapse" aria-expanded="false">展开</button>',
                '</div>',
                '<div class="zz-gesture-panel-body">',
                '<div class="zz-gesture-status"><strong>正在启动</strong><span>首次开启需要允许摄像头权限。</span></div>',
                '<div class="zz-gesture-controls">',
                '<div class="zz-gesture-control">',
                '<span>屏幕键盘</span>',
                '<button type="button" class="zz-gesture-kb-toggle" role="switch" aria-checked="true" aria-label="手势模式下显示屏幕键盘"><span class="zz-gesture-switch" aria-hidden="true"></span></button>',
                '</div>',
                '<label class="zz-gesture-control zz-gesture-speed">',
                '<span>跟随速度</span>',
                '<input type="range" min="1" max="10" step="1" value="6" aria-label="光标跟随速度">',
                '<output>6</output>',
                '</label>',
                '</div>',
                '<div class="zz-gesture-tips">食指移动光标，捏合点击；握拳暂停，张开恢复；比耶向下滚动。</div>',
                '</div>',
                '</section>',
                '<canvas class="zz-gesture-overlay"></canvas>',
                '<video class="zz-gesture-source" muted playsinline></video>',
            ].join('');
            document.body.appendChild(layer);
            const cursor = document.createElement('div');
            cursor.className = 'zz-gesture-cursor';
            cursor.hidden = true;
            document.body.appendChild(cursor);
            this.layer = layer;
            this.panel = layer.querySelector('.zz-gesture-panel');
            this.video = layer.querySelector('.zz-gesture-source');
            this.canvas = layer.querySelector('.zz-gesture-overlay');
            this.context = this.canvas.getContext('2d');
            this.cursor = cursor;
            this.status = layer.querySelector('.zz-gesture-status');
            this.headState = layer.querySelector('.zz-gesture-head-state');
            this.collapseButton = layer.querySelector('.zz-gesture-collapse');
            this.keyboardToggle = layer.querySelector('.zz-gesture-kb-toggle');
            this.speedInput = layer.querySelector('.zz-gesture-speed input');
            this.speedOutput = layer.querySelector('.zz-gesture-speed output');
            this.setCursorSpeed(this.cursorSpeed);
            this.keyboardToggle.addEventListener('click', () => {
                const next = this.keyboardSession !== true;
                this.keyboardSession = next;
                keyboard.setEnabled(next);
                this.syncKeyboardToggle();
            });
            this.speedInput.addEventListener('input', () => {
                const value = this.speedInput.value;
                this.setCursorSpeed(value);
                if (window.ZZInteraction) window.ZZInteraction.setPreference('speed', value);
            });
            this.speedInput.addEventListener('change', () => {
                if (window.ZZInteraction) window.ZZInteraction.setPreference('speed', this.speedInput.value, true);
            });
            this.collapseButton.addEventListener('click', () => this.toggleCollapsed());
            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape' && this.active) this.stop();
            });
            window.addEventListener('pagehide', () => this.stop());
        }

        setCollapsed(value) {
            if (!this.panel) return;
            const collapsed = !!value;
            this.panel.classList.toggle('is-collapsed', collapsed);
            if (this.collapseButton) {
                this.collapseButton.textContent = collapsed ? '展开' : '收起';
                this.collapseButton.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            }
        }

        toggleCollapsed() {
            if (!this.panel) return;
            this.setCollapsed(!this.panel.classList.contains('is-collapsed'));
        }

        setStatus(title, detail) {
            if (this.headState) this.headState.textContent = title;
            if (!this.status) return;
            const key = title + '\n' + (detail || '');
            if (this.statusCache === key) return;
            this.statusCache = key;
            this.status.innerHTML = '<strong>' + this.escape(title) + '</strong><span>' + this.escape(detail || '') + '</span>';
        }

        escape(value) {
            return String(value)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        }

        async start() {
            if (this.active || this.loading) return;
            this.ensureLayer();
            this.keyboardWasEnabled = keyboard.enabled;
            this.keyboardSession = true;
            keyboard.setEnabled(true);
            this.syncKeyboardToggle();
            const session = ++this.session;
            this.loading = true;
            this.active = true;
            this.paused = false;
            this.pinching = false;
            this.pinchFrames = 0;
            this.lastVideoTime = -1;
            this.layer.hidden = false;
            this.setCollapsed(true);
            this.panel.classList.remove('is-error');
            this.cursor.hidden = true;
            this.resetPinch();
            this.statusCache = '';
            this.setLauncherState(true);
            this.setStatus('正在启动', '首次开启需要允许摄像头权限。');

            try {
                if (!window.isSecureContext) {
                    throw new Error('摄像头只能在 HTTPS 或 localhost 下使用');
                }
                if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                    throw new Error('当前浏览器不支持摄像头接口');
                }

                const streamPromise = navigator.mediaDevices.getUserMedia({
                    audio: false,
                    video: {
                        facingMode: 'user',
                        width: { ideal: 1280 },
                        height: { ideal: 720 },
                        frameRate: { ideal: 30 },
                    },
                });
                const timeout = new Promise((resolve, reject) => {
                    setTimeout(() => reject(new Error('摄像头启动超时，请检查权限或设备后重试')), 30000);
                });
                const stream = await Promise.race([streamPromise, timeout]);
                if (!this.active || session !== this.session) {
                    stream.getTracks().forEach((track) => track.stop());
                    return;
                }
                this.stream = stream;
                streamPromise.then((lateStream) => {
                    if (this.stream !== lateStream) lateStream.getTracks().forEach((track) => track.stop());
                }).catch(() => {});
                this.video.srcObject = this.stream;
                await this.video.play();
                if (!this.active || session !== this.session) {
                    this.stopStream();
                    return;
                }
                this.setStatus('摄像头已就绪', '正在加载本地手势模型，首次会稍慢。');
                await this.loadRecognizer();
                if (!this.active || session !== this.session) {
                    return;
                }

                this.setStatus('模型已就绪', '把手掌放进画面，食指移动光标，捏合点击。');
                this.loop();
            } catch (error) {
                if (session === this.session) this.fail(error);
            } finally {
                if (session === this.session) this.loading = false;
            }
        }

        async loadRecognizer() {
            if (this.recognizer) return this.recognizer;
            const vision = await import('/vendor/mediapipe/vision_bundle.js');
            const cdnBase = 'https://cdn.jsdelivr.net/gh/dawgnation1986/zz-relay@d8afce3/server/public/vendor/mediapipe';
            const localBase = '/vendor/mediapipe';
            const build = async (base) => {
                const fileset = await vision.FilesetResolver.forVisionTasks(base + '/wasm');
                const options = {
                    baseOptions: {
                        modelAssetPath: base + '/gesture_recognizer.task',
                        delegate: 'GPU',
                    },
                    runningMode: 'VIDEO',
                    numHands: 1,
                    minHandDetectionConfidence: 0.4,
                    minHandPresenceConfidence: 0.4,
                    minTrackingConfidence: 0.4,
                };
                try {
                    return await vision.GestureRecognizer.createFromOptions(fileset, options);
                } catch (error) {
                    options.baseOptions.delegate = 'CPU';
                    return vision.GestureRecognizer.createFromOptions(fileset, options);
                }
            };
            const withTimeout = (promise, ms) => new Promise((resolve, reject) => {
                const timer = setTimeout(() => reject(new Error('CDN 加载超时')), ms);
                promise.then((value) => {
                    clearTimeout(timer);
                    resolve(value);
                }, (error) => {
                    clearTimeout(timer);
                    reject(error);
                });
            });
            this.setStatus('正在加载模型', '优先从 CDN 加载手势模型，失败会自动回退本站。');
            try {
                this.recognizer = await withTimeout(build(cdnBase), 30000);
            } catch (error) {
                this.setStatus('正在加载模型', 'CDN 不可用，正在从本站加载手势模型，首次会稍慢。');
                this.recognizer = await build(localBase);
            }
            return this.recognizer;
        }

        loop() {
            if (!this.active) return;
            if (this.video && this.video.readyState >= 2 && this.video.currentTime !== this.lastVideoTime) {
                this.lastVideoTime = this.video.currentTime;
                try {
                    const result = this.recognizer.recognizeForVideo(this.video, performance.now());
                    this.consume(result);
                } catch (error) {
                    /* 单帧识别失败不终止会话 */
                }
            }
            this.frame = requestAnimationFrame(() => this.loop());
        }

        consume(result) {
            const landmarks = result && result.landmarks && result.landmarks[0];
            const gesture = result && result.gestures && result.gestures[0] && result.gestures[0][0];
            const name = gesture ? gesture.categoryName : '';
            this.currentGesture = name;
            this.draw(landmarks);

            if (!landmarks) {
                this.cursor.hidden = true;
                this.resetPinch();
                this.setStatus('等待手掌', '把手掌放进画面，保持光线充足。');
                return;
            }

            const indexTip = landmarks[8];
            const viewportWidth = document.documentElement.clientWidth || window.innerWidth;
            const viewportHeight = document.documentElement.clientHeight || window.innerHeight;
            const targetX = (1 - indexTip.x) * viewportWidth;
            const targetY = indexTip.y * viewportHeight;
            const moveX = targetX - this.smoothX;
            const moveY = targetY - this.smoothY;
            const follow = Math.hypot(moveX, moveY) > 90 ? Math.min(0.9, this.follow + 0.25) : this.follow;
            this.smoothX += moveX * follow;
            this.smoothY += moveY * follow;
            this.cursor.hidden = false;
            if (this.pinching) {
                this.cursor.style.transform = 'translate3d(' + Math.round(this.pinchX) + 'px,' + Math.round(this.pinchY) + 'px,0)';
            } else {
                this.cursor.style.transform = 'translate3d(' + Math.round(this.smoothX) + 'px,' + Math.round(this.smoothY) + 'px,0)';
            }

            const handSize = this.distance(landmarks[0], landmarks[9]) || 0.1;
            const pinch = this.distance(landmarks[4], landmarks[8]) / handSize;
            const indexExtension = this.distance(landmarks[8], landmarks[5]) / handSize;
            const pinchReady = pinch < 0.5 && indexExtension > 0.42;

            if (pinchReady) {
                this.paused = false;
                this.setStatus('捏合点击', '拇指与食指捏合后松开，再次捏合可继续点击。');
            } else if (name === 'Closed_Fist' && !this.pinching) {
                this.paused = true;
                this.resetPinch();
                this.setStatus('已暂停', '握拳暂停指针，张开手掌或捏合继续。');
            } else if (name === 'Open_Palm') {
                this.paused = false;
                this.setStatus('指针已启用', '食指移动光标，拇指与食指捏合点击。');
            } else {
                this.setStatus('手势：' + (GESTURE_LABELS[name] || '识别中'), '食指移动光标，捏合点击；握拳暂停；比耶向下滚动。');
            }

            this.cursor.classList.toggle('is-paused', this.paused);

            if (name === 'Victory') {
                const now = performance.now();
                if (now - this.lastScroll > 1400) {
                    this.lastScroll = now;
                    window.scrollBy({ top: Math.round(window.innerHeight * 0.78), behavior: 'smooth' });
                }
            }

            if (this.paused) {
                this.resetPinch();
                return;
            }

            if (pinchReady) {
                this.pinchFrames += 1;
                if (this.pinchFrames >= 2 && !this.pinching) {
                    const now = performance.now();
                    if (now - this.lastClick > 450) {
                        this.pinching = true;
                        this.lastClick = now;
                        this.pinchX = this.smoothX;
                        this.pinchY = this.smoothY;
                        this.cursor.classList.add('is-pinching');
                        this.clickAt(this.pinchX, this.pinchY);
                    } else {
                        this.pinchFrames = 0;
                    }
                }
            } else if (pinch > 0.62 || indexExtension <= 0.5) {
                this.resetPinch();
            }
        }

        resetPinch() {
            this.pinchFrames = 0;
            this.pinching = false;
            if (this.cursor) this.cursor.classList.remove('is-pinching');
        }

        distance(a, b) {
            if (!a || !b) return 0;
            return Math.hypot(a.x - b.x, a.y - b.y);
        }

        draw(landmarks) {
            if (!this.canvas || !this.context) return;
            const width = document.documentElement.clientWidth || window.innerWidth;
            const height = document.documentElement.clientHeight || window.innerHeight;
            if (this.canvas.width !== width || this.canvas.height !== height) {
                this.canvas.width = width;
                this.canvas.height = height;
            }
            const context = this.context;
            context.clearRect(0, 0, width, height);
            if (!landmarks) return;

            const pointAt = (point) => ({ x: (1 - point.x) * width, y: point.y * height });
            context.lineWidth = Math.max(1.5, width / 700);
            context.strokeStyle = 'rgba(56, 189, 248, 0.5)';
            for (const pair of HAND_CONNECTIONS) {
                const a = landmarks[pair[0]];
                const b = landmarks[pair[1]];
                if (!a || !b) continue;
                const start = pointAt(a);
                const end = pointAt(b);
                context.beginPath();
                context.moveTo(start.x, start.y);
                context.lineTo(end.x, end.y);
                context.stroke();
            }

            const baseRadius = Math.max(2.5, Math.min(5, width / 280));
            landmarks.forEach((point, index) => {
                const isIndexTip = index === 8;
                const isThumbTip = index === 4;
                const tip = isIndexTip || isThumbTip;
                const position = pointAt(point);
                context.beginPath();
                context.fillStyle = isIndexTip
                    ? 'rgba(37, 99, 235, 0.95)'
                    : isThumbTip
                        ? 'rgba(250, 204, 21, 0.95)'
                        : 'rgba(56, 189, 248, 0.85)';
                context.shadowColor = isIndexTip ? 'rgba(37, 99, 235, 0.5)' : 'transparent';
                context.shadowBlur = tip ? baseRadius * 3 : 0;
                context.arc(position.x, position.y, tip ? baseRadius * 1.7 : baseRadius, 0, Math.PI * 2);
                context.fill();
            });
            context.shadowBlur = 0;
        }

        clickAt(x, y) {
            const element = document.elementFromPoint(x, y);
            if (!element || this.layer.contains(element)) return;
            const target = element.closest('a,button,input,textarea,select,summary,label,[role="button"],[role="link"],[role="option"],[role="menuitem"],[role="tab"],[role="switch"],[role="checkbox"],[role="radio"],[contenteditable="true"],.el-menu-item,.el-dropdown-menu__item,.el-select-dropdown__item');
            if (!target || target.disabled) return;
            this.cursor.classList.add('is-clicking');
            setTimeout(() => this.cursor.classList.remove('is-clicking'), 160);
            if (target.matches('input,textarea,select,[contenteditable="true"]')) {
                target.focus({ preventScroll: true });
            }
            target.click();
        }

        fail(error) {
            const message = this.errorMessage(error);
            this.active = false;
            this.panel.classList.add('is-error');
            this.setCollapsed(false);
            this.setStatus('启动失败', message);
            this.stopStream();
            this.cursor.hidden = true;
            this.resetPinch();
            this.setLauncherState(false);
            this.restoreKeyboard();
        }

        errorMessage(error) {
            if (!window.isSecureContext) return '需要 HTTPS 或 localhost 才能使用摄像头。';
            if (error && error.name === 'NotAllowedError') return '摄像头权限被拒绝，请在浏览器地址栏允许后重试。';
            if (error && error.name === 'NotFoundError') return '没有找到摄像头设备。';
            if (error && error.name === 'NotReadableError') return '摄像头正被其他程序占用。';
            return (error && error.message) || '无法启动手势识别。';
        }

        stopStream() {
            if (this.stream) {
                this.stream.getTracks().forEach((track) => track.stop());
                this.stream = null;
            }
            if (this.video) {
                this.video.srcObject = null;
            }
        }

        stop() {
            this.session += 1;
            this.active = false;
            this.loading = false;
            if (this.frame) {
                cancelAnimationFrame(this.frame);
                this.frame = 0;
            }
            this.stopStream();
            if (this.recognizer) {
                try {
                    this.recognizer.close();
                } catch (error) {
                    /* 忽略关闭失败 */
                }
                this.recognizer = null;
            }
            if (this.layer) this.layer.hidden = true;
            if (this.cursor) this.cursor.hidden = true;
            this.resetPinch();
            this.setLauncherState(false);
            this.restoreKeyboard();
        }
    }

    const keyboard = new ScreenKeyboard();
    const gesture = new GestureMode();

    async function loadPreferences() {
        readCache();
        apply();

        try {
            const response = await fetch(API + '/auth/settings', {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            if (response.ok) {
                const data = await response.json();
                const interaction = data && data.interaction ? data.interaction : {};
                const siteKeyboard = asPreference(interaction.virtual_keyboard_enabled);
                const siteGesture = asPreference(interaction.gesture_enabled);
                if (siteKeyboard !== null) state.defaults.keyboard = siteKeyboard;
                if (siteGesture !== null) state.defaults.gesture = siteGesture;
                writeCache();
                apply();
            }
        } catch (error) {
            /* 离线或接口不可用时保留缓存 */
        }

        let token = '';
        try {
            token = localStorage.getItem('zz_token') || '';
        } catch (error) {
            token = '';
        }
        if (!token) return;

        try {
            const response = await fetch(API + '/me', {
                headers: {
                    Accept: 'application/json',
                    Authorization: 'Bearer ' + token,
                },
                credentials: 'same-origin',
            });
            if (!response.ok) return;
            const data = await response.json();
            const user = data && data.user ? data.user : {};
            const ownKeyboard = asPreference(user.virtual_keyboard_enabled);
            const ownGesture = asPreference(user.gesture_enabled);
            const ownSpeed = user.gesture_cursor_speed;
            state.user.keyboard = ownKeyboard;
            state.user.gesture = ownGesture;
            state.user.speed = ownSpeed === null || ownSpeed === undefined || ownSpeed === ''
                ? null
                : clampSpeed(ownSpeed);

            const site = data && data.site_interaction ? data.site_interaction : null;
            if (site) {
                const siteKeyboard = asPreference(site.virtual_keyboard_enabled);
                const siteGesture = asPreference(site.gesture_enabled);
                if (siteKeyboard !== null) state.defaults.keyboard = siteKeyboard;
                if (siteGesture !== null) state.defaults.gesture = siteGesture;
                writeCache();
            }
            state.ready = true;
            apply();
        } catch (error) {
            /* 未登录或接口不可用时按站点默认处理 */
        }
    }

    function setPreference(key, value, persist) {
        if (key === 'speed') {
            state.user.speed = clampSpeed(value);
            apply();
            if (persist) persistPreference('gesture_cursor_speed', state.user.speed);
            return;
        }
        if (key !== 'keyboard' && key !== 'gesture') return;
        state.user[key] = !!value;
        apply();
        if (persist) persistPreference(key === 'keyboard' ? 'virtual_keyboard_enabled' : 'gesture_enabled', value ? 1 : 0);
    }

    async function persistPreference(field, value) {
        let token = '';
        try {
            token = localStorage.getItem('zz_token') || '';
        } catch (error) {
            token = '';
        }
        if (!token) return;
        try {
            await fetch(API + '/me/preferences', {
                method: 'PUT',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    Authorization: 'Bearer ' + token,
                },
                credentials: 'same-origin',
                body: JSON.stringify({ [field]: value }),
            });
        } catch (error) {
            /* 设置已在本机生效，网络恢复后可在个人中心重新保存 */
        }
    }

    function setSiteDefault(key, value) {
        if (key !== 'keyboard' && key !== 'gesture') return;
        state.defaults[key] = !!value;
        writeCache();
        apply();
    }

    window.ZZInteraction = {
        setPreference,
        setSiteDefault,
        refresh: loadPreferences,
        openGesture: () => gesture.start(),
        closeGesture: () => gesture.stop(),
        openKeyboard: () => keyboard.open(document.activeElement),
        getState: () => ({
            keyboard: gesture.keyboardSession === null ? effective('keyboard') : gesture.keyboardSession,
            gesture: effective('gesture'),
            speed: effectiveSpeed(),
            site: { ...state.defaults },
            user: { ...state.user },
        }),
    };

    function init() {
        keyboard.mount();
        loadPreferences();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, { once: true });
    } else {
        init();
    }
})();
