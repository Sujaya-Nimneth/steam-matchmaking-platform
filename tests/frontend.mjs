import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const appSource = fs.readFileSync(path.resolve(__dirname, '../public/app.js'), 'utf8');

function createClassList(el) {
    const set = new Set();
    return {
        add(...names) { names.forEach((n) => set.add(n)); },
        remove(...names) { names.forEach((n) => set.delete(n)); },
        toggle(name, force) {
            if (force === undefined) {
                if (set.has(name)) set.delete(name);
                else set.add(name);
            } else if (force) {
                set.add(name);
            } else {
                set.delete(name);
            }
        },
        contains(name) { return set.has(name); },
        toArray() { return [...set]; },
    };
}

function createElement(tag = 'div', id = '') {
    const attrs = new Map();
    const listeners = new Map();
    const el = {
        tagName: tag.toUpperCase(),
        id,
        className: '',
        children: [],
        parentNode: null,
        dataset: {},
        style: { setProperty() {} },
        textContent: '',
        value: '',
        disabled: false,
        checked: false,
        _innerHTML: '',
        get innerHTML() { return this._innerHTML; },
        set innerHTML(val) {
            this._innerHTML = String(val);
            if (val === '') this.children = [];
        },
        get lastElementChild() { return this.children[this.children.length - 1] || null; },
        get firstElementChild() { return this.children[0] || null; },
        setAttribute(k, v) { attrs.set(k, String(v)); },
        getAttribute(k) { return attrs.has(k) ? attrs.get(k) : null; },
        removeAttribute(k) { attrs.delete(k); },
        hasAttribute(k) { return attrs.has(k); },
        appendChild(child) {
            child.parentNode = this;
            this.children.push(child);
            return child;
        },
        append(...nodes) { nodes.forEach((n) => this.appendChild(n)); },
        prepend(child) {
            child.parentNode = this;
            this.children.unshift(child);
            return child;
        },
        remove() {
            if (!this.parentNode) return;
            this.parentNode.children = this.parentNode.children.filter((c) => c !== this);
            this.parentNode = null;
        },
        addEventListener(type, fn) {
            if (!listeners.has(type)) listeners.set(type, new Set());
            listeners.get(type).add(fn);
        },
        removeEventListener(type, fn) {
            listeners.get(type)?.delete(fn);
        },
        dispatchEvent(ev) {
            listeners.get(ev.type)?.forEach((fn) => fn(ev));
        },
        listenerCount(type) { return listeners.get(type)?.size || 0; },
        querySelector(sel) {
            if (sel === '.player-card') return this.children.find((c) => c.classList.contains('player-card')) || null;
            if (sel === '.state') return this.children.find((c) => c.classList.contains('state')) || null;
            return createElement('div');
        },
        querySelectorAll(sel) {
            if (sel === '.player-card') return this.children.filter((c) => c.classList.contains('player-card'));
            if (sel === '.state') return this.children.filter((c) => c.classList.contains('state'));
            return [];
        },
        closest() { return null; },
        focus() {},
    };
    el.classList = createClassList(el);
    Object.defineProperty(el, 'className', {
        get() { return el.classList.toArray().join(' '); },
        set(v) {
            el.classList = createClassList(el);
            String(v).split(/\s+/).filter(Boolean).forEach((n) => el.classList.add(n));
        },
    });
    return el;
}

function bootApp({ matches = [], swipeShouldFail = false } = {}) {
    const byId = new Map();
    const getById = (id) => {
        if (!byId.has(id)) byId.set(id, createElement('div', id));
        return byId.get(id);
    };

    const docListeners = new Map();
    const winListeners = new Map();

    const document = {
        activeElement: null,
        createElement: (tag) => createElement(tag),
        getElementById: getById,
        querySelector: () => null,
        querySelectorAll: () => [],
        addEventListener(type, fn) {
            if (!docListeners.has(type)) docListeners.set(type, new Set());
            docListeners.get(type).add(fn);
        },
    };

    const windowObj = {
        location: { origin: 'http://localhost:8000', pathname: '/', search: '', href: 'http://localhost:8000/' },
        innerWidth: 1200,
        history: { replaceState() {}, pushState() {} },
        addEventListener(type, fn) {
            if (!winListeners.has(type)) winListeners.set(type, new Set());
            winListeners.get(type).add(fn);
        },
        removeEventListener(type, fn) {
            winListeners.get(type)?.delete(fn);
        },
        winListenerCount(type) { return winListeners.get(type)?.size || 0; },
    };

    let swipeCalls = 0;
    const fetchStub = async (url) => {
        if (url.startsWith('/api/profile.php')) {
            return {
                ok: true,
                status: 200,
                headers: new Map(),
                json: async () => ({ steam_id: '76561198000000001', name: 'Demo', avatar: '/avatars/76561198000000001.svg', setup_complete: 1, library_count: 5 }),
            };
        }
        if (url === '/api/matches.php?list=1') {
            return { ok: true, status: 200, headers: new Map(), json: async () => ({ matches: [], total: 0, has_more: false }) };
        }
        if (url.startsWith('/api/matches.php')) {
            return { ok: true, status: 200, headers: new Map(), json: async () => ({ matches }) };
        }
        if (url === '/api/swipe.php') {
            swipeCalls++;
            if (swipeShouldFail) {
                return { ok: false, status: 500, headers: new Map(), json: async () => ({ error: 'Server unavailable' }) };
            }
            return { ok: true, status: 200, headers: new Map(), json: async () => ({ success: true, is_match: false, match_data: null }) };
        }
        return { ok: true, status: 200, headers: new Map(), json: async () => ({}) };
    };

    const context = {
        document,
        window: windowObj,
        URL,
        URLSearchParams,
        Intl,
        console,
        navigator: { clipboard: { writeText: async () => {} } },
        fetch: fetchStub,
        setTimeout,
        clearTimeout,
        requestAnimationFrame: (fn) => { fn(); return 1; },
        cancelAnimationFrame: () => {},
        encodeURIComponent,
    };

    // Expose pure helpers at the end of the DOMContentLoaded callback for direct unit testing.
    const instrumented = appSource.replace(
        'initApp();\n});',
        'window.__testExports = { escapeHtml, safeAvatar, formatDate, updateDepth, createCard, renderDeck, cardStack, getQueue: () => matchQueue };\n    initApp();\n});'
    );

    vm.runInNewContext(instrumented, context);

    const readyCallbacks = [...(docListeners.get('DOMContentLoaded') || [])];
    readyCallbacks.forEach((fn) => fn());

    return {
        windowObj,
        getById,
        getSwipeCalls: () => swipeCalls,
        exports: () => windowObj.__testExports,
    };
}

