var playLink = document.createElement('a');
playLink.href = MacPlayer.PlayUrl;
if (MacPlayer.PlayUrl && /^https?:$/.test(playLink.protocol)) {
    playLink.target = '_blank';
    playLink.rel = 'noopener noreferrer';
    playLink.textContent = '前往播放网站（' + playLink.host + '）';
    playLink.style.color = '#fff';
    MacPlayer.Html = playLink.outerHTML;
} else {
    MacPlayer.Html = '播放地址无效';
}
MacPlayer.Show();
