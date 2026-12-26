'use strict';

// node --test scripts/tests/movie-player.js
const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { runInNewContext } = require('node:vm');
const bundledHls = require('../../static/player/dplayer/hls.min.js');

const player = readFileSync(join(__dirname, '../../static/player/movie.js'), 'utf8');
const stream = 'https://media.example/play/index.m3u8';
const site = 'https://site.example';
const tick = () => new Promise(resolve => setImmediate(resolve));
const emit = (target, type) => target.dispatchEvent(new Event(type));

function tabStorage() {
    const data = new Map();
    return {
        getItem(key) { return data.get(key) ?? null; },
        setItem(key, value) { data.set(key, String(value)); },
        removeItem(key) { data.delete(key); },
    };
}

function line(sid, nid = 2, id = 125) {
    return { sid, nid, name: '线路' + sid, href: '/player/' + id + '/index_' + sid + '_' + nid + '.html' };
}

async function openPlayer({
    url = stream, mse = true, native = true, scriptErrors = 0, clickWhileLoading = false,
    lines, sid = 1, nid = 2, id = 125, storage = tabStorage(), nested = false, next = '', now = Date.now(),
} = {}) {
    const window = new EventTarget();
    const location = new URL('/static/player/movie.html', site);
    Object.assign(window, { location, sessionStorage: storage });
    const elements = new Map();
    function byId(id) {
        if (!elements.has(id)) elements.set(id, Object.assign(new EventTarget(), {
            classList: { remove() {}, add() {}, toggle() {} },
            setAttribute() {},
        }));
        return elements.get(id);
    }
    const picker = byId('line-picker');
    Object.assign(picker, {
        hidden: true, value: '', options: [{ value: '' }],
        appendChild(option) { this.options.push(option); },
    });
    const notice = byId('line-notice');
    notice.hidden = true;

    const sources = [];
    const video = byId('video');
    Object.assign(video, {
        paused: true,
        canPlayType: type => native && type === 'application/vnd.apple.mpegurl' ? 'maybe' : '',
        load() { this.paused = true; this.error = null; },
        removeAttribute(name) { if (name === 'src') this.src = ''; },
        play() { this.paused = false; return Promise.resolve(); },
        pause() { this.paused = true; },
        fail() { this.error = { code: 3 }; emit(this, 'error'); },
    });
    Object.defineProperty(video, 'src', {
        get() { return this.currentSrc; },
        set(value) {
            this.currentSrc = value;
            this.load();
            if (value && !value.startsWith('blob:')) sources.push(value);
        },
    });

    const instances = [];
    class Hls {
        static isSupported() { return mse; }
        static Events = bundledHls.Events;
        static ErrorTypes = bundledHls.ErrorTypes;
        static ErrorDetails = bundledHls.ErrorDetails;
        constructor() {
            instances.push(this);
            this.requests = [];
            this.recoveries = this.restarts = this.destroys = 0;
        }
        on(event, callback) { if (event === Hls.Events.ERROR) this.onError = callback; }
        // Keep the callback to simulate errors already queued when an instance is destroyed.
        error(type, fatal = true, details = 'unknown') { this.onError(Hls.Events.ERROR, { type, fatal, details }); }
        attachMedia(media) { this.media = media; media.src = 'blob:test'; }
        loadSource(value) { this.requests.push(value); }
        recoverMediaError() { this.recoveries++; this.attachMedia(this.media); }
        startLoad() { this.restarts++; }
        destroy() { this.destroys++; this.media.removeAttribute('src'); }
    }

    const scripts = [];
    const document = Object.assign(new EventTarget(), {
        getElementById: byId,
        createElement: () => ({ remove() {} }),
        head: {
            appendChild(script) {
                scripts.push(script.src);
                queueMicrotask(() => {
                    if (clickWhileLoading) emit(byId('toggle-play'), 'click');
                    if (scripts.length <= scriptErrors) return script.onerror();
                    window.Hls = Hls;
                    script.onload();
                });
            },
        },
    });
    const navigation = [];
    const pageUrl = new URL(line(sid, nid, id).href, site);
    const metadata = lines && { dataset: { lines: JSON.stringify(lines) } };
    const page = {
        location: Object.assign(pageUrl, {
            replace(href) { navigation.push(['replace', href]); },
            assign(href) { navigation.push(['assign', href]); },
        }),
        document: { baseURI: pageUrl.href, getElementById: key => key === 'movie-lines' ? metadata : null },
        sessionStorage: storage,
    };
    page.parent = page;
    const parent = nested ? {
        parent: page, location: new URL('/vod/player', site),
        document: { baseURI: site + '/vod/player', getElementById: () => null },
    } : page;
    parent.MacPlayer = { PlayUrl: url, PlayLinkNext: next, Id: String(id), Sid: String(sid), Nid: String(nid) };
    window.parent = parent;
    runInNewContext(player, {
        window, document, parent, location, sessionStorage: storage, URL, clearTimeout, Date: { now: () => now },
        setTimeout: (fn, ms) => setTimeout(fn, ms).unref(),
    }, { filename: 'movie.js' });
    await tick();
    return {
        window, video, sources, scripts, instances, picker, notice, navigation,
        retry: byId('retry'), status: byId('status'), nextButton: byId('next'),
    };
}

