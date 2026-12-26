(function () {
    'use strict';

    const byId = id => document.getElementById(id);
    const stage = byId('player');
    const video = byId('video');
    const status = byId('status');
    const seek = byId('seek');
    const retry = byId('retry');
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

    function httpUrl(value, base) {
        if (!value || typeof value !== 'string') return null;
        try {
            const url = new URL(value, base);
            return /^https?:$/.test(url.protocol) ? url : null;
        } catch (error) {
            return null;
        }
    }

    // Only the CMS page that embeds this player supplies the media and episode URLs.
    try {
        const config = parent.MacPlayer;
        source = httpUrl(config.PlayUrl, parent.document.baseURI);
        next = httpUrl(config.PlayLinkNext, parent.document.baseURI);
    } catch (error) {
        source = null;
    }
    if (!source) {
        status.textContent = '没有可播放的地址，请返回影片页选择线路。';
        video.controls = false;
        return;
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
        status.textContent = '这条线路暂时无法播放，请重试或切换线路。';
        retry.hidden = false;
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
                script.src = 'dplayer/hls.min.js';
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
        if (!next || next.origin !== location.origin) return;
        // Trial playback can add a second, same-site iframe around the player.
        let page = parent;
        try {
            while (page !== page.parent && page.parent.location.origin === location.origin) {
                page = page.parent;
            }
        } catch (error) { /* Stop at a cross-origin embed. */ }
        page.location.assign(next.href);
    }

    video.controls = false;
    byId('controls').hidden = false;
    byId('next').hidden = !next || next.origin !== location.origin;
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
