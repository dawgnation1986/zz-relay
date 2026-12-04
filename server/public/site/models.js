(function () {
    'use strict';

    var models = [];
    var activeType = 'all';
    var keyword = '';
    var grid = document.getElementById('modelsGrid');
    var resultText = document.getElementById('modelsResultText');
    var searchInput = document.getElementById('modelSearch');
    var typeFilter = document.getElementById('modelTypeFilter');

    var typeLabels = { chat: '对话', embedding: '向量', image: '图像' };
    var typeClasses = { chat: 'model-type-chat', embedding: 'model-type-embedding', image: 'model-type-image' };

    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function number(value) {
        return Number(value || 0).toLocaleString('en-US');
    }

    function compact(value) {
        var num = Number(value || 0);
        if (!num) return '—';
        if (num >= 1000000) return (num / 1000000).toFixed(1).replace(/\.0$/, '') + 'M';
        if (num >= 1000) return (num / 1000).toFixed(1).replace(/\.0$/, '') + 'K';
        return String(num);
    }

    function money(value) {
        var num = Number(value || 0);
        if (!num) return '免费';
        return '$' + (num >= 1 ? num.toFixed(2) : num.toFixed(4)).replace(/0+$/, '').replace(/\.$/, '');
    }

    function priceBlock(item) {
        if (item.type === 'image') {
            return '<div><span>单张价格</span><b class="' + (Number(item.fixed_price) ? '' : 'price-free') + '">' + escapeHtml(money(item.fixed_price)) + '</b></div>'
                + '<div><span>计费方式</span><b>按张</b></div>';
        }
        if (item.type === 'embedding') {
            return '<div><span>输入 / 1M</span><b class="' + (Number(item.prompt_price) ? '' : 'price-free') + '">' + escapeHtml(money(item.prompt_price)) + '</b></div>'
                + '<div><span>输出 / 1M</span><b>—</b></div>';
        }
        return '<div><span>输入 / 1M</span><b class="' + (Number(item.prompt_price) ? '' : 'price-free') + '">' + escapeHtml(money(item.prompt_price)) + '</b></div>'
            + '<div><span>输出 / 1M</span><b class="' + (Number(item.completion_price) ? '' : 'price-free') + '">' + escapeHtml(money(item.completion_price)) + '</b></div>';
    }

    function caps(item) {
        var tags = [];
        if (item.supports_tools) tags.push('工具调用');
        if (item.supports_vision) tags.push('视觉输入');
        if (item.supports_reasoning) tags.push('推理');
        if (!tags.length) tags.push('基础对话');
        return tags.map(function (tag) {
            return '<span class="cap-tag">' + escapeHtml(tag) + '</span>';
        }).join('');
    }

    function providers(item) {
        var list = Array.isArray(item.providers) && item.providers.length ? item.providers : ['自定义渠道'];
        return list.map(function (provider) {
            return '<span class="provider-chip" title="' + escapeHtml(provider) + '">' + escapeHtml(provider) + '</span>';
        }).join('');
    }

    function card(item) {
        var type = typeLabels[item.type] || item.type || '对话';
        var typeClass = typeClasses[item.type] || 'model-type-chat';
        var remark = item.remark || 'OpenAI 兼容模型';
        return '<article class="model-card">'
            + '<div class="model-card-top">'
            + '<span class="model-type ' + typeClass + '">' + escapeHtml(type) + '</span>'
            + '<button class="model-copy" type="button" data-model="' + escapeHtml(item.model) + '">复制名称</button>'
            + '</div>'
            + '<h3 title="' + escapeHtml(item.model) + '">' + escapeHtml(item.model) + '</h3>'
            + '<div class="model-provider-row">' + providers(item) + '<span class="channel-count">' + number(item.channel_count) + ' 个渠道</span></div>'
            + '<p class="model-remark">' + escapeHtml(remark) + '</p>'
            + '<div class="model-specs">'
            + '<div><span>上下文</span><b>' + escapeHtml(compact(item.context_window)) + '</b></div>'
            + '<div><span>最大输出</span><b>' + escapeHtml(compact(item.max_output)) + '</b></div>'
            + '<div><span>累计调用</span><b>' + number(item.calls_total) + '</b></div>'
            + '</div>'
            + '<div class="model-caps">' + caps(item) + '</div>'
            + '<div class="model-price-row">' + priceBlock(item) + '</div>'
            + '<div class="model-card-foot"><span>近 7 天 <strong>' + number(item.calls_7d) + '</strong> 次</span><span>' + (item.last_called_at ? '最近 ' + escapeHtml(item.last_called_at.slice(0, 16)) : '暂无调用') + '</span></div>'
            + '</article>';
    }

    function render() {
        if (!grid) return;

        var filtered = models.filter(function (item) {
            var typeOk = activeType === 'all' || item.type === activeType;
            var haystack = [item.model, item.remark || ''].concat(item.providers || [], item.channels || []).join(' ').toLowerCase();
            return typeOk && (!keyword || haystack.indexOf(keyword) !== -1);
        });

        if (!filtered.length) {
            grid.innerHTML = '<div class="models-empty"><strong>没有匹配的模型</strong><span>换一个关键词或类型试试</span></div>';
        } else {
            grid.innerHTML = filtered.map(card).join('');
        }

        if (resultText) {
            resultText.textContent = '显示 ' + filtered.length + ' / ' + models.length + ' 个在线模型';
        }
    }

    function setSummary(summary) {
        var modelCount = document.getElementById('modelCount');
        var providerCount = document.getElementById('providerCount');
        var callCount = document.getElementById('callCount');
        if (modelCount) modelCount.textContent = number(summary && summary.model_count);
        if (providerCount) providerCount.textContent = number(summary && summary.provider_count);
        if (callCount) callCount.textContent = number(summary && summary.calls_total);
    }

    function applyBrand(name) {
        if (!name) return;
        var brand = document.getElementById('brandName');
        var footerName = document.querySelector('.footer-name');
        if (brand) brand.textContent = name;
        if (footerName) footerName.textContent = name;
        document.title = '模型广场 - ' + name;
    }

    if (typeFilter) {
        typeFilter.addEventListener('click', function (event) {
            var button = event.target.closest('button[data-type]');
            if (!button) return;
            activeType = button.dataset.type;
            Array.prototype.forEach.call(typeFilter.querySelectorAll('button'), function (item) {
                item.classList.toggle('active', item === button);
            });
            render();
        });
    }

    if (searchInput) {
        searchInput.addEventListener('input', function () {
            keyword = searchInput.value.trim().toLowerCase();
            render();
        });
    }

    if (grid) {
        grid.addEventListener('click', function (event) {
            var button = event.target.closest('.model-copy');
            if (!button) return;
            var text = button.dataset.model || '';
            var done = function () {
                var original = button.textContent;
                button.textContent = '已复制';
                button.disabled = true;
                setTimeout(function () {
                    button.textContent = original;
                    button.disabled = false;
                }, 1400);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(done).catch(function () {
                    fallbackCopy(text);
                    done();
                });
            } else {
                fallbackCopy(text);
                done();
            }
        });
    }

    function fallbackCopy(text) {
        var area = document.createElement('textarea');
        area.value = text;
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        try { document.execCommand('copy'); } catch (e) { /* ignore */ }
        document.body.removeChild(area);
    }

    var nav = document.getElementById('siteNav');
    var navToggle = document.getElementById('navToggle');
    var navLinks = document.getElementById('navLinks');
    function onScroll() {
        if (nav) nav.classList.toggle('scrolled', window.scrollY > 8);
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
    }

    var year = document.getElementById('year');
    if (year) year.textContent = String(new Date().getFullYear());

    fetch('/api/public/models', { headers: { Accept: 'application/json' } })
        .then(function (response) {
            if (!response.ok) throw new Error('HTTP ' + response.status);
            return response.json();
        })
        .then(function (data) {
            models = Array.isArray(data.data) ? data.data : [];
            setSummary(data.summary || {});
            applyBrand(data.site_name);
            render();
        })
        .catch(function () {
            if (grid) {
                grid.innerHTML = '<div class="models-empty"><strong>模型加载失败</strong><span>请刷新页面重试，或稍后再来</span></div>';
            }
            if (resultText) resultText.textContent = '模型加载失败';
        });
})();