const flush = (ms = 20) => new Promise((r) => setTimeout(r, ms));

test('escapeHtml escapes HTML special characters', async () => {
    const app = bootApp();
    await flush();
    const { escapeHtml } = app.exports();
    assert.equal(escapeHtml('<script>"alert(\'x\')&</script>'), '&lt;script&gt;&quot;alert(&#39;x&#39;)&amp;&lt;/script&gt;');
});

test('safeAvatar allows same-origin and https URLs and blocks unsafe schemes', async () => {
    const app = bootApp();
    await flush();
    const { safeAvatar } = app.exports();
    assert.equal(safeAvatar('/avatars/76561198000000001.svg'), '/avatars/76561198000000001.svg');
    assert.equal(safeAvatar('https://avatars.steamstatic.com/a.jpg'), 'https://avatars.steamstatic.com/a.jpg');
    assert.ok(safeAvatar('javascript:alert(1)').startsWith('data:image/svg+xml'));
    assert.ok(safeAvatar('http://insecure.example/a.png').startsWith('data:image/svg+xml'));
});

test('formatDate parses SQLite UTC timestamps cleanly', async () => {
    const app = bootApp();
    await flush();
    const { formatDate } = app.exports();
    const formatted = formatDate('2026-11-10 14:30:00');
    assert.notEqual(formatted, '');
    assert.equal(formatDate('not-a-date'), '');
});

test('updateDepth leaves top card visible for deck sizes 1 through 6', async () => {
    for (const size of [1, 2, 3, 4, 5, 6]) {
        const sample = Array.from({ length: size }, (_, i) => ({
            steam_id: `7656119800000010${i}`,
            name: `Player${i}`,
            avatar: '/avatars/76561198000000001.svg',
            score: 80 - i,
            shared_count: 2,
            shared_games: [],
            languages: ['English'],
        }));
        const app = bootApp({ matches: sample });
        await flush();
        const { cardStack } = app.exports();
        const cards = cardStack.querySelectorAll('.player-card');
        assert.equal(cards.length, size);

        const topCard = cards[cards.length - 1];
        assert.equal(topCard.dataset.id, '76561198000000100');
        assert.equal(topCard.classList.contains('depth-1'), false, `size=${size} top card must not have depth-1`);
        assert.equal(topCard.classList.contains('depth-2'), false, `size=${size} top card must not have depth-2`);
        assert.equal(topCard.classList.contains('depth-3'), false, `size=${size} top card must not have depth-3`);
        assert.equal(topCard.classList.contains('depth-hidden'), false, `size=${size} top card must not be hidden`);

        if (size >= 2) assert.equal(cards[cards.length - 2].classList.contains('depth-1'), true);
        if (size >= 3) assert.equal(cards[cards.length - 3].classList.contains('depth-2'), true);
        if (size >= 4) assert.equal(cards[cards.length - 4].classList.contains('depth-3'), true);
        if (size >= 5) assert.equal(cards[cards.length - 5].classList.contains('depth-hidden'), true);
    }
});

test('failed swipe rolls back cleanly after exit animation without leaking window listeners', async () => {
    const sample = [
        { steam_id: '76561198000000101', name: 'One', avatar: '', score: 90, shared_count: 1, shared_games: [], languages: [] },
        { steam_id: '76561198000000102', name: 'Two', avatar: '', score: 80, shared_count: 1, shared_games: [], languages: [] },
    ];
    const app = bootApp({ matches: sample, swipeShouldFail: true });
    await flush();

    const initialMoveListeners = app.windowObj.winListenerCount('pointermove');
    app.getById('btn-like').dispatchEvent({ type: 'click' });

    // Wait past the 220ms exit animation and failed POST rollback.
    await flush(280);

    const { cardStack, getQueue } = app.exports();
    assert.equal(app.getSwipeCalls(), 1);
    assert.equal(getQueue().length, 2, 'rolled-back card must be restored to queue');
    assert.equal(getQueue()[0].steam_id, '76561198000000101');
    assert.equal(cardStack.querySelectorAll('.player-card').length, 2);
    assert.equal(app.windowObj.winListenerCount('pointermove'), initialMoveListeners, 'no window pointermove listener leak');
});
