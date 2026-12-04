(function () {
    'use strict';

    var origin = location.origin;

    /* ---------------- 代码示例 ---------------- */

    var snippets = {
        python: [
            '<span class="tok-key">from</span> openai <span class="tok-key">import</span> OpenAI',
            '',
            'client = OpenAI(',
            '    base_url=<span class="tok-str">"' + origin + '/v1"</span>,',
            '    api_key=<span class="tok-str">"sk-你的令牌"</span>,',
            ')',
            '',
            'resp = client.chat.completions.<span class="tok-fn">create</span>(',
            '    model=<span class="tok-str">"Qwen/Qwen3-8B"</span>,',
            '    messages=[{<span class="tok-str">"role"</span>: <span class="tok-str">"user"</span>, <span class="tok-str">"content"</span>: <span class="tok-str">"你好"</span>}],',
            '    stream=<span class="tok-key">True</span>,',
            ')',
            '',
            '<span class="tok-key">for</span> chunk <span class="tok-key">in</span> resp:',
            '    <span class="tok-fn">print</span>(chunk.choices[<span class="tok-num">0</span>].delta.content <span class="tok-key">or</span> <span class="tok-str">""</span>, end=<span class="tok-str">""</span>)'
        ].join('\n'),

        curl: [
            'curl ' + origin + '/v1/chat/completions \\',
            '  -H <span class="tok-str">"Authorization: Bearer sk-你的令牌"</span> \\',
            '  -H <span class="tok-str">"Content-Type: application/json"</span> \\',
            '  -d <span class="tok-str">\'{',
            '    "model": "Qwen/Qwen3-8B",',
            '    "messages": [',
            '      {"role": "user", "content": "你好"}',
            '    ],',
            '    "stream": true',
            '  }\'</span>'
        ].join('\n'),

        node: [
            '<span class="tok-key">import</span> OpenAI <span class="tok-key">from</span> <span class="tok-str">"openai"</span>;',
            '',
            '<span class="tok-key">const</span> client = <span class="tok-key">new</span> <span class="tok-fn">OpenAI</span>({',
            '  baseURL: <span class="tok-str">"' + origin + '/v1"</span>,',
            '  apiKey: <span class="tok-str">"sk-你的令牌"</span>,',
            '});',
            '',
            '<span class="tok-key">const</span> stream = <span class="tok-key">await</span> client.chat.completions.<span class="tok-fn">create</span>({',
            '  model: <span class="tok-str">"Qwen/Qwen3-8B"</span>,',
            '  messages: [{ role: <span class="tok-str">"user"</span>, content: <span class="tok-str">"你好"</span> }],',
            '  stream: <span class="tok-key">true</span>,',
            '});',
            '',
            '<span class="tok-key">for await</span> (<span class="tok-key">const</span> chunk <span class="tok-key">of</span> stream) {',
            '  process.stdout.<span class="tok-fn">write</span>(chunk.choices[<span class="tok-num">0</span>]?.delta?.content || <span class="tok-str">""</span>);',
            '}'
        ].join('\n')
    };

    var codeBlock = document.getElementById('codeBlock');
    var codeTabs = document.getElementById('codeTabs');
    var copyButton = document.getElementById('copyCode');
    var activeLang = 'python';

    function renderCode(lang) {
        activeLang = lang;
        if (codeBlock) {
            codeBlock.innerHTML = snippets[lang] || snippets.python;
        }
        if (codeTabs) {
            Array.prototype.forEach.call(codeTabs.querySelectorAll('button'), function (button) {
                button.classList.toggle('active', button.dataset.lang === lang);
            });
        }
    }

    if (codeTabs) {
        codeTabs.addEventListener('click', function (event) {
            var button = event.target.closest('button[data-lang]');
            if (button) {
                renderCode(button.dataset.lang);
            }
        });
    }

    function fallbackCopy(text) {
        var area = document.createElement('textarea');
        area.value = text;
        area.setAttribute('readonly', '');
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        try {
            document.execCommand('copy');
        } catch (e) {
            /* 忽略 */
        }
        document.body.removeChild(area);
    }

    if (copyButton) {
        copyButton.addEventListener('click', function () {
            var text = codeBlock ? codeBlock.textContent : '';
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(function () {
                    flashCopied();
                }).catch(function () {
                    fallbackCopy(text);
                    flashCopied();
                });
            } else {
                fallbackCopy(text);
                flashCopied();
            }
        });
    }

    function flashCopied() {
        if (!copyButton) {
            return;
        }
        var original = copyButton.textContent;
        copyButton.textContent = '已复制';
        copyButton.disabled = true;
        setTimeout(function () {
            copyButton.textContent = original;
            copyButton.disabled = false;
        }, 1600);
    }

    renderCode('python');

    /* ---------------- 导航 ---------------- */

    var nav = document.getElementById('siteNav');
    var navToggle = document.getElementById('navToggle');
    var navLinks = document.getElementById('navLinks');

    function onScroll() {
        if (nav) {
            nav.classList.toggle('scrolled', window.scrollY > 8);
        }
    }

    window.addEventListener('scroll', onScroll, { passive: true });
    onScroll();

    if (navToggle && navLinks) {
        navToggle.addEventListener('click', function () {
            var open = navLinks.classList.toggle('open');
            navToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });

        navLinks.addEventListener('click', function (event) {
            if (event.target.tagName === 'A') {
                navLinks.classList.remove('open');
                navToggle.setAttribute('aria-expanded', 'false');
            }
        });

        window.addEventListener('resize', function () {
            if (window.innerWidth > 960) {
                navLinks.classList.remove('open');
                navToggle.setAttribute('aria-expanded', 'false');
            }
        });
    }

    /* ---------------- 价格表 ---------------- */

    var priceBody = document.getElementById('priceBody');
    var priceCount = document.getElementById('priceCount');
    var typeFilter = document.getElementById('typeFilter');
    var searchInput = document.getElementById('modelSearch');

    var prices = [];
    var activeType = 'all';
    var keyword = '';

    var typeLabels = { chat: '对话', embedding: '向量', image: '图像' };
    var typeClasses = { chat: 'type-chat', embedding: 'type-embedding', image: 'type-image' };

    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function money(value) {
        var number = Number(value || 0);
        if (!number) {
            return '—';
        }
        var fixed = number >= 1 ? number.toFixed(2) : number.toFixed(4);
        return '$' + fixed.replace(/0+$/, '').replace(/\.$/, '');
    }

    function priceCells(item) {
        if (item.type === 'image') {
            return {
                input: '—',
                output: item.fixed_price ? money(item.fixed_price) + ' / 张' : '—'
            };
        }
        if (item.type === 'embedding') {
            return {
                input: money(item.prompt_price),
                output: '—'
            };
        }
        return {
            input: money(item.prompt_price),
            output: money(item.completion_price)
        };
    }

    function renderPrices() {
        if (!priceBody) {
            return;
        }

        var filtered = prices.filter(function (item) {
            var typeOk = activeType === 'all' || item.type === activeType;
            var keyOk = !keyword || String(item.model).toLowerCase().indexOf(keyword) !== -1
                || String(item.remark || '').toLowerCase().indexOf(keyword) !== -1;
            return typeOk && keyOk;
        });

        if (!filtered.length) {
            priceBody.innerHTML = '<tr><td colspan="5" class="table-empty">没有匹配的模型，换个关键词试试</td></tr>';
        } else {
            priceBody.innerHTML = filtered.map(function (item) {
                var cells = priceCells(item);
                var type = typeLabels[item.type] || item.type;
                var typeClass = typeClasses[item.type] || 'type-chat';
                return '<tr>'
                    + '<td><span class="model-name"><span class="model-dot"></span>' + escapeHtml(item.model) + '</span></td>'
                    + '<td><span class="type-badge ' + typeClass + '">' + escapeHtml(type) + '</span></td>'
                    + '<td class="num">' + escapeHtml(cells.input) + '</td>'
                    + '<td class="num">' + escapeHtml(cells.output) + '</td>'
                    + '<td><span class="model-remark">' + escapeHtml(item.remark || '—') + '</span></td>'
                    + '</tr>';
            }).join('');
        }

        if (priceCount) {
            priceCount.textContent = '共 ' + filtered.length + ' 个模型';
        }
    }

    if (typeFilter) {
        typeFilter.addEventListener('click', function (event) {
            var button = event.target.closest('button[data-type]');
            if (!button) {
                return;
            }
            activeType = button.dataset.type;
            Array.prototype.forEach.call(typeFilter.querySelectorAll('button'), function (item) {
                item.classList.toggle('active', item === button);
            });
            renderPrices();
        });
    }

    if (searchInput) {
        searchInput.addEventListener('input', function () {
            keyword = searchInput.value.trim().toLowerCase();
            renderPrices();
        });
    }

    function applyBrand(name) {
        if (!name) {
            return;
        }
        var brand = document.getElementById('brandName');
        var footerName = document.querySelector('.footer-name');
        if (brand) {
            brand.textContent = name;
        }
        if (footerName) {
            footerName.textContent = name;
        }
        document.title = name + ' - 一个 Key 调用所有主流大模型';
    }

    fetch('/api/public/pricing', { headers: { Accept: 'application/json' } })
        .then(function (response) {
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            return response.json();
        })
        .then(function (data) {
            prices = Array.isArray(data.data) ? data.data : [];
            applyBrand(data.site_name);
            renderPrices();
        })
        .catch(function () {
            if (priceBody) {
                priceBody.innerHTML = '<tr><td colspan="5" class="table-empty">价格加载失败，请刷新页面重试</td></tr>';
            }
            if (priceCount) {
                priceCount.textContent = '—';
            }
        });

    /* ---------------- 首屏与滚动动画 ---------------- */

    var year = document.getElementById('year');
    if (year) {
        year.textContent = String(new Date().getFullYear());
    }

    var revealItems = document.querySelectorAll('.reveal');
    if ('IntersectionObserver' in window) {
        var observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    entry.target.classList.add('in');
                    observer.unobserve(entry.target);
                }
            });
        }, { threshold: 0.12, rootMargin: '0px 0px -40px 0px' });

        Array.prototype.forEach.call(revealItems, function (item) {
            observer.observe(item);
        });
    } else {
        Array.prototype.forEach.call(revealItems, function (item) {
            item.classList.add('in');
        });
    }
})();
