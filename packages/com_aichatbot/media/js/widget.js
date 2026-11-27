/**
 * AI Chatbot widget - com_aichatbot
 * Renders a floating chat bubble (or an inline instance, for the module) and
 * talks to index.php?option=com_aichatbot&task=chat.send.
 *
 * Expects a config object to already exist as window.AiChatbotConfig{n} where
 * {n} matches data-instance on the container, OR a single window.AiChatbotConfig
 * for the floating bubble. Config shape:
 * {
 *   ajaxUrl, tokenName, title, welcome, color, position, showSources, mountEl (optional, for module)
 * }
 */
(function () {
    'use strict';

    // widget.js can be requested twice on one page (the system plugin adds it, and so does the
    // inline module). Running twice would create duplicate bubbles/inline widgets, so only the
    // first load does anything.
    if (window.__aichatbotWidgetLoaded) {
        return;
    }
    window.__aichatbotWidgetLoaded = true;

    function escapeHtml(str) {
        var div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    // Inline formatting. The input has ALREADY been HTML-escaped, so no raw tags can
    // get through. Link URLs additionally exclude quote characters, because escaping
    // doesn't touch " or ' and one could otherwise break out of the href attribute.
    function inlineMd(s) {
        s = s.replace(/`([^`]+?)`/g, '<code>$1</code>');
        s = s.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
        s = s.replace(/(^|[^*\w])\*(?!\s)([^*\n]+?)\*(?![*\w])/g, '$1<em>$2</em>');
        s = s.replace(/\[([^\]]+)\]\((https?:\/\/[^\s)"'`<>]+)\)/g,
            '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>');
        return s;
    }

    // Small, safe subset of markdown: paragraphs, bullet/numbered lists, headings
    // (shown as bold), **bold**, *italic*, `code` and [links](https://...).
    function renderMarkdownLite(text) {
        var lines = escapeHtml(String(text)).split(/\r?\n/);
        var out = [], para = [], list = null;

        function flushPara() {
            if (para.length) { out.push('<p>' + para.join('<br>') + '</p>'); para = []; }
        }
        function flushList() {
            if (list) { out.push('<' + list.type + '>' + list.items.join('') + '</' + list.type + '>'); list = null; }
        }
        function addItem(type, content) {
            flushPara();
            if (!list || list.type !== type) { flushList(); list = { type: type, items: [] }; }
            list.items.push('<li>' + inlineMd(content) + '</li>');
        }

        lines.forEach(function (line) {
            var m;
            if ((m = line.match(/^\s*[-*\u2022]\s+(.*)$/))) {
                addItem('ul', m[1]);
            } else if ((m = line.match(/^\s*\d+[.)]\s+(.*)$/))) {
                addItem('ol', m[1]);
            } else if ((m = line.match(/^\s*#{1,6}\s+(.*)$/))) {
                flushPara(); flushList();
                out.push('<p><strong>' + inlineMd(m[1]) + '</strong></p>');
            } else if (line.trim() === '') {
                flushPara(); flushList();
            } else {
                flushList();
                para.push(inlineMd(line));
            }
        });

        flushPara(); flushList();
        return out.join('');
    }

    // Choose white or near-black text for content sitting on the accent colour,
    // so a pale accent (yellow, light green...) stays readable.
    function readableOn(hex) {
        var m = /^#?([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(String(hex || '').trim());
        if (!m) { return '#ffffff'; }
        var h = m[1].length === 3 ? m[1].replace(/(.)/g, '$1$1') : m[1];
        var c = [0, 2, 4].map(function (i) {
            var v = parseInt(h.substr(i, 2), 16) / 255;
            return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
        });
        var lum = 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
        return lum > 0.55 ? '#111827' : '#ffffff';
    }

    function AiChatbotWidget(config, mountEl) {
        this.config = config;
        this.mountEl = mountEl || null;
        this.storageKey = 'aichatbot_transcript';
        this.convKey = 'aichatbot_conv_id';
        this.open = !!mountEl; // module instances render open/inline; bubble starts closed
        this.busy = false;
        this.init();
    }

    AiChatbotWidget.prototype.getConversationId = function () {
        var id = sessionStorage.getItem(this.convKey);
        if (!id) {
            id = 'c' + Date.now().toString(36) + Math.random().toString(36).slice(2);
            sessionStorage.setItem(this.convKey, id);
        }
        return id;
    };

    AiChatbotWidget.prototype.getHistory = function () {
        try {
            return JSON.parse(sessionStorage.getItem(this.storageKey) || '[]');
        } catch (e) {
            return [];
        }
    };

    AiChatbotWidget.prototype.saveHistory = function (history) {
        try {
            sessionStorage.setItem(this.storageKey, JSON.stringify(history.slice(-30)));
        } catch (e) { /* storage full/unavailable - degrade gracefully */ }
    };

    AiChatbotWidget.prototype.init = function () {
        var root = document.createElement('div');
        root.className = 'aichatbot-root aichatbot-pos-' + (this.config.position || 'bottom-right') + (this.mountEl ? ' aichatbot-inline' : '');
        root.style.setProperty('--aichatbot-color', this.config.color || '#2563eb');
        root.style.setProperty('--aichatbot-on', readableOn(this.config.color || '#2563eb'));

        var title = escapeHtml(this.config.title || 'Chat with us');
        var html = '';
        if (!this.mountEl) {
            html += '<button type="button" class="aichatbot-bubble" aria-label="' + title + '">' +
                '<svg class="aichatbot-ico-chat" viewBox="0 0 24 24" width="27" height="27" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"></path></svg>' +
                '<svg class="aichatbot-ico-close" viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"></path></svg>' +
                '</button>';
        }

        html += '<div class="aichatbot-panel' + (this.open ? ' aichatbot-open' : '') + '" role="dialog" aria-label="' + title + '">' +
            '<div class="aichatbot-header">' +
                '<span class="aichatbot-avatar" aria-hidden="true">' +
                    '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v2"></path><rect x="4" y="7" width="16" height="12" rx="4"></rect><circle cx="9" cy="13" r="1.2" fill="currentColor" stroke="none"></circle><circle cx="15" cy="13" r="1.2" fill="currentColor" stroke="none"></circle><path d="M2 12v2M22 12v2"></path></svg>' +
                '</span>' +
                '<span class="aichatbot-title">' + title + '</span>' +
                '<span class="aichatbot-header-actions">' +
                    '<button type="button" class="aichatbot-reset" title="New chat" aria-label="New chat">' +
                        '<svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 1 1-3-6.7"></path><path d="M21 3v6h-6"></path></svg>' +
                    '</button>' +
                    (this.mountEl ? '' : '<button type="button" class="aichatbot-close" aria-label="Close">' +
                        '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"></path></svg>' +
                    '</button>') +
                '</span>' +
            '</div>' +
            '<div class="aichatbot-messages" role="log" aria-live="polite">' +
                '<div class="aichatbot-typing" hidden><div class="aichatbot-typing-bubble"><span></span><span></span><span></span></div></div>' +
            '</div>' +
            '<div class="aichatbot-quickq"></div>' +
            '<form class="aichatbot-form">' +
                '<textarea class="aichatbot-input" rows="1" placeholder="Type a message\u2026" maxlength="4000" aria-label="Message"></textarea>' +
                '<button type="submit" class="aichatbot-send" aria-label="Send">' +
                    '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 2 11 13"></path><path d="M22 2 15 22l-4-9-9-4 20-7z"></path></svg>' +
                '</button>' +
            '</form>' +
        '</div>';

        root.innerHTML = html;

        (this.mountEl || document.body).appendChild(root);

        this.root = root;
        this.panel = root.querySelector('.aichatbot-panel');
        this.messagesEl = root.querySelector('.aichatbot-messages');
        this.typingEl = root.querySelector('.aichatbot-typing');
        this.form = root.querySelector('.aichatbot-form');
        this.input = root.querySelector('.aichatbot-input');
        this.bubble = root.querySelector('.aichatbot-bubble');
        this.closeBtn = root.querySelector('.aichatbot-close');
        this.resetBtn = root.querySelector('.aichatbot-reset');
        this.quickqEl = root.querySelector('.aichatbot-quickq');
        this.loadAvatar();

        var self = this;

        this.renderQuickQuestions();

        if (this.bubble) {
            this.bubble.addEventListener('click', function () { self.toggle(); });
        }
        if (this.closeBtn) {
            this.closeBtn.addEventListener('click', function () { self.toggle(false); });
        }
        if (this.resetBtn) {
            this.resetBtn.addEventListener('click', function () { self.resetChat(); });
        }

        this.form.addEventListener('submit', function (e) {
            e.preventDefault();
            self.handleSend();
        });

        this.input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                self.handleSend();
            }
        });
        this.input.addEventListener('input', function () {
            self.input.style.height = 'auto';
            self.input.style.height = Math.min(self.input.scrollHeight, 120) + 'px';
        });

        // Restore this browser session's transcript, or show the welcome message.
        var history = this.getHistory();
        if (history.length) {
            history.forEach(function (turn) {
                self.appendMessage(turn.role, turn.message, turn.sources || []);
            });
        } else if (this.config.welcome) {
            this.appendMessage('assistant', this.config.welcome, [], false);
        }
    };

    // Shows the admin's profile picture in the header, replacing the default robot
    // icon. The icon stays if no picture is set OR the image fails to load (deleted
    // file, wrong path), so the header never shows a broken-image symbol.
    AiChatbotWidget.prototype.loadAvatar = function () {
        var url = this.config.avatar;
        var holder = this.root.querySelector('.aichatbot-avatar');
        if (!url || !holder) {
            return;
        }

        var img = new Image();
        img.className = 'aichatbot-avatar-img';
        img.alt = '';
        img.decoding = 'async';
        img.onload = function () {
            holder.textContent = '';
            holder.appendChild(img);
            holder.classList.add('aichatbot-avatar-photo');
        };
        img.src = url;
    };

    // Renders the admin-configured quick-question buttons in a row above the
    // input. Stays visible for the whole conversation, not just at welcome.
    AiChatbotWidget.prototype.renderQuickQuestions = function () {
        var list = this.config.quickQuestions;
        if (!this.quickqEl || !list || !list.length) {
            return;
        }

        var self = this;
        this.quickqEl.innerHTML = '';

        list.forEach(function (item) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'aichatbot-quickq-btn';
            btn.textContent = item.label;
            btn.addEventListener('click', function () {
                self.sendText(item.question);
            });
            self.quickqEl.appendChild(btn);
        });
    };

    // Clears this browser session's transcript and starts a fresh conversation.
    AiChatbotWidget.prototype.resetChat = function () {
        try {
            sessionStorage.removeItem(this.storageKey);
            sessionStorage.removeItem(this.convKey);
        } catch (e) { /* storage unavailable - just clear the screen */ }
        this.messagesEl.querySelectorAll('.aichatbot-msg').forEach(function (n) { n.remove(); });
        if (this.config.welcome) {
            this.appendMessage('assistant', this.config.welcome, [], false);
        }
        this.input.focus();
    };

    AiChatbotWidget.prototype.toggle = function (force) {
        this.open = typeof force === 'boolean' ? force : !this.open;
        this.panel.classList.toggle('aichatbot-open', this.open);
        this.root.classList.toggle('aichatbot-is-open', this.open);
        if (this.open) {
            this.input.focus();
            this.scrollToBottom();
        }
    };

    AiChatbotWidget.prototype.scrollToBottom = function () {
        this.messagesEl.scrollTop = this.messagesEl.scrollHeight;
    };

    AiChatbotWidget.prototype.appendMessage = function (role, text, sources, persist) {
        var row = document.createElement('div');
        row.className = 'aichatbot-msg aichatbot-msg-' + role;
        var bubble = document.createElement('div');
        bubble.className = 'aichatbot-bubble-text';
        bubble.innerHTML = renderMarkdownLite(text);
        row.appendChild(bubble);

        if (sources && sources.length) {
            var src = document.createElement('div');
            src.className = 'aichatbot-sources';
            src.textContent = 'Source' + (sources.length > 1 ? 's' : '') + ': ' + sources.join(', ');
            row.appendChild(src);
        }

        this.messagesEl.insertBefore(row, this.typingEl);
        this.scrollToBottom();

        if (persist !== false) {
            var history = this.getHistory();
            history.push({ role: role, message: text, sources: sources || [] });
            this.saveHistory(history);
        }
    };

    AiChatbotWidget.prototype.setBusy = function (busy) {
        this.busy = busy;
        this.typingEl.hidden = !busy;
        this.form.querySelector('.aichatbot-send').disabled = busy;
        if (this.quickqEl) {
            this.quickqEl.querySelectorAll('.aichatbot-quickq-btn').forEach(function (btn) {
                btn.disabled = busy;
            });
        }
        if (busy) {
            this.scrollToBottom();
        }
    };

    // The CSRF token embedded in the page can be wrong for this visitor when the page came from a
    // page cache or CDN (everyone then receives the first visitor's token). So the widget asks the
    // server for a token that belongs to THIS visitor's session, and only falls back to the
    // embedded one if that request fails.
    AiChatbotWidget.prototype.fetchToken = function () {
        var self = this;
        var url = String(this.config.ajaxUrl || '');
        if (url.indexOf('task=chat.send') === -1) {
            return Promise.resolve(this.config.tokenName);
        }
        url = url.replace('task=chat.send', 'task=chat.token') + '&_=' + Date.now();
        return fetch(url, { credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                return (j && j.success && /^[0-9a-f]{32}$/i.test(String(j.token))) ? j.token : self.config.tokenName;
            })
            .catch(function () { return self.config.tokenName; });
    };

    AiChatbotWidget.prototype.getToken = function (force) {
        var self = this;
        if (!force && this.token) {
            return Promise.resolve(this.token);
        }
        return this.fetchToken().then(function (t) { self.token = t; return t; });
    };

    // POSTs the message. If the server says the token is invalid (expired session, cache), fetch a
    // new one and try exactly once more.
    AiChatbotWidget.prototype.request = function (text, history, retried) {
        var self = this;
        return this.getToken(retried).then(function (token) {
            var body = new URLSearchParams();
            body.append('message', text);
            body.append('conversation_id', self.getConversationId());
            body.append('history', JSON.stringify(history.slice(-8)));
            body.append(token, '1');

            return fetch(self.config.ajaxUrl, {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (r) { return r.json(); });
        }).then(function (json) {
            if (json && json.code === 'invalid_token' && !retried) {
                self.token = null;
                return self.request(text, history, true);
            }
            return json;
        });
    };

    AiChatbotWidget.prototype.handleSend = function () {
        var text = this.input.value.trim();
        this.input.value = '';
        this.input.style.height = 'auto';
        this.sendText(text);
    };

    // Sends a message exactly as if the visitor had typed and submitted it -
    // used by the input form AND by quick-question button clicks.
    AiChatbotWidget.prototype.sendText = function (text) {
        text = (text || '').trim();
        if (!text || this.busy) {
            return;
        }

        this.appendMessage('user', text);
        this.setBusy(true);

        var self = this;
        var history = this.getHistory().slice(0, -1); // exclude the message we just added locally

        this.request(text, history, false)
            .then(function (json) {
                self.setBusy(false);
                if (json && json.success) {
                    self.appendMessage('assistant', json.data.answer, self.config.showSources ? json.data.sources : []);
                } else {
                    self.appendMessage('assistant', (json && json.message) ? json.message : 'Sorry, something went wrong.', [], false);
                }
            })
            .catch(function () {
                self.setBusy(false);
                self.appendMessage('assistant', 'Sorry, I could not reach the server. Please try again.', [], false);
            });
    };

    function boot() {
        // Floating bubble (injected by the system plugin)
        if (window.AiChatbotConfig) {
            new AiChatbotWidget(window.AiChatbotConfig);
        }

        // Inline module instances: one config + mount point per module id
        document.querySelectorAll('[data-aichatbot-module]').forEach(function (el) {
            var cfgName = el.getAttribute('data-aichatbot-module');
            if (window[cfgName]) {
                new AiChatbotWidget(window[cfgName], el);
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
