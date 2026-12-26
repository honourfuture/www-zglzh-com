(function () {
    'use strict';

    const byId = id => document.getElementById(id);
    const stage = byId('player');
    const video = byId('video');
    const status = byId('status');
    const seek = byId('seek');
    const retry = byId('retry');
    const picker = byId('line-picker');
    const notice = byId('line-notice');
    const playButton = byId('toggle-play');
    const fullscreen = byId('fullscreen');
    let hls;
    let hlsLibrary;
    let loadId = 0;
    let onMediaError;
    let idleTimer;
    let autoPlay;
    let source;
    let next;
    let page = parent;
    let switchLine;

    function httpUrl(value, base) {
        if (!value || typeof value !== 'string') return null;
        try {
            const url = new URL(value, base);
            return /^https?:$/.test(url.protocol) ? url : null;
        } catch (error) {
            return null;
        }
    }

    // Accept only the CMS route for this film, with the exact expected line and episode.
    function playPageUrl(value, id, sid, nid) {
        if (!/^[1-9]\d*$/.test(id) || !Number.isSafeInteger(sid) || sid < 1 ||
            !Number.isSafeInteger(nid) || nid < 1) return null;
        const url = httpUrl(value, page.document.baseURI);
        const path = '/player/' + id + '/index_' + sid + '_' + nid + '.html';
        return url && url.href === location.origin + path ? url : null;
    }

    function prepareLines(config) {
        const metadata = page.document.getElementById('movie-lines');
        if (!metadata || page.location.origin !== location.origin) return;
        const sid = Number(config.Sid);
        const nid = Number(config.Nid);
        const lines = new Map();
        for (const item of JSON.parse(metadata.dataset.lines)) {
            if (!item || item.nid !== nid || lines.has(item.sid)) continue;
            const url = playPageUrl(item.href, config.Id, item.sid, nid);
            if (url) lines.set(item.sid, { url, name: item.name });
        }
        if (!lines.has(sid) || lines.get(sid).url.pathname !== page.location.pathname) return;

        for (const [key, line] of lines) {
            if (key === sid) continue;
            const option = document.createElement('option');
            option.value = String(key);
            option.textContent = line.name || '线路' + key;
            picker.appendChild(option);
        }
        picker.addEventListener('change', () => {
            const selected = Number(picker.value);
            if (selected !== sid && lines.has(selected)) page.location.assign(lines.get(selected).url.href);
        });

        // Carry attempts across an automatic redirect only. A fresh visit starts a new chain.
        const key = 'movie:line-switch';
        const storage = window.sessionStorage;
        const pending = storage.getItem(key);
        storage.removeItem(key);
        const last = pending && JSON.parse(pending);
        const resumed = last && last.target === page.location.pathname &&
            Date.now() < last.expires && Array.isArray(last.tried);
        const tried = new Set(resumed ? last.tried : []);
        tried.add(sid);
        if (resumed) {
            notice.textContent = '当前线路异常，已自动切换备用线路';
            notice.hidden = false;
            setTimeout(() => { notice.hidden = true; }, 3000);
        }

        // The CMS may sort lines by priority and omit disabled sids.
        const order = Array.from(lines.keys());
        const index = order.indexOf(sid);
        const candidates = order.slice(index + 1).concat(order.slice(0, index));
        return () => {
            const target = candidates.find(value => !tried.has(value));
            if (!target) return false;
            const url = lines.get(target).url;
            try {
                const record = JSON.stringify({
                    target: url.pathname, tried: Array.from(tried), expires: Date.now() + 120000
                });
                storage.setItem(key, record);
                if (storage.getItem(key) !== record) return false;
                status.textContent = '当前线路异常，正在切换备用线路…';
                page.location.replace(url.href);
                return true;
            } catch (error) {
                // Without a saved trail we cannot rule out an automatic redirect loop.
                return false;
            }
        };
    }

    // Only the CMS page that embeds this player supplies the media and episode URLs.
    try {
        const config = parent.MacPlayer;
        source = httpUrl(config.PlayUrl, parent.document.baseURI);
        // Trial playback can add a second, same-site iframe around the player.
        while (page !== page.parent && !page.document.getElementById('movie-lines')
            && page.parent.location.origin === location.origin) {
            page = page.parent;
        }
        next = playPageUrl(config.PlayLinkNext, config.Id, Number(config.Sid), Number(config.Nid) + 1);
        switchLine = prepareLines(config);
    } catch (error) {
        // Missing metadata or blocked session storage must not prevent ordinary playback.
    }

    function showControls() {
        stage.classList.remove('idle');
        clearTimeout(idleTimer);
        if (!video.paused) {
            idleTimer = setTimeout(() => stage.classList.add('idle'), 3000);
        }
    }

    function timeLabel(value) {
        const seconds = Math.floor(value);
        const hours = Math.floor(seconds / 3600);
        const minutes = Math.floor(seconds / 60) % 60;
        const pad = number => ('0' + number).slice(-2);
        return (hours ? hours + ':' + pad(minutes) : minutes) + ':' + pad(seconds % 60);
    }

    function updateTime() {
        const duration = video.duration;
        const canSeek = Number.isFinite(duration) && duration > 0;
        seek.disabled = !canSeek;
        seek.max = canSeek ? duration : 0;
        seek.value = canSeek ? video.currentTime : 0;
        const current = timeLabel(video.currentTime || 0);
        seek.setAttribute('aria-valuetext', current);
        byId('clock').textContent = current + ' / ' +
            (canSeek ? timeLabel(duration) : duration === Infinity ? '直播' : '--:--');
    }

    function resetMedia() {
        ++loadId;
        autoPlay = autoPlay || !video.paused;
        onMediaError = null;
        const previous = hls;
        hls = null;
        if (previous) previous.destroy();
        video.removeAttribute('src');
        video.load();
    }

    function failed() {
        resetMedia();
        autoPlay = false;
        if (switchLine && switchLine()) return;
        status.textContent = '这条线路暂时无法播放，请重试或切换线路。';
        retry.hidden = false;
        picker.hidden = picker.options.length <= 1;
        showControls();
    }

    function play() {
        const id = loadId;
        const pending = video.play();
        if (pending) pending.catch(error => {
            if (id !== loadId || !onMediaError) return;
            if (error.name === 'NotAllowedError') status.textContent = '轻点播放';
            else if (error.name !== 'AbortError' && !video.error) onMediaError();
        });
    }

    function getHls() {
        if (!hlsLibrary) {
            hlsLibrary = new Promise((resolve, reject) => {
                const script = document.createElement('script');
                script.src = 'dplayer/hls.min.js?v=1.5.20';
                script.onerror = () => {
                    hlsLibrary = null;
                    script.remove();
                    reject(new Error('HLS'));
                };
                script.onload = () => window.Hls ? resolve(window.Hls) : script.onerror();
                document.head.appendChild(script);
            });
        }
        return hlsLibrary;
    }

    function useVideoSrc(onError) {
        resetMedia();
        onMediaError = onError;
        video.src = source.href;
    }

    function attachHls(Hls, fallback) {
        const instance = new Hls();
        hls = instance;
        let mediaRetried = false;
        let networkRetried = false;

        function recover(type, details) {
            if (hls !== instance) return;
            try {
                if (type === Hls.ErrorTypes.MEDIA_ERROR && !mediaRetried) {
                    mediaRetried = true;
                    autoPlay = autoPlay || !video.paused;
                    ++loadId;
                    instance.recoverMediaError();
                    // A rejected manifest has no playable levels to reattach.
                    if (details && details === Hls.ErrorDetails.MANIFEST_INCOMPATIBLE_CODECS_ERROR) {
                        instance.loadSource(source.href);
                    }
                    return;
                }
                if (type === Hls.ErrorTypes.NETWORK_ERROR && !networkRetried) {
                    networkRetried = true;
                    // startLoad alone cannot retry a manifest that never loaded.
                    const errors = Hls.ErrorDetails;
                    if (details && [errors.MANIFEST_LOAD_ERROR, errors.MANIFEST_LOAD_TIMEOUT,
                        errors.MANIFEST_PARSING_ERROR].includes(details)) {
                        instance.loadSource(source.href);
                    }
                    instance.startLoad();
                    return;
                }
            } catch (error) { /* Fall through to the remaining playback option. */ }
            fallback();
        }

        onMediaError = () => recover(Hls.ErrorTypes.MEDIA_ERROR);
        instance.on(Hls.Events.ERROR, (event, data) => {
            if (data.fatal) recover(data.type, data.details);
        });
        instance.loadSource(source.href);
        instance.attachMedia(video);
    }

    async function startHls(allowNative) {
        resetMedia();
        const id = loadId;
        function fallback() {
            if (!allowNative || !video.canPlayType('application/vnd.apple.mpegurl')) {
                failed();
                return;
            }
            // Only retry the library after native playback if MSE was never tried.
            useVideoSrc(hls ? failed : () => startHls(false));
        }

        try {
            const Hls = await getHls();
            if (id !== loadId) return;
            if (Hls && Hls.isSupported()) attachHls(Hls, fallback);
            else fallback();
        } catch (error) {
            if (id === loadId) fallback();
        }
    }

    function loadMedia() {
        autoPlay = true;
        retry.hidden = true;
        picker.hidden = true;
        if (!source) { failed(); return; }
        status.textContent = '正在加载影片…';
        // These CMS routes serve HLS, including signed URLs with no filename extension.
        const isFile = /\.(mp4|webm|m4v|og[gv])$/i.test(source.pathname);
        if (isFile) useVideoSrc(failed);
        else startHls(true);
    }

    function togglePlay() {
        if (!retry.hidden) { loadMedia(); return; }
        // Keep the pending play request while the HLS script is still loading.
        if (!onMediaError) return;
        autoPlay = false;
        if (video.paused) play();
        else video.pause();
    }

    function updatePlayButton() {
        stage.classList.toggle('playing', !video.paused);
        playButton.title = video.paused ? '播放' : '暂停';
        playButton.setAttribute('aria-label', playButton.title);
        showControls();
    }

    function nextEpisode() {
        if (next) page.location.assign(next.href);
    }

    video.controls = false;
    byId('controls').hidden = false;
    byId('next').hidden = !next;
    byId('next').addEventListener('click', nextEpisode);
    video.addEventListener('ended', nextEpisode);
    playButton.addEventListener('click', togglePlay);
    video.addEventListener('click', () => {
        if (video.paused) togglePlay();
        else showControls();
    });
    retry.addEventListener('click', loadMedia);
    seek.addEventListener('input', () => { video.currentTime = Number(seek.value); });
    byId('speed').addEventListener('change', event => { video.playbackRate = Number(event.target.value); });
    byId('mute').addEventListener('click', () => { video.muted = !video.muted; });
    video.addEventListener('volumechange', () => {
        byId('mute').setAttribute('aria-pressed', video.muted ? 'true' : 'false');
        byId('mute').textContent = video.muted ? '开声' : '静音';
    });
    fullscreen.hidden = !(stage.requestFullscreen || video.webkitEnterFullscreen);
    fullscreen.addEventListener('click', async () => {
        try {
            if (document.fullscreenElement) await document.exitFullscreen();
            else if (stage.requestFullscreen) await stage.requestFullscreen();
            else video.webkitEnterFullscreen();
        } catch (error) { status.textContent = '当前浏览器无法进入全屏'; }
    });
    document.addEventListener('fullscreenchange', () => {
        fullscreen.textContent = document.fullscreenElement ? '退出' : '全屏';
    });
    ['pointermove', 'touchstart', 'focusin'].forEach(event => stage.addEventListener(event, showControls));
    ['play', 'pause', 'ended'].forEach(event => video.addEventListener(event, updatePlayButton));
    ['timeupdate', 'durationchange', 'loadedmetadata'].forEach(event => video.addEventListener(event, updateTime));
    video.addEventListener('waiting', () => { if (!video.paused && retry.hidden) status.textContent = '正在缓冲…'; });
    video.addEventListener('playing', () => { status.textContent = ''; });
    video.addEventListener('error', () => {
        // A fatal HLS callback may already have reset this same media error.
        const id = loadId;
        Promise.resolve().then(() => {
            if (id === loadId && video.error && onMediaError) onMediaError();
        });
    });
    video.addEventListener('canplay', () => {
        if (!retry.hidden || !onMediaError) return;
        status.textContent = '';
        if (autoPlay) { autoPlay = false; play(); }
    });
    window.addEventListener('pagehide', event => {
        if (!event.persisted) resetMedia();
    });
    loadMedia();
})();
