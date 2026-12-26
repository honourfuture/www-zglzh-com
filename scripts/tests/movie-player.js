'use strict';

// node --test scripts/tests/movie-player.js
const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { runInNewContext } = require('node:vm');

const player = readFileSync(join(__dirname, '../../static/player/movie.js'), 'utf8');
const stream = 'https://media.example/play/index.m3u8';
const tick = () => new Promise(resolve => setImmediate(resolve));
const emit = (target, type) => target.dispatchEvent(new Event(type));

async function openPlayer({ url = stream, mse = true, native = true, scriptErrors = 0, clickWhileLoading = false } = {}) {
    const window = new EventTarget();
    const elements = new Map();
    function byId(id) {
        if (!elements.has(id)) elements.set(id, Object.assign(new EventTarget(), {
            classList: { remove() {}, add() {}, toggle() {} },
            setAttribute() {},
        }));
        return elements.get(id);
    }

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
        static Events = { ERROR: 'hlsError' };
        static ErrorTypes = { MEDIA_ERROR: 'mediaError', NETWORK_ERROR: 'networkError' };
        static ErrorDetails = {
            MANIFEST_LOAD_ERROR: 'manifestLoadError',
            MANIFEST_LOAD_TIMEOUT: 'manifestLoadTimeOut',
            MANIFEST_PARSING_ERROR: 'manifestParsingError',
            MANIFEST_INCOMPATIBLE_CODECS_ERROR: 'manifestIncompatibleCodecsError',
        };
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
    const parent = { MacPlayer: { PlayUrl: url }, document: { baseURI: 'https://site.example/' } };
    runInNewContext(player, { window, document, parent, URL, setTimeout, clearTimeout }, { filename: 'movie.js' });
    await tick();
    return { window, video, sources, scripts, instances, retry: byId('retry'), status: byId('status') };
}

test('原生支持 HLS 时，m3u8 与无后缀签名地址仍优先使用本地 hls.js', async () => {
    for (const url of [stream, 'https://media.example/play/123?signature=abc.mp4']) {
        const { video, sources, scripts, instances } = await openPlayer({ url });
        assert.equal(scripts.length, 1);
        assert.match(scripts[0], /^dplayer\/hls\.min\.js(?:\?|$)/);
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