test('两个播放器均按本地 hls.js 版本加载，直连页仍使用严格 CSP 和版本化脚本', async () => {
    const html = readFileSync(join(__dirname, '../../static/player/movie.html'), 'utf8');
    const legacy = readFileSync(join(__dirname, '../../static/player/dplayer.html'), 'utf8');
    const script = 'dplayer/hls.min.js?v=' + bundledHls.version;
    assert.match(bundledHls.version, /^1\.5\.\d+$/);
    assert.deepEqual((await openPlayer()).scripts, [script]);
    assert.ok(legacy.includes('src="' + script + '"'));
    assert.match(html, /src="movie\.js\?v=[\w.-]+"/);
    assert.match(html, /script-src 'self';/);
    assert.match(html, /worker-src blob: 'self';/);
    assert.doesNotMatch(html, /unsafe-inline|unsafe-eval|<script[^>]*src="(?:https?:)?\/\//i);
});

test('原生支持 HLS 时，m3u8 与无后缀签名地址仍优先使用本地 hls.js', async () => {
    for (const url of [stream, 'https://media.example/play/123?signature=abc.mp4']) {
        const { video, sources, scripts, instances } = await openPlayer({ url });
        assert.equal(scripts.length, 1);
        assert.match(scripts[0], /^dplayer\/hls\.min\.js\?v=[\w.-]+$/);
        assert.deepEqual(sources, []);
        assert.equal(instances.length, 1);
        assert.deepEqual(instances[0].requests, [url]);
        assert.equal(instances[0].media, video);
    }
});

test('加载脚本期间点击播放，挂接媒体后仍能起播', async () => {
    const { video } = await openPlayer({ clickWhileLoading: true });
    emit(video, 'canplay');
    assert.equal(video.paused, false);
});

test('普通文件直接播放，失败时也不加载 hls.js', async () => {
    for (const ext of ['MP4', 'webm', 'm4v', 'ogv']) {
        const url = 'https://media.example/movie.' + ext + '?key=123';
        const { video, sources, scripts, retry } = await openPlayer({ url });
        video.fail();
        await tick();
        assert.deepEqual(sources, [url]);
        assert.deepEqual(scripts, []);
        assert.equal(retry.hidden, false);
    }
});

test('无 MSE 时仅使用一次可用的原生 HLS，两者均不可用时显示重试', async () => {
    for (const native of [true, false]) {
        const { video, sources, scripts, instances, retry } = await openPlayer({ mse: false, native });
        assert.equal(retry.hidden, native);
        if (native) video.fail();
        await tick();
        assert.deepEqual(sources, native ? [stream] : []);
        assert.equal(scripts.length, 1);
        assert.equal(instances.length, 0);
        assert.equal(retry.hidden, false);
    }
});

for (const type of ['mediaError', 'networkError']) {
    test(type + ' 仅在 fatal 时恢复一次，原生兜底失败后停止', async () => {
        const { video, instances, retry, sources } = await openPlayer();
        const hls = instances[0];
        hls.error(type, false);
        assert.deepEqual([hls.recoveries, hls.restarts], [0, 0]);
        hls.error(type);
        assert.equal(retry.hidden, true);
        assert.equal(hls.destroys, 0);
        assert.deepEqual([hls.recoveries, hls.restarts], type === 'mediaError' ? [1, 0] : [0, 1]);
        hls.error(type);
        await tick();
        assert.equal(hls.destroys, 1);
        assert.equal(retry.hidden, true);
        assert.equal(video.src, stream);
        hls.error(type);
        video.fail();
        await tick();
        assert.equal(hls.recoveries + hls.restarts, 1);
        assert.equal(instances.length, 1);
        assert.deepEqual(sources, [stream]);
        assert.equal(retry.hidden, false);
    });
}

test('主清单失败后重新请求地址，与分片网络错误共用一次重试额度', async () => {
    for (const details of ['manifestLoadError', 'manifestLoadTimeOut', 'manifestParsingError']) {
        const { instances, retry } = await openPlayer({ native: false });
        const hls = instances[0];
        hls.error('networkError', true, details);
        assert.deepEqual(hls.requests, [stream, stream]);
        assert.equal(retry.hidden, true);
        hls.error('networkError', true, 'fragLoadError');
        await tick();
        assert.equal(hls.restarts, 1);
        assert.equal(retry.hidden, false);
    }
});

test('清单编码不兼容时恢复媒体并重取清单，第二次失败后只尝试一次原生播放', async () => {
    const { video, instances, retry, sources } = await openPlayer();
    const hls = instances[0];
    const incompatible = () => hls.error('mediaError', true, 'manifestIncompatibleCodecsError');
    incompatible();
    assert.equal(hls.recoveries, 1);
    assert.deepEqual(hls.requests, [stream, stream]);
    assert.deepEqual(sources, []);
    incompatible();
    await tick();
    assert.equal(hls.destroys, 1);
    assert.equal(video.src, stream);
    assert.equal(retry.hidden, true);
    video.fail();
    await tick();
    assert.equal(hls.recoveries, 1);
    assert.deepEqual(hls.requests, [stream, stream]);
    assert.equal(instances.length, 1);
    assert.deepEqual(sources, [stream]);
    assert.equal(retry.hidden, false);
});

test('脚本首次下载失败后尝试原生，原生失败后可重新加载脚本且不会循环', async () => {
    const { video, instances, retry, scripts, sources } = await openPlayer({ scriptErrors: 1 });
    assert.equal(video.src, stream);
    emit(video, 'canplay');
    assert.equal(video.paused, false);
    video.fail();
    await tick();
    assert.equal(retry.hidden, true);
    assert.equal(instances.length, 1);
    assert.equal(instances[0].media, video);
    assert.equal(video.error, null);
    emit(video, 'canplay');
    assert.equal(video.paused, false);
    instances[0].error('otherError');
    await tick();
    assert.equal(scripts.length, 2);
    assert.deepEqual(sources, [stream]);
    assert.equal(retry.hidden, false);
});

test('两次脚本下载均失败时不再切回原生', async () => {
    const { video, sources, retry, scripts } = await openPlayer({ scriptErrors: 2 });
    video.fail();
    await tick();
    assert.equal(scripts.length, 2);
    assert.deepEqual(sources, [stream]);
    assert.equal(retry.hidden, false);
});

test('MSE 的 video error 与 HLS fatal 同时出现时只触发一次恢复', async () => {
    const { video, instances, retry, sources } = await openPlayer();
    const hls = instances[0];
    video.fail();
    hls.error('mediaError');
    await tick();
    assert.equal(hls.recoveries, 1);
    assert.equal(hls.destroys, 0);
    assert.equal(retry.hidden, true);
    assert.deepEqual(sources, []);
});

test('MSE 只收到 video error 时也尝试恢复，再次出错才降级', async () => {
    const { video, instances, retry, sources } = await openPlayer();
    video.fail();
    await tick();
    assert.equal(instances[0].recoveries, 1);
    assert.deepEqual(instances[0].requests, [stream]);
    assert.equal(video.error, null);
    assert.deepEqual(sources, []);
    video.fail();
    await tick();
    assert.equal(instances[0].recoveries, 1);
    assert.deepEqual(sources, [stream]);
    assert.equal(retry.hidden, true);
});

test('播放中的媒体恢复后可继续播放，旧播放请求的失败不会覆盖新线路状态', async () => {
    const { video, instances, retry } = await openPlayer();
    let rejectPlay;
    const play = video.play;
    video.play = () => {
        video.paused = false;
        return new Promise((resolve, reject) => { rejectPlay = reject; });
    };
    emit(video, 'canplay');
    assert.equal(video.paused, false);
    video.play = play;
    instances[0].error('mediaError');
    emit(video, 'canplay');
    assert.equal(video.paused, false);
    instances[0].error('mediaError');
    await tick();
    assert.equal(video.src, stream);
    rejectPlay(new Error('old playback'));
    await tick();
    assert.equal(retry.hidden, true);
    emit(video, 'canplay');
    assert.equal(video.paused, false);
});

test('媒体和网络恢复额度互相独立，手动重试后重新计数并忽略旧实例回调', async () => {
    const { instances, retry, status } = await openPlayer({ native: false });
    const first = instances[0];
    first.error('networkError');
    first.error('mediaError');
    assert.deepEqual([first.restarts, first.recoveries], [1, 1]);
    first.error('networkError');
    await tick();
    assert.equal(retry.hidden, false);
    assert.match(status.textContent, /重试/);
    emit(retry, 'click');
    await tick();
    const second = instances[1];
    first.error('otherError');
    second.error('mediaError');
    second.error('networkError');
    assert.deepEqual([second.recoveries, second.restarts], [1, 1]);
    assert.equal(second.destroys, 0);
    assert.equal(retry.hidden, true);
});

test('pagehide 释放实例，迟到的错误不能重新播放或触发原生兜底', async () => {
    const { window, instances, sources, retry } = await openPlayer();
    const hls = instances[0];
    emit(window, 'pagehide');
    assert.equal(hls.destroys, 1);
    hls.error('mediaError');
    hls.error('otherError');
    await tick();
    assert.equal(hls.recoveries, 0);
    assert.equal(instances.length, 1);
    assert.deepEqual(sources, []);
    assert.equal(retry.hidden, true);
});

// Exercise the same terminal error on successive CMS pages in one tab.
async function failLine(options) {
    const page = await openPlayer({ ...options, native: false });
    page.instances[0].error('otherError');
    await tick();
    return page;
}

test('耗尽 hls.js 恢复和原生兜底后，按页面顺序跳到下一条线路且只跳一次', async () => {
    const lines = [line(7), line(4), line(2)];
    const { instances, video, navigation } = await openPlayer({ lines, sid: 4 });
    const hls = instances[0];
    hls.error('networkError', false);
    hls.error('networkError');
    assert.equal(hls.restarts, 1);
    assert.deepEqual(navigation, []);
    hls.error('networkError');
    await tick();
    assert.equal(video.src, stream);
    assert.deepEqual(navigation, []);
    video.fail();
    await tick();
    hls.error('otherError');
    video.fail();
    await tick();
    assert.deepEqual(navigation, [['replace', site + line(2).href]]);
});

test('跨播放页记录 sid，绕回首条并跳过已失败线路，全部失败后可手动重试和选线', async () => {
    const storage = tabStorage();
    const lines = [line(7), line(4), line(2)];
    const first = await failLine({ storage, lines, sid: 2 });
    assert.deepEqual(first.navigation, [['replace', site + line(7).href]]);

    // Reordering puts the failed sid immediately after the current one.
    const second = await openPlayer({ storage, lines: [line(7), line(2), line(4)], sid: 7, native: false });
    assert.equal(second.notice.hidden, false);
    assert.equal(second.picker.hidden, true);
    emit(second.video, 'canplay');
    emit(second.video, 'playing');
    second.instances[0].error('otherError');
    await tick();
    assert.deepEqual(second.navigation, [['replace', site + line(4).href]]);
    const last = await failLine({ storage, lines, sid: 4 });
    assert.deepEqual(last.navigation, []);
    assert.equal(last.retry.hidden, false);
    assert.equal(last.picker.hidden, false);
    assert.ok(last.picker.options.some(option => String(option.value) === '7'));
    emit(last.retry, 'click');
    await tick();
    assert.equal(last.instances.length, 2);
    assert.equal(last.retry.hidden, true);
    last.instances[1].error('otherError');
    await tick();
    for (const invalid of ['https://elsewhere.example' + line(7).href, '/account/settings', '999']) {
        last.picker.value = invalid;
        emit(last.picker, 'change');
    }
    assert.deepEqual(last.navigation, []);
    last.picker.value = '7';
    emit(last.picker, 'change');
    assert.deepEqual(last.navigation, [['assign', site + line(7).href]]);
});

test('不同影片、不同集数或过期的自动切线均不会污染新会话', async () => {
    const now = Date.now();
    for (const [id, nid, elapsed] of [[126, 2, 0], [125, 3, 0], [125, 2, 600000]]) {
        const storage = tabStorage();
        const first = await failLine({ storage, lines: [line(1), line(5)], now });
        assert.deepEqual(first.navigation, [['replace', site + line(5).href]]);
        const lines = [line(1, nid, id), line(5, nid, id)];
        const next = await failLine({ storage, lines, id, nid, sid: 5, now: now + elapsed });
        assert.equal(next.notice.hidden, true);
        assert.deepEqual(next.navigation, [['replace', site + lines[0].href]]);
    }
});

test('不接受跨源、带凭据、非播放页、其他影片及 sid 或 nid 不符的目标', async () => {
    for (const href of [
        'https://elsewhere.example' + line(2).href,
        '//site.example:8443' + line(2).href,
        'https://user@site.example' + line(2).href,
        'javascript:alert(1)', '/account/settings', line(2).href + '?sid=1',
        line(2, 2, 126).href, line(3).href, line(2, 3).href,
    ]) {
        const lines = [line(1), { ...line(2), href }];
        const page = await failLine({ lines });
        assert.equal(page.retry.hidden, false, href);
        page.picker.value = '2';
        emit(page.picker, 'change');
        assert.deepEqual(page.navigation, [], href);
    }
    const valid = await failLine({ lines: [line(1), line(2, 3), line(8)] });
    assert.deepEqual(valid.navigation, [['replace', site + line(8).href]]);
});

test('存储无法读写时不自动跳转，仍可手动重试或选择同源线路', async () => {
    for (const method of ['getItem', 'setItem']) {
        const storage = tabStorage();
        storage[method] = () => { throw new Error('storage blocked'); };
        const page = await failLine({ lines: [line(1), line(2)], storage });
        assert.deepEqual(page.navigation, []);
        assert.equal(page.retry.hidden, false);
        assert.equal(page.picker.hidden, false);
        page.picker.value = '2';
        emit(page.picker, 'change');
        assert.deepEqual(page.navigation, [['assign', site + line(2).href]]);
    }
});

test('试看多一层同源 iframe 时仍切换外层站内播放页', async () => {
    const page = await failLine({ lines: [line(1), line(5)], nested: true });
    assert.deepEqual(page.navigation, [['replace', site + line(5).href]]);
});

test('当前线路地址为空时不加载脚本，有备用线路则切换，没有则停留重试', async () => {
    const page = await openPlayer({ url: '', lines: [line(1), line(2)] });
    assert.deepEqual(page.scripts, []);
    assert.deepEqual(page.navigation, [['replace', site + line(2).href]]);
    const single = await openPlayer({ url: '', lines: [line(1)] });
    assert.deepEqual(single.navigation, []);
    assert.equal(single.retry.hidden, false);
    assert.equal(single.picker.hidden, true);
});

test('正常播完或点击下集只跳到同影片同线路的下一集', async () => {
    for (const click of [false, true]) {
        const next = line(1, 3).href;
        const page = await openPlayer({ lines: [line(1), line(2)], next, nested: true });
        assert.equal(page.nextButton.hidden, false);
        if (click) emit(page.nextButton, 'click');
        else emit(page.video, 'ended');
        assert.deepEqual(page.navigation, [['assign', site + next]]);
    }
});

test('下一集拦截跨源、同源非播放页及与当前影片、线路或集号不符的地址', async () => {
    for (const next of [
        'https://elsewhere.example' + line(1, 3).href, '/account/settings',
        line(1, 3, 126).href, line(2, 3).href, line(1, 4).href,
    ]) {
        const page = await openPlayer({ next });
        assert.equal(page.nextButton.hidden, true, next);
        emit(page.nextButton, 'click');
        emit(page.video, 'ended');
        assert.deepEqual(page.navigation, [], next);
    }
});
