/**
 * PP-22775 - The connect listener only accepts a message from the login window it opened and from the login origin of
 * the selected platform. Runs the REAL script of validate_signature.tpl with jQuery/window stubs, no dependencies.
 *
 * Run:
 *   node tests/connectPayrexxTest.js
 */
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const template = fs.readFileSync(path.join(__dirname, '../jtl_payrexx/adminmenu/templates/validate_signature.tpl'), 'utf8');
const source = template.match(/<script>([\s\S]*?)<\/script>/)[1].replace(/\{\$(\w+)[^}]*\}/g, '$1');

function setup(platform = 'payrexx.com') {
    const state = { posts: [], opened: 0, platform };
    const handlers = {};
    let onMessage;
    const element = (selector) => ({
        on: (event, handler) => { handlers[selector] = handler; },
        val: () => (selector === '[name="payrexx_platform"]' ? state.platform : undefined),
        text() {}, removeClass() {}, tooltip() {},
        ready: (fn) => fn(),
    });
    const $ = (selector) => (typeof selector === 'function' ? selector() : element(selector));
    const window = {
        screenLeft: 0, screenTop: 0, innerWidth: 1000, innerHeight: 1000,
        addEventListener: (type, handler) => { onMessage = handler; },
        open: () => { state.opened++; return state.popup; },
    };
    vm.runInNewContext(source, {
        window, document: {}, URL, $, console, clearInterval: () => {}, setInterval: (fn) => { state.tick = fn; },
        fetch: (url, options) => { state.posts.push(JSON.parse(options.body)); return new Promise(() => {}); },
    });
    state.connect = (popup = { closed: false }) => { state.popup = popup; handlers['#connectPayrexxButton'](); return popup; };
    state.message = (origin, from, data = { instance: { name: 'shop', apikey: 'key' } }) => onMessage({ origin, source: from, data });
    return state;
}

let passed = 0;
let failed = 0;
function test(name, expected, fn) {
    let actual;
    try { actual = JSON.stringify(fn()); } catch (e) { actual = e.message; }
    if (actual === JSON.stringify(expected)) { passed++; console.log(`  PASS  ${name}`); return; }
    failed++;
    console.log(`  FAIL  ${name}\n        -> expected ${JSON.stringify(expected)}, got ${actual}`);
}

const platforms = [...fs.readFileSync(path.join(__dirname, '../jtl_payrexx/info.xml'), 'utf8')
    .match(/<ValueName>payrexx_platform<[\s\S]*?<\/SelectboxOptions>/)[0].matchAll(/Option value="([^"]+)"/g)].map((m) => m[1]);
for (const platform of platforms) {
    test(`login window of ${platform} is stored with the session token`,
        [{ payrexx_instance: 'shop', payrexx_api_key: 'key', jtl_token: 'connectToken' }], () => {
            const s = setup(platform); const popup = s.connect();
            s.message(`https://login.${platform}`, popup);
            return s.posts;
        });
}
test('message without a started connect is ignored', 0, () => {
    const s = setup();
    s.message('https://login.payrexx.com', {});
    s.message('https://login.payrexx.com', null);
    return s.posts.length;
});
test('message of another window is ignored', 0, () => {
    const s = setup(); s.connect();
    s.message('https://login.payrexx.com', {});
    return s.posts.length;
});
for (const origin of ['https://example.test', 'http://login.payrexx.com', 'https://login.payrexx.com.example.test', 'https://login.ideal-pay.ch', 'null']) {
    test(`message from ${origin} is ignored`, 0, () => {
        const s = setup(); const popup = s.connect();
        s.message(origin, popup);
        return s.posts.length;
    });
}
test('an ignored message does not end the connect', 1, () => {
    const s = setup(); const popup = s.connect();
    s.message('https://example.test', {});
    s.message('https://login.payrexx.com', popup);
    return s.posts.length;
});
test('platform changed after opening: the opened login still counts', 1, () => {
    const s = setup(); const popup = s.connect(); s.platform = 'ideal-pay.ch';
    s.message('https://login.payrexx.com', popup);
    return s.posts.length;
});
test('message right after the window closed is stored', 1, () => {
    const s = setup(); const popup = s.connect(); popup.closed = true; s.tick();
    s.message('https://login.payrexx.com', popup);
    return s.posts.length;
});
test('connect can be started again after a finished connect', 2, () => {
    const s = setup(); s.message('https://login.payrexx.com', s.connect()); s.tick();
    s.connect();
    return s.opened;
});
test('blocked login window: connect can be started again', 2, () => {
    const s = setup(); s.connect(null); s.connect();
    return s.opened;
});

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed > 0 ? 1 : 0);
