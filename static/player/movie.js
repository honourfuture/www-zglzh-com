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

    function failed() {
        autoPlay = false;
        video.pause();
        status.textContent = '这条线路暂时无法播放，请重试或切换线路。';
        retry.hidden = false;
        showControls();
    }

    function play() {
        const pending = video.play();
        if (pending) pending.catch(error => {
            if (error.name === 'NotAllowedError') status.textContent = '轻点播放';
            else if (error.name !== 'AbortError') failed();
        });
    }

    function getHls() {
        if (!hlsLibrary) {
            hlsLibrary = new Promise((resolve, reject) => {
                const script = document.createElement('script');
                script.src = 'dplayer/hls.min.js';
                script.onload = () => resolve(window.Hls);
                script.onerror = () => {
                    hlsLibrary = null;
                    script.remove();
                    reject(new Error('HLS'));
                };
                document.head.appendChild(script);
            });
        }
        return hlsLibrary;
    }

    async function loadMedia() {
        const id = ++loadId;
        if (hls) { hls.destroy(); hls = null; }
        autoPlay = true;
        retry.hidden = true;
        status.textContent = '正在加载影片…';
        video.removeAttribute('src');
        video.load();
        // These CMS routes serve HLS, including signed URLs with no filename extension.
        const isFile = /\.(mp4|webm|m4v|og[gv])$/i.test(source.pathname);
        if (isFile || video.canPlayType('application/vnd.apple.mpegurl')) {
            video.src = source.href;
            return;
        }
        try {
            const Hls = await getHls();
            if (id !== loadId) return;
            if (!Hls || !Hls.isSupported()) { failed(); return; }
            hls = new Hls();
            hls.on(Hls.Events.ERROR, (event, data) => {
                if (id === loadId && data.fatal) failed();
            });
            hls.loadSource(source.href);
            hls.attachMedia(video);
        } catch (error) {
            if (id === loadId) failed();
        }
    }

    function togglePlay() {
        autoPlay = false;
        if (!retry.hidden) { loadMedia(); return; }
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
    video.addEventListener('error', failed);
    video.addEventListener('canplay', () => {
        if (!retry.hidden) return;
        status.textContent = '';
        if (autoPlay) { autoPlay = false; play(); }
    });
    window.addEventListener('pagehide', event => {
        if (!event.persisted) { ++loadId; if (hls) hls.destroy(); }
    });
    loadMedia();
})();
